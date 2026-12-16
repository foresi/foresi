<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Invoicing\Integration\Privacy;

use Doctrine\DBAL\Connection;
use Foresi\Country\CountryBundle;
use Foresi\Invoicing\Application\OriginalDocuments;
use Foresi\Invoicing\Application\SentFiles;
use Foresi\Invoicing\Contract\NumberKey;
use Foresi\Invoicing\Contract\PaymentMethod;
use Foresi\Invoicing\Domain\FirmInvoicing;
use Foresi\Invoicing\Domain\FirmMailServer;
use Foresi\Invoicing\Domain\Invoice;
use Foresi\Invoicing\Domain\InvoiceSend;
use Foresi\Invoicing\Domain\MailEncryption;
use Foresi\Invoicing\Domain\Payment;
use Foresi\Invoicing\Domain\PaymentAllocation;
use Foresi\Invoicing\Domain\PaymentSource;
use Foresi\Invoicing\Integration\Privacy\InvoicingPersonalData;
use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\AddressType;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyAddress;
use Foresi\Party\Domain\PartyKind;
use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Id;
use Foresi\Shared\Domain\Money;
use Foresi\Tests\Invoicing\Application\RecurringTestCase;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;
use Symfony\Component\Clock\Clock;

/**
 * The invoicing records about a person: the documents of their contact with
 * their lines, sends and payments, what their user did, the sends and
 * settings that hold their address, and the free text that mentions them.
 */
final class InvoicingPersonalDataTest extends RecurringTestCase
{
    private const string NAME = 'Jana Example';
    private const string EMAIL = 'jana@example.com';

    private Party $person;
    private string $userId;

    protected function setUp(): void
    {
        if (!class_exists(CountryBundle::class)) {
            self::markTestSkipped('Invoices are issued only in a country a country module supports.');
        }
        parent::setUp();
        $this->person = new Party(PartyKind::Person, self::NAME, null, null, '');
        $this->em->persist($this->person);
        $this->em->persist(new PartyAddress($this->person, AddressType::Billing, new Address('Person Street 4', 'Example City', '300 00', 'CZ')));
        $this->em->flush();
        $this->userId = Id::generate();
    }

    public function testFindsTheDocumentsOfTheContactWithTheirLinesSendsAndPayments(): void
    {
        $theirs = $this->issued($this->person, ['Work', 'Travel']);
        $other = $this->issued($this->customer, ['Work']);
        $send = $this->send($theirs, ['accounts@example.com']);
        $this->send($other, ['accounts@example.com']);
        $payment = $this->payment($theirs);
        $this->payment($other);
        $template = $this->save->create($this->recurringInput(null, ['customerId' => $this->person->id()]));
        $this->save->create($this->recurringInput());
        $this->em->flush();

        $found = $this->source()->find(new DataSubject([$this->person->id()], []));

        self::assertSame($this->sorted([
            ['invoice', $theirs->id(), 'contact'],
            ...array_map(static fn (string $line): array => ['invoice_line', $line, 'contact'], $this->lines('invoice_line', 'invoice_id', $theirs->id())),
            ['invoice_send', $send->id(), 'contact'],
            ['payment', $payment->id(), 'contact'],
            ['recurring_invoice', $template->id(), 'contact'],
            ['recurring_invoice_line', $this->lines('recurring_invoice_line', 'recurring_invoice_id', $template->id())[0], 'contact'],
            ['contact_invoicing_defaults', $this->person->id(), 'contact'],
        ]), $this->listed($found));
        self::assertCount(2, $found->of('invoice_line'));
    }

    public function testFindsWhatTheUserCreatedOwnsTrashedOrCancelled(): void
    {
        $created = $this->issued($this->customer, ['Work']);
        $trashed = $this->issued($this->customer, ['Work']);
        $untouched = $this->issued($this->customer, ['Work']);
        $send = $this->send($untouched, ['accounts@example.com'], createdBy: $this->userId);
        $recorded = $this->payment($untouched, createdBy: $this->userId);
        $cancelled = $this->payment($untouched);
        $cancelled->cancel(Clock::get()->now(), $this->userId);
        $owned = $this->save->create($this->recurringInput());
        $deleted = $this->save->create($this->recurringInput());
        $this->save->create($this->recurringInput());
        $this->em->flush();
        $this->update('invoice', $created->id(), ['created_by' => $this->userId]);
        $this->update('invoice', $trashed->id(), ['deleted_by' => $this->userId]);
        $this->update('recurring_invoice', $owned->id(), ['owner_id' => $this->userId]);
        $this->update('recurring_invoice', $deleted->id(), ['deleted_by' => $this->userId]);

        $found = $this->source()->find(new DataSubject([], [$this->userId]));

        self::assertSame($this->sorted([
            ['invoice', $created->id(), 'user'],
            ['invoice', $trashed->id(), 'user'],
            ['invoice_line', $this->lines('invoice_line', 'invoice_id', $created->id())[0], 'user'],
            ['invoice_line', $this->lines('invoice_line', 'invoice_id', $trashed->id())[0], 'user'],
            ['invoice_send', $send->id(), 'user'],
            ['payment', $recorded->id(), 'user'],
            ['payment', $cancelled->id(), 'user'],
            ['recurring_invoice', $owned->id(), 'user'],
            ['recurring_invoice', $deleted->id(), 'user'],
            ['recurring_invoice_line', $this->lines('recurring_invoice_line', 'recurring_invoice_id', $owned->id())[0], 'user'],
            ['recurring_invoice_line', $this->lines('recurring_invoice_line', 'recurring_invoice_id', $deleted->id())[0], 'user'],
        ]), $this->listed($found));
    }

    public function testFindsTheRecordsThatHoldAnAddressWhateverItsCase(): void
    {
        $billed = $this->issued($this->customer, ['Work']);
        $issued = $this->issued($this->customer, ['Work']);
        $untouched = $this->issued($this->customer, ['Work']);
        $this->update('invoice', $billed->id(), ['customer_email' => 'Jana@Example.com']);
        $this->update('invoice', $issued->id(), ['issuer_email' => self::EMAIL]);
        $to = $this->send($untouched, ['accounts@example.com', 'JANA@example.com']);
        $cc = $this->send($untouched, ['accounts@example.com'], [self::EMAIL]);
        $copy = $this->send($untouched, ['accounts@example.com'], copyTo: self::EMAIL);
        $this->send($untouched, ['xjana@example.com', 'jana@example.com.example.org']);
        $settings = FirmInvoicing::standard();
        $settings->change(\Foresi\Invoicing\Contract\TotalRounding::None, '', '', '', 'JANA@example.com', '', '');
        $this->em->persist($settings);
        $server = FirmMailServer::define('smtp.example.com', 587, MailEncryption::Starttls, self::EMAIL, 'sealed', 'invoices@example.com', 'Example Firm');
        $this->em->persist($server);
        $this->em->flush();

        $found = $this->source()->find(new DataSubject([Id::generate()], [], [self::EMAIL]));

        self::assertSame($this->sorted([
            ['invoice', $billed->id(), 'email_address'],
            ['invoice', $issued->id(), 'email_address'],
            ['invoice_line', $this->lines('invoice_line', 'invoice_id', $billed->id())[0], 'email_address'],
            ['invoice_line', $this->lines('invoice_line', 'invoice_id', $issued->id())[0], 'email_address'],
            ['invoice_send', $to->id(), 'email_address'],
            ['invoice_send', $cc->id(), 'email_address'],
            ['invoice_send', $copy->id(), 'email_address'],
            ['firm_invoicing', $settings->id(), 'email_address'],
            ['firm_mail_server', $server->id(), 'email_address'],
        ]), $this->listed($found));
    }

    public function testFindsTheMailServerByItsSenderAddress(): void
    {
        $server = FirmMailServer::define('smtp.example.com', 587, MailEncryption::Starttls, 'login', 'sealed', self::EMAIL, 'Example Firm');
        $this->em->persist($server);
        $this->em->flush();

        $found = $this->source()->find(new DataSubject([], [$this->userId], [self::EMAIL]));

        self::assertSame([['firm_mail_server', $server->id(), 'email_address']], $this->listed($found));
        $record = $found->all()[0];
        self::assertSame(['smtp.example.com · login', true], [$record->label, $record->deletable], 'The owner chooses whether the server goes.');
    }

    public function testFindsTheFreeTextThatMentionsTheNameOrTheAddress(): void
    {
        $described = $this->issued($this->customer, ['Work'], ['description' => 'Training for jana example']);
        $before = $this->issued($this->customer, ['Work'], ['textBefore' => 'Ask Jana Example']);
        $after = $this->issued($this->customer, ['Work'], ['textAfter' => 'Questions to '.self::EMAIL]);
        $reasoned = $this->issued($this->customer, ['Work']);
        $corrected = $this->issued($this->customer, ['Work']);
        $this->update('invoice', $reasoned->id(), ['deleted_reason' => 'Jana Example cancelled']);
        $this->update('invoice', $corrected->id(), ['correction_reason' => 'Jana Example returned it']);
        $lined = $this->issued($this->customer, ['Work', 'Lunch with Jana Example']);
        $body = $this->send($lined, ['accounts@example.com'], body: "Dear Jana Example,\n{link}");
        $subject = $this->send($lined, ['accounts@example.com'], subject: 'For Jana Example');
        $failed = $this->send($lined, ['accounts@example.com']);
        $this->update('invoice_send', $failed->id(), ['last_error' => 'Mailbox of jana@example.com is full']);
        $copyFailed = $this->send($lined, ['accounts@example.com']);
        $this->update('invoice_send', $copyFailed->id(), ['copy_error' => 'Jana Example refused it']);
        $coded = $this->send($lined, ['accounts@example.com']);
        $this->update('invoice_send', $coded->id(), ['payment_codes' => '[{"message":"Jana Example"}]']);
        $noted = $this->payment($lined, note: 'Paid in cash by Jana Example');
        $this->payment($lined, note: 'Paid by the firm');
        $named = $this->save->create($this->recurringInput(null, ['name' => 'Hosting of Jana Example']));
        $template = $this->save->create($this->recurringInput(null, ['description' => 'For Jana Example']));
        $templateBefore = $this->save->create($this->recurringInput(null, ['textBefore' => 'Jana Example']));
        $templateAfter = $this->save->create($this->recurringInput(null, ['textAfter' => 'Jana Example']));
        $templateLine = $this->save->create($this->recurringInput([$this->line(), $this->line(text: 'Support of Jana Example')]));
        $settings = FirmInvoicing::standard();
        $settings->change(\Foresi\Invoicing\Contract\TotalRounding::None, '', 'Jana Example signs', '', '', '', '');
        $this->em->persist($settings);
        $this->em->flush();

        $found = $this->source()->find(new DataSubject([Id::generate()], [], [self::EMAIL], [self::NAME]));

        $expected = [];
        foreach ([$described, $before, $after, $reasoned, $corrected] as $invoice) {
            $expected[] = ['invoice', $invoice->id(), 'mention'];
            $expected[] = ['invoice_line', $this->lines('invoice_line', 'invoice_id', $invoice->id())[0], 'mention'];
        }
        $expected[] = ['invoice_line', $this->lines('invoice_line', 'invoice_id', $lined->id())[1], 'mention'];
        foreach ([$body, $subject, $failed, $copyFailed, $coded] as $send) {
            $expected[] = ['invoice_send', $send->id(), 'mention'];
        }
        $expected[] = ['payment', $noted->id(), 'mention'];
        foreach ([$named, $template, $templateBefore, $templateAfter] as $recurring) {
            $expected[] = ['recurring_invoice', $recurring->id(), 'mention'];
            $expected[] = ['recurring_invoice_line', $this->lines('recurring_invoice_line', 'recurring_invoice_id', $recurring->id())[0], 'mention'];
        }
        $expected[] = ['recurring_invoice_line', $this->lines('recurring_invoice_line', 'recurring_invoice_id', $templateLine->id())[1], 'mention'];
        $expected[] = ['firm_invoicing', $settings->id(), 'mention'];
        self::assertSame($this->sorted($expected), $this->listed($found));
    }

    public function testFindsTheTextAfterOfTheFirmsSettings(): void
    {
        $settings = FirmInvoicing::standard();
        $settings->change(\Foresi\Invoicing\Contract\TotalRounding::None, '', '', 'Jana Example signs', '', '', '');
        $this->em->persist($settings);
        $this->em->flush();

        $found = $this->source()->find(new DataSubject([], [$this->userId], [], [self::NAME]));

        self::assertSame([['firm_invoicing', $settings->id(), 'mention']], $this->listed($found));
    }

    public function testARecordFoundForSeveralReasonsIsFoundByTheFirst(): void
    {
        $invoice = $this->issued($this->person, ['Work for Jana Example'], ['description' => 'Jana Example']);
        $this->update('invoice', $invoice->id(), ['created_by' => $this->userId, 'customer_email' => self::EMAIL]);
        $send = $this->send($invoice, [self::EMAIL], body: 'Jana Example', createdBy: $this->userId);
        $payment = $this->payment($invoice, note: 'Jana Example', createdBy: $this->userId);

        $found = $this->source()->find(new DataSubject([$this->person->id()], [$this->userId], [self::EMAIL], [self::NAME]));

        self::assertSame($this->sorted([
            ['invoice', $invoice->id(), 'contact'],
            ['invoice_line', $this->lines('invoice_line', 'invoice_id', $invoice->id())[0], 'contact'],
            ['invoice_send', $send->id(), 'contact'],
            ['payment', $payment->id(), 'contact'],
            ['contact_invoicing_defaults', $this->person->id(), 'contact'],
        ]), $this->listed($found));

        $byUser = $this->source()->find(new DataSubject([Id::generate()], [$this->userId], [self::EMAIL], [self::NAME]));

        self::assertSame(['user', 'user', 'user', 'user'], array_map(static fn (FoundRecord $record): string => $record->by->value, $byUser->all()));
    }

    public function testFindsNothingOfOtherPeople(): void
    {
        $invoice = $this->issued($this->customer, ['Work'], ['description' => 'Jana Exampleová']);
        $this->send($invoice, ['accounts@example.com'], body: 'Dear customer');
        $this->payment($invoice, note: 'Paid');
        $this->save->create($this->recurringInput());

        $found = $this->source()->find(new DataSubject([Id::generate()], [$this->userId], ['nobody@example.com'], ['Petr Example']));

        self::assertSame([], $this->listed($found));
        self::assertSame([['contact_invoicing_defaults', $this->person->id(), 'contact']], $this->listed($this->source()->find(new DataSubject([$this->person->id()], []))), 'The defaults of a contact are made with it.');
    }

    public function testExportsTheValuesOfTheFoundRecords(): void
    {
        $invoice = $this->issued($this->person, ['Work']);
        $send = $this->send($invoice, [self::EMAIL]);
        $this->update('invoice_send', $send->id(), ['first_read_at' => '2026-11-02 12:00:00', 'read_count' => 3]);
        $payment = $this->payment($invoice, note: 'Cash');
        $template = $this->save->create($this->recurringInput(null, ['customerId' => $this->person->id()]));
        $settings = FirmInvoicing::standard();
        $settings->change(\Foresi\Invoicing\Contract\TotalRounding::None, '', '', '', self::EMAIL, '', '');
        $this->em->persist($settings);
        $server = FirmMailServer::define('smtp.example.com', 587, MailEncryption::Starttls, self::EMAIL, 'sealed', self::EMAIL, self::NAME);
        $this->em->persist($server);
        $this->em->flush();
        $this->em->clear();
        $subject = new DataSubject([$this->person->id()], [], [self::EMAIL]);
        $export = new InMemoryPersonalDataExport();

        $this->source()->export($subject, $this->source()->find($subject), $export);

        self::assertSame(['invoice', 'invoice_line', 'invoice_send', 'payment', 'recurring_invoice', 'recurring_invoice_line', 'contact_invoicing_defaults', 'firm_invoicing', 'firm_mail_server'], array_keys($export->records));
        $values = $export->valuesOf('invoice', $invoice->id());
        self::assertIsArray($values);
        self::assertIsArray($values['customer']);
        self::assertSame([$invoice->id(), self::NAME, 'Consulting'], [$values['id'], $values['customer']['name'], $values['description']]);
        self::assertSame($this->person->id(), $values['customer_party_id']);
        $line = $export->valuesOf('invoice_line', $this->lines('invoice_line', 'invoice_id', $invoice->id())[0]);
        self::assertSame('Work', $line['text'] ?? null);
        $sent = $export->valuesOf('invoice_send', $send->id());
        self::assertIsArray($sent);
        self::assertSame([[self::EMAIL], '2026-11-02T12:00:00.000000+00:00', 3], [$sent['recipients_to'], $sent['first_read_at'], $sent['read_count']]);
        self::assertSame('Cash', $export->valuesOf('payment', $payment->id())['note'] ?? null);
        self::assertSame($template->id(), $export->valuesOf('recurring_invoice', $template->id())['id'] ?? null);
        self::assertSame($this->person->id(), $export->valuesOf('contact_invoicing_defaults', $this->person->id())['party_id'] ?? null);
        self::assertSame(self::EMAIL, $export->valuesOf('firm_invoicing', $settings->id())['contact_email'] ?? null);
        $mailServer = $export->valuesOf('firm_mail_server', $server->id());
        self::assertIsArray($mailServer);
        self::assertSame([self::EMAIL, self::NAME], [$mailServer['username'], $mailServer['from_name']]);
        self::assertArrayNotHasKey('sealed_secret', $mailServer);
        self::assertCount(9, array_merge(...array_values(array_map(array_keys(...), $export->records))));
    }

    public function testExportsTheSentPdfsAndTheOriginalsThatExist(): void
    {
        $invoice = $this->issued($this->person, ['Work']);
        $send = $this->send($invoice, [self::EMAIL]);
        $missing = $this->send($invoice, [self::EMAIL]);
        $sentFiles = self::getContainer()->get(SentFiles::class);
        $sentFiles->remove($missing->id());
        $originals = self::getContainer()->get(OriginalDocuments::class);
        $key = $originals->store($invoice->id(), '%PDF-original');
        $this->update('invoice', $invoice->id(), ['original_pdf_key' => $key, 'original_pdf_sha256' => hash('sha256', '%PDF-original')]);
        $other = $this->issued($this->person, ['Work']);
        $this->update('invoice', $other->id(), ['original_pdf_key' => '../'.$key]);
        $this->em->clear();
        $subject = new DataSubject([$this->person->id()], []);
        $export = new InMemoryPersonalDataExport();

        $this->source()->export($subject, $this->source()->find($subject), $export);

        $number = $this->number($invoice);
        self::assertSame([
            ['record' => 'invoice', 'id' => $invoice->id(), 'name' => $number.'.pdf', 'path' => $this->parameter('app.original_documents_dir').'/'.$key],
            ['record' => 'invoice_send', 'id' => $send->id(), 'name' => $number.'.pdf', 'path' => $this->parameter('app.sent_documents_dir').'/'.$send->id().'.pdf'],
        ], $export->files);
        self::assertSame('%PDF-original', file_get_contents($export->files[0]['path']));
        self::assertCount(2, $export->records['invoice_send'] ?? []);
    }

    public function testExportsOnlyTheFoundRecords(): void
    {
        $invoice = $this->issued($this->person, ['Work']);
        $this->issued($this->customer, ['Work']);
        $export = new InMemoryPersonalDataExport();

        $this->source()->export(new DataSubject([$this->person->id()], []), new FoundRecords(new FoundRecord('invoice', $invoice->id(), \Foresi\Shared\Contract\Privacy\FoundBy::Contact)), $export);

        self::assertSame([$invoice->id()], array_keys($export->records['invoice'] ?? []));
        self::assertSame(['invoice'], array_keys($export->records));
    }

    public function testErasureKeepsTheInvoicesWithTheirLinesSendsAndPaymentsUnchanged(): void
    {
        $invoice = $this->issued($this->person, ['Work for Jana Example'], ['description' => 'Training of Jana Example']);
        $send = $this->send($invoice, [self::EMAIL], body: 'Dear Jana Example, {link}');
        $payment = $this->payment($invoice, note: 'Paid by Jana Example');
        $mentioned = $this->issued($this->customer, ['Work'], ['textBefore' => 'Ask Jana Example']);
        $subject = new DataSubject([$this->person->id()], [], [self::EMAIL], [self::NAME]);
        $found = $this->source()->find($subject);
        $before = $this->rows(['invoice', 'invoice_line', 'invoice_send', 'payment']);
        $this->em->clear();

        [$outcome, $context] = $this->erase($subject, $found);

        $expected = [];
        foreach ($found->all() as $record) {
            if (\in_array($record->record, ['invoice', 'invoice_line', 'invoice_send', 'payment'], true)) {
                $expected[] = [$record->record, $record->id, 'retained'];
            }
        }
        self::assertContains(['invoice', $mentioned->id(), 'retained'], $expected);
        self::assertContains(['invoice_send', $send->id(), 'retained'], $expected);
        self::assertContains(['payment', $payment->id(), 'retained'], $expected);
        self::assertSame($this->sorted($expected), $this->sorted(array_values(array_filter($this->results($outcome), static fn (array $result): bool => 'retained' === $result[2]))));
        foreach ($outcome->retained() as $retained) {
            self::assertSame('Accounting and tax records (VAT Act § 35(2), Accounting Act § 31(2))', $retained->legalBasis);
            self::assertNull($retained->retainedUntil);
        }
        self::assertSame($before, $this->rows(['invoice', 'invoice_line', 'invoice_send', 'payment']));
        self::assertSame([], $context->workAfterwards());
        self::assertFileExists($this->parameter('app.sent_documents_dir').'/'.$send->id().'.pdf');
    }

    public function testErasureEndsTheRecurringInvoicesOfThePersonAndErasesThem(): void
    {
        $theirs = $this->save->create($this->recurringInput([$this->line(text: 'Support of Jana Example')], ['customerId' => $this->person->id(), 'name' => 'Hosting of Jana Example', 'description' => 'For Jana Example']));
        $mentioning = $this->save->create($this->recurringInput(null, ['textAfter' => 'Questions to '.self::EMAIL]));
        $owned = $this->save->create($this->recurringInput(null, ['textBefore' => 'Signed by Jana Example']));
        $this->em->flush();
        $this->update('recurring_invoice', $owned->id(), ['owner_id' => $this->userId]);
        $subject = new DataSubject([$this->person->id()], [$this->userId], [self::EMAIL], [self::NAME]);
        $found = $this->source()->find($subject);
        $this->em->clear();

        [$outcome] = $this->erase($subject, $found);

        $results = $this->results($outcome);
        foreach ([$theirs, $mentioning, $owned] as $template) {
            self::assertContains(['recurring_invoice', $template->id(), 'erased'], $results);
            self::assertContains(['recurring_invoice_line', $this->lines('recurring_invoice_line', 'recurring_invoice_id', $template->id())[0], 'erased'], $results);
        }
        $erased = $this->templateRow($theirs->id());
        self::assertSame(['Hosting of [erased]', 'For [erased]', self::IBAN, 'ended'], [$erased['name'], $erased['description'], $erased['bank_account'], $erased['state']]);
        self::assertNull($erased['next_occurrence']);
        self::assertSame('Support of [erased]', $this->lineRows($theirs->id())[0]['text']);
        $other = $this->templateRow($mentioning->id());
        self::assertSame(['Questions to [erased]', 'active', self::IBAN, $this->customer->id()], [$other['text_after'], $other['state'], $other['bank_account'], $other['customer_id']]);
        $work = $this->templateRow($owned->id());
        self::assertSame(['Signed by [erased]', 'active', $this->userId], [$work['text_before'], $work['state'], $work['owner_id']]);
    }

    public function testErasureDeletesTheDefaultsOfTheContactAndKeepsAMailServerThatSendsAsThePersonUnlessChosen(): void
    {
        $server = FirmMailServer::define('smtp.example.com', 587, MailEncryption::Starttls, self::EMAIL, 'sealed', self::EMAIL, self::NAME);
        $this->em->persist($server);
        $this->em->flush();
        $subject = new DataSubject([$this->person->id()], [], [self::EMAIL]);
        $found = $this->source()->find($subject);
        $this->em->clear();

        [$outcome] = $this->erase($subject, $found);

        self::assertSame($this->sorted([
            ['contact_invoicing_defaults', $this->person->id(), 'deleted'],
            ['firm_mail_server', $server->id(), 'kept'],
        ]), $this->sorted($this->results($outcome)));
        self::assertSame(1, $this->rowCount('firm_mail_server', 'id', $server->id()), 'The firm still sends with it.');
    }

    public function testErasureDeletesAMailServerThatSendsAsThePersonWhenTheOwnerChoseTo(): void
    {
        $server = FirmMailServer::define('smtp.example.com', 587, MailEncryption::Starttls, self::EMAIL, 'sealed', self::EMAIL, self::NAME);
        $this->em->persist($server);
        $this->em->flush();
        $subject = new DataSubject([$this->person->id()], [], [self::EMAIL]);
        $found = $this->source()->find($subject);
        $this->em->clear();

        [$outcome, $context] = $this->erase($subject, $found, [['firm_mail_server', $server->id()]]);

        self::assertSame($this->sorted([
            ['contact_invoicing_defaults', $this->person->id(), 'deleted'],
            ['firm_mail_server', $server->id(), 'deleted'],
        ]), $this->sorted($this->results($outcome)));
        self::assertSame(0, $this->rowCount('invoicing_party_default', 'party_id', $this->person->id()));
        self::assertSame(0, $this->rowCount('firm_mail_server', 'id', $server->id()));
        self::assertSame(1, $this->rowCount('party', 'id', $this->person->id()), 'The contact itself is Party\'s to erase.');
        self::assertSame([], $context->workAfterwards());
    }

    public function testErasureClearsTheFirmsContactAddressOfThePersonAndTheMentionsOnly(): void
    {
        $settings = FirmInvoicing::standard();
        $settings->change(\Foresi\Invoicing\Contract\TotalRounding::None, '0308', 'Ask Jana Example', 'Thank you', 'Jana@Example.com', '+420 600 000 000', 'https://example.com');
        $this->em->persist($settings);
        $this->em->flush();
        $subject = new DataSubject([Id::generate()], [], [self::EMAIL], [self::NAME]);
        $found = $this->source()->find($subject);
        $this->em->clear();

        [$outcome] = $this->erase($subject, $found);

        self::assertSame([['firm_invoicing', $settings->id(), 'erased']], $this->results($outcome));
        $row = $this->connection()->fetchAssociative('SELECT * FROM firm_invoicing WHERE id = ?', [$settings->id()]);
        self::assertIsArray($row);
        self::assertSame(['Ask [erased]', 'Thank you', '', '+420 600 000 000', 'https://example.com', '0308'], [$row['text_before'], $row['text_after'], $row['contact_email'], $row['contact_phone'], $row['contact_web'], $row['constant_symbol']]);
    }

    public function testErasureOfAFirmsSettingsThatOnlyMentionThePersonKeepsTheAddress(): void
    {
        $settings = FirmInvoicing::standard();
        $settings->change(\Foresi\Invoicing\Contract\TotalRounding::None, '', '', 'Jana Example signs', 'office@example.com', '', '');
        $this->em->persist($settings);
        $this->em->flush();
        $subject = new DataSubject([], [$this->userId], [], [self::NAME]);
        $found = $this->source()->find($subject);
        $this->em->clear();

        [$outcome] = $this->erase($subject, $found);

        self::assertSame([['firm_invoicing', $settings->id(), 'erased']], $this->results($outcome));
        self::assertSame(['[erased] signs', 'office@example.com'], $this->connection()->fetchNumeric('SELECT text_after, contact_email FROM firm_invoicing'));
    }

    public function testErasureGivesARecordThatIsGoneAsDeleted(): void
    {
        $gone = Id::generate();

        $outcome = $this->source()->erase(new DataSubject([$this->person->id()], []), new FoundRecords(new FoundRecord('recurring_invoice', $gone, \Foresi\Shared\Contract\Privacy\FoundBy::Contact), new FoundRecord('invoice', $gone, \Foresi\Shared\Contract\Privacy\FoundBy::Contact)), new ErasureContext(Id::generate(), Clock::get()->now()));

        self::assertSame([['recurring_invoice', $gone, 'deleted'], ['invoice', $gone, 'retained']], $this->results($outcome));
    }

    /**
     * Erases as the Privacy module does: in a transaction, one flush at the end.
     *
     * @param list<array{string, string}> $deletions the records the owner chose to delete whole
     *
     * @return array{ErasureOutcome, ErasureContext}
     */
    private function erase(DataSubject $subject, FoundRecords $found, array $deletions = []): array
    {
        $context = new ErasureContext(Id::generate(), Clock::get()->now(), $deletions);
        $outcome = $this->em->wrapInTransaction(function () use ($subject, $found, $context): ErasureOutcome {
            $outcome = $this->source()->erase($subject, $found, $context);
            $this->em->flush();

            return $outcome;
        });
        $this->em->clear();
        self::assertCount(\count($found), $outcome->records, 'Every found record has an outcome.');

        return [$outcome, $context];
    }

    /**
     * @return list<array{string, string, string}>
     */
    private function results(ErasureOutcome $outcome): array
    {
        return array_map(static fn (RecordErasure $record): array => [$record->record, $record->id, $record->result->value], $outcome->records);
    }

    /**
     * @param list<string> $tables
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function rows(array $tables): array
    {
        $rows = [];
        foreach ($tables as $table) {
            $rows[$table] = $this->connection()->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY id');
        }

        return $rows;
    }

    private function rowCount(string $table, string $column, string $value): int
    {
        return \count($this->connection()->fetchFirstColumn('SELECT 1 FROM '.$table.' WHERE '.$column.' = ?', [$value]));
    }

    private function source(): InvoicingPersonalData
    {
        $container = self::getContainer();

        return new InvoicingPersonalData($this->em, $container->get(RecordValues::class), $container->get(PersonalValues::class), $this->parameter('app.sent_documents_dir'), $this->parameter('app.original_documents_dir'));
    }

    private function parameter(string $name): string
    {
        $value = self::getContainer()->getParameter($name);
        self::assertIsString($value);

        return $value;
    }

    /**
     * @param list<string>         $lines
     * @param array<string, mixed> $overrides
     */
    private function issued(Party $customer, array $lines, array $overrides = []): Invoice
    {
        $invoice = $this->issue->issue($this->input(array_map(fn (string $text): \Foresi\Invoicing\Contract\LineInput => $this->line(text: $text), $lines), ['customerId' => $customer->id(), ...$overrides]));
        $this->em->flush();

        return $invoice;
    }

    /**
     * @param list<string> $to
     * @param list<string> $cc
     */
    private function send(Invoice $invoice, array $to, array $cc = [], ?string $copyTo = null, string $subject = 'Invoice', string $body = '{link}', ?string $createdBy = null): InvoiceSend
    {
        $id = Id::generate();
        $key = self::getContainer()->get(SentFiles::class)->store($id, '%PDF-sent');
        $send = InvoiceSend::queue($id, $invoice, $to, $cc, $copyTo, $subject, $body, $createdBy, Clock::get()->now(), hash('sha256', $id), null === $copyTo ? null : hash('sha256', 'copy'.$id), $key, hash('sha256', '%PDF-sent'));
        $this->em->persist($send);
        $this->em->flush();

        return $send;
    }

    private function payment(Invoice $invoice, string $note = '', ?string $createdBy = null): Payment
    {
        $now = Clock::get()->now();
        $payment = new Payment($now, Money::of('10.00', Currency::of('CZK')), PaymentMethod::BankTransfer, PaymentSource::Manual, null, $note, $createdBy, $now);
        $this->em->persist($payment);
        $this->em->persist(new PaymentAllocation($payment, $invoice, Money::of('10.00', Currency::of('CZK'))));
        $this->em->flush();

        return $payment;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function update(string $table, string $id, array $values): void
    {
        $this->connection()->update($table, $values, ['id' => $id]);
    }

    /**
     * @return list<string> the ids of the lines of a document, in their order
     */
    private function lines(string $table, string $parent, string $id): array
    {
        return array_values(array_filter($this->connection()->fetchFirstColumn('SELECT id FROM '.$table.' WHERE '.$parent.' = ? ORDER BY position', [$id]), \is_string(...)));
    }

    private function number(Invoice $invoice): string
    {
        $number = $this->connection()->fetchOne('SELECT number FROM invoice WHERE id = ?', [$invoice->id()]);
        self::assertIsString($number);

        return NumberKey::of($number);
    }

    private function connection(): Connection
    {
        return $this->em->getConnection();
    }

    /**
     * @return list<array{string, string, string}>
     */
    private function listed(FoundRecords $found): array
    {
        return $this->sorted(array_map(static fn (FoundRecord $record): array => [$record->record, $record->id, $record->by->value], $found->all()));
    }

    /**
     * @param list<array{string, string, string}> $records
     *
     * @return list<array{string, string, string}>
     */
    private function sorted(array $records): array
    {
        sort($records);

        return $records;
    }
}
