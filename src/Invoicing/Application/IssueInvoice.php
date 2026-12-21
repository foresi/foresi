<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application;

use Foresi\Audit\Application\AuditActor;
use Foresi\Invoicing\Contract\CorrectionInput;
use Foresi\Invoicing\Contract\DocumentParty;
use Foresi\Invoicing\Contract\Event\InvoiceIssued;
use Foresi\Invoicing\Contract\InvoiceInput;
use Foresi\Invoicing\Contract\InvoicingCountries;
use Foresi\Invoicing\Contract\IssueProblem;
use Foresi\Invoicing\Contract\TotalRounding;
use Foresi\Invoicing\Contract\VatRegime;
use Foresi\Invoicing\Domain\DocumentParties;
use Foresi\Invoicing\Domain\Invoice;
use Foresi\Invoicing\Domain\InvoiceChange;
use Foresi\Invoicing\Domain\InvoiceLine;
use Foresi\Invoicing\Domain\Series;
use Foresi\Invoicing\Domain\VariableSymbol;
use Foresi\Party\Application\InstanceFirm;
use Foresi\Party\Application\NoFirmYet;
use Foresi\Party\Application\PartyQuery;
use Foresi\Party\Domain\PartyRole;
use Foresi\Shared\Application\ConflictRetry;
use Foresi\Shared\Application\TransactionalWork;
use Foresi\Shared\Contract\Event\EventRecorder;
use Foresi\Shared\Domain\Currency;
use Psr\Clock\ClockInterface;

/**
 * Saving a new invoice issues it: everything is read and checked first, then one
 * transaction writes the number, the frozen copies, the lines and the totals. The
 * first write is the counter, because a transaction that read first can fail on
 * SQLite when it starts to write. Losing to another save starts again at loading.
 * The same transaction makes the contact a customer.
 *
 * An origin, such as an occurrence of a recurring template, finishes the texts once
 * the number is known and records itself in the same transaction; when it refuses,
 * nothing is stored. Each retry asks it again. A person's form that bills the work
 * of another module, such as time, is issued by that module's origin (BilledWork).
 * Once everything is written, the same transaction records that the document was
 * issued.
 */
final readonly class IssueInvoice
{
    public function __construct(
        private InstanceFirm $instanceFirm,
        private SeriesCatalog $catalog,
        private PartyQuery $parties,
        private IssueRules $rules,
        private CustomerCopies $copies,
        private LinePricing $pricing,
        private InvoicingCountries $countries,
        private FirmInvoicingSettings $settings,
        private InvoiceStore $store,
        private NumberAllocator $numbers,
        private TransactionalWork $work,
        private ConflictRetry $retry,
        private AuditActor $actor,
        private ClockInterface $clock,
        private AdvanceDeductions $deductions,
        private CorrectionRules $corrections,
        private BilledWork $billedWork,
        private EventRecorder $events,
        private DocumentRates $rates,
    ) {
    }

    /**
     * @param IssueOrigin|null $origin what issues the invoice, when not a person's form
     *
     * @throws IssueRefused when a rule refuses; nothing is stored and no number is consumed
     * @throws NoFirmYet    before the first-run setup
     */
    public function issue(InvoiceInput $input, ?IssueOrigin $origin = null): Invoice
    {
        if (!$input->kind->isIssuedByPerson() && !$origin instanceof PaymentTaxDocumentOrigin) {
            throw new \LogicException('A tax document on payment is issued for a payment only.');
        }

        return $this->retry->run(function () use ($input, $origin): Invoice {
            $firm = $this->instanceFirm->get();
            $problems = $this->rules->check($input);
            if ([] !== $problems) {
                throw new IssueRefused($problems);
            }
            $party = $this->parties->find($input->customerId) ?? throw new \LogicException('IssueRules refuses an unknown customer.');
            $series = null === $input->seriesId ? $this->catalog->defaultFor($input->kind) : $this->catalog->get($input->seriesId);
            $customer = $this->copies->for($input, $party, null) ?? throw new \LogicException('IssueRules refuses a customer without an address.');
            $settings = $this->settings->get();
            $regime = VatRegime::of($firm->vatStatus());
            $issuer = DocumentParties::ofIssuer($firm, $settings);
            $content = InvoiceChange::of($input, $party, $customer, $series->kind());
            $rateDate = $this->corrections->rateDate($input) ?? $content->rateDate();
            $home = $this->countries->for($firm->address()->countryCode)->homeCurrency();
            $corrected = $this->corrections->corrected($input);
            $currency = DocumentCurrency::of($input, null, $corrected, $home);
            $rate = $this->rates->of($input, $currency, $home, null, $corrected, $rateDate);
            // A person's corrective tax document names what it corrects in the same transaction, a form of billed work what it bills.
            $origin ??= match (true) {
                $input->correction instanceof CorrectionInput => new CorrectionOrigin($input->correction),
                null !== $input->billedWork => $this->billedWork->origin($input),
                default => null,
            };

            return $this->work->run(function () use ($input, $firm, $series, $regime, $settings, $issuer, $content, $party, $origin, $rateDate, $currency, $rate): Invoice {
                [$invoice, $lines] = $this->write($input, $series, $regime, $settings->rounding(), $issuer, $content, $origin, $rateDate, $currency, $rate);
                $party->addRole(PartyRole::Customer);
                $origin?->recordIn($invoice, $lines);
                $this->corrections->claim($input, null, $regime, $this->countries->for($firm->address()->countryCode));
                $this->events->record(new InvoiceIssued(
                    $invoice->id(),
                    EventFacts::kind($invoice->kind()),
                    $invoice->number(),
                    $series->id(),
                    $firm->id(),
                    $party->id(),
                    $invoice->currency()->code(),
                    EventFacts::amount($invoice->gross()),
                    EventFacts::day($invoice->issueDate()),
                    EventFacts::day($invoice->dueDate()),
                    $invoice->correctedInvoiceId(),
                ));

                return $invoice;
            });
        });
    }

    /**
     * @return array{Invoice, list<InvoiceLine>} the invoice and its lines, in the order of the input's
     */
    private function write(InvoiceInput $input, Series $series, VatRegime $regime, TotalRounding $rounding, DocumentParty $issuer, InvoiceChange $content, ?IssueOrigin $origin, \DateTimeImmutable $rateDate, Currency $currency, DocumentRate $rate): array
    {
        // A default series that is not stored yet goes first: the counter refers to it.
        if (null === $input->seriesId) {
            $this->catalog->store($series);
        }
        $number = $this->numbers->allocate($series, $input->issueDate, $input->typedNumber, null);
        if ($input->variableSymbolFollowsNumber) {
            $content = $content->withVariableSymbol(VariableSymbol::fromNumber($number));
        }
        $text = static fn (string $text): string => $origin?->withNumber($text, $number) ?? $text;
        $content = $content->withTexts($text);
        // The rules saw the order number before it held the number.
        if (mb_strlen($content->orderNumber) > Invoice::MAX_ORDER_NUMBER_LENGTH) {
            throw new IssueRefused([new IssueProblem('orderNumber', 'invoice.problem.too_long')]);
        }
        $firm = $this->instanceFirm->get();
        $country = $this->countries->for($firm->address()->countryCode);
        $home = $country->homeCurrency();
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $invoice = new Invoice($series, $number, $regime, $rounding, $currency, $issuer, $content, $this->actor->userId(), $now);
        $this->store->add($invoice);
        $lines = $this->pricing->priced($input->lines, $regime, $country, $rateDate);
        $written = [];
        foreach ($lines as $position => $line) {
            $written[] = $stored = new InvoiceLine($invoice, $position, $text($line->input->text), $line->input->unit, $line->input->rateKind, $line->input->supplyCode, $line->values, $line->amounts, $line->input->deducts, $line->input->sourceLineId);
            $this->store->addLine($stored);
        }
        $totals = $this->pricing->totals($lines, $regime, $rounding, $country);
        $invoice->assignTotals($totals);
        $invoice->fixRate($rate->rate, $rate->publishedOn, $home, VatRecap::converted($totals->summaries, $rate->rate, $home));
        $this->deductions->claim($invoice, AdvanceDeductions::deducted($input->lines));

        return [$invoice, $written];
    }
}
