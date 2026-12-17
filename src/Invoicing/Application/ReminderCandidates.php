<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application;

use Foresi\Invoicing\Domain\FirmReminders;
use Foresi\Party\Contract\RestrictedContacts;

/**
 * The invoices worth a reminder on a day, oldest due first: those
 * RemindableInvoices finds, page after page, whose open amount reaches the
 * minimum and whose customer's contact is not restricted that day on a
 * person's erasure request (GDPR Art. 18), which takes no reminder. Paging on
 * past what the open amounts and the restrictions leave out means invoices
 * that owe nothing or may not be reminded never hold back one that is due,
 * however many sit ahead of it.
 * The caller stops taking when it has enough; no page is read beyond that.
 */
final readonly class ReminderCandidates
{
    private const int PAGE = 500;
    /** One outstanding() call per this many invoices. */
    private const int BATCH = 100;

    public function __construct(private RemindableInvoices $remindable, private InvoiceBalances $balances, private RestrictedContacts $restricted)
    {
    }

    /**
     * @return \Generator<int, RemindableInvoice>
     */
    public function worthReminding(FirmReminders $settings, \DateTimeImmutable $today): \Generator
    {
        $after = null;
        do {
            $page = $this->remindable->due($settings, $today, self::PAGE, $after);
            foreach (array_chunk($page, self::BATCH) as $batch) {
                $outstanding = $this->balances->outstanding(array_map(static fn (RemindableInvoice $invoice): string => $invoice->invoiceId, $batch));
                $restricted = $this->restricted->of(array_map(static fn (RemindableInvoice $invoice): string => $invoice->customerId, $batch), $today);
                foreach ($batch as $candidate) {
                    if (!\in_array($candidate->customerId, $restricted, true) && $settings->isWorthReminding($outstanding[$candidate->invoiceId])) {
                        yield $candidate;
                    }
                }
            }
            $last = end($page);
            $after = false === $last ? null : $last->invoiceId;
        } while (self::PAGE === \count($page));
    }
}
