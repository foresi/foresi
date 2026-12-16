<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Integration\Privacy;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Foresi\Invoicing\Application\OriginalDocuments;
use Foresi\Invoicing\Application\SentFiles;
use Foresi\Invoicing\Contract\DocumentParty;
use Foresi\Invoicing\Contract\NumberKey;
use Foresi\Invoicing\Domain\FirmInvoicing;
use Foresi\Invoicing\Domain\FirmMailServer;
use Foresi\Invoicing\Domain\Invoice;
use Foresi\Invoicing\Domain\InvoiceLine;
use Foresi\Invoicing\Domain\InvoiceSend;
use Foresi\Invoicing\Domain\PartyInvoicingDefault;
use Foresi\Invoicing\Domain\Payment;
use Foresi\Invoicing\Domain\RecurringInvoice;
use Foresi\Invoicing\Domain\RecurringInvoiceLine;
use Foresi\Party\Domain\Address;
use Foresi\Privacy\Contract\Mentions;
use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\PersonalData;
use Foresi\Shared\Contract\Privacy\PersonalDataExport;
use Foresi\Shared\Contract\Privacy\PersonalDataSource;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Shared\Contract\Privacy\RetainedDocument;
use Foresi\Shared\Contract\Privacy\Retention;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The invoicing records about a person (ADR 0058): the invoices and recurring
 * invoices of their contact, with the lines, the sends and the payments of
 * those, the sends to their e-mail addresses, what their user created or
 * owns, the free text that mentions them, and the firm's settings that hold
 * their e-mail address. A record found for several reasons is found by the
 * first of Contact, User, EmailAddress and Mention.
 *
 * Erasure keeps the invoices with their lines, sends and payments unchanged:
 * they are accounting and tax records, retained to the end of the period the
 * firm's country sets, counted from the date of each. The person's recurring
 * invoices are ended and their personal values erased, their invoicing
 * defaults and a mail server that sends as them are deleted, the firm's
 * contact address is cleared when it is theirs, and every other record only
 * loses the mentions of them.
 *
 * When the period of a retained record ends, it is erased as any other: an
 * invoice of the person's contact loses the copy of the customer and its
 * original PDF, a send of it its recipients, the customer's name and its PDF,
 * and every retained record the mentions of the person. The names and the
 * address are known by then only from those copies of the customer, so they
 * are read before anything is erased. Amounts, numbers and dates stay.
 */
final readonly class InvoicingPersonalData implements PersonalDataSource
{
    public const string INVOICE = 'invoice';
    public const string INVOICE_LINE = 'invoice_line';
    public const string INVOICE_SEND = 'invoice_send';
    public const string PAYMENT = 'payment';
    public const string RECURRING_INVOICE = 'recurring_invoice';
    public const string RECURRING_INVOICE_LINE = 'recurring_invoice_line';
    public const string CONTACT_DEFAULTS = 'contact_invoicing_defaults';
    public const string FIRM_INVOICING = 'firm_invoicing';
    public const string FIRM_MAIL_SERVER = 'firm_mail_server';

    /** The entity of each kind of record. */
    private const array ENTITIES = [
        self::INVOICE => Invoice::class,
        self::INVOICE_LINE => InvoiceLine::class,
        self::INVOICE_SEND => InvoiceSend::class,
        self::PAYMENT => Payment::class,
        self::RECURRING_INVOICE => RecurringInvoice::class,
        self::RECURRING_INVOICE_LINE => RecurringInvoiceLine::class,
        self::CONTACT_DEFAULTS => PartyInvoicingDefault::class,
        self::FIRM_INVOICING => FirmInvoicing::class,
        self::FIRM_MAIL_SERVER => FirmMailServer::class,
    ];

    /** The key of a stored PDF, as DiskSentFiles writes it. */
    private const string FILE_KEY = '/^(?:[0-9a-f-]{36}\/)?[0-9a-f-]{36}\.pdf$/D';

    /** Dates and times as the other values of a record give them. */
    private const string DATE_TIME = 'Y-m-d\\TH:i:s.uP';

    private const int BATCH = 500;

    /** The records erasure keeps unchanged, as the kind of document each is kept as. */
    private const array RETAINED = [
        self::INVOICE => RetainedDocument::IssuedInvoice,
        self::INVOICE_LINE => RetainedDocument::IssuedInvoice,
        self::INVOICE_SEND => RetainedDocument::Delivery,
        self::PAYMENT => RetainedDocument::Payment,
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
        private PersonalValues $personal,
        private Retention $retention,
        private SentFiles $sentFiles,
        private OriginalDocuments $originals,
        #[Autowire(param: 'app.sent_documents_dir')]
        private string $sentDocuments,
        #[Autowire(param: 'app.original_documents_dir')]
        private string $originalDocuments,
    ) {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        $found = [];
        foreach (FoundBy::cases() as $by) {
            $invoices = $this->invoices($subject, $by);
            $recurring = $this->recurringInvoices($subject, $by);
            $kinds = [
                self::INVOICE => $invoices,
                self::INVOICE_LINE => [...$this->children('invoice_line', 'invoice_id', $invoices), ...$this->mentioning($subject, $by, 'invoice_line', ['text'])],
                self::INVOICE_SEND => [...$this->children('invoice_send', 'invoice_id', $invoices), ...$this->sends($subject, $by)],
                self::PAYMENT => [...$this->children('payment_allocation', 'invoice_id', $invoices, 'payment_id'), ...$this->payments($subject, $by)],
                self::RECURRING_INVOICE => $recurring,
                self::RECURRING_INVOICE_LINE => [...$this->children('recurring_invoice_line', 'recurring_invoice_id', $recurring), ...$this->mentioning($subject, $by, 'recurring_invoice_line', ['text'])],
                self::CONTACT_DEFAULTS => FoundBy::Contact === $by ? $this->linked('invoicing_party_default', ['party_id'], $subject->partyIds) : [],
                self::FIRM_INVOICING => $this->firmInvoicing($subject, $by),
                self::FIRM_MAIL_SERVER => FoundBy::EmailAddress === $by ? $this->holding('firm_mail_server', ['username', 'from_address'], $subject->emailAddresses) : [],
            ];
            foreach ($kinds as $kind => $ids) {
                foreach ($ids as $id) {
                    $found[] = self::FIRM_MAIL_SERVER === $kind
                        // The firm may still need it to send its invoices: the owner chooses whether it goes.
                        ? new FoundRecord($kind, $id, $by, $this->serverLabel($id), true)
                        : new FoundRecord($kind, $id, $by);
                }
            }
        }

        return new FoundRecords(...$found);
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        foreach (self::ENTITIES as $kind => $class) {
            $ids = array_map(static fn (FoundRecord $record): string => $record->id, $found->of($kind));
            foreach (array_chunk($ids, self::BATCH) as $batch) {
                foreach ($this->em->getRepository($class)->findBy(['id' => $batch]) as $entity) {
                    $this->write($kind, $entity, $export);
                }
            }
        }
    }

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        /** @var array<string, array<string, object>> $entities by kind and id */
        $entities = [];
        foreach (self::ENTITIES as $kind => $class) {
            $entities[$kind] = $this->entities($class, array_map(static fn (FoundRecord $record): string => $record->id, $found->of($kind)));
        }
        // Read before anything is erased: the copies of the customer are what still name the person.
        $named = $context->retentionEnded ? $this->named($subject, $entities) : $subject;

        $erasures = [];
        foreach ($found->all() as $record) {
            $entity = $entities[$record->record][$record->id] ?? null;
            $document = self::RETAINED[$record->record] ?? null;
            $erasures[] = match (true) {
                null === $document => null === $entity ? RecordErasure::deleted($record->record, $record->id) : $this->eraseOne($subject, $record, $entity, $context),
                $context->retentionEnded => null === $entity ? RecordErasure::deleted($record->record, $record->id) : $this->eraseRetained($named, $record, $entity, $context),
                default => $this->retention->retained($record->record, $record->id, $document, null === $entity ? null : $this->dated($entity)),
            };
        }

        return new ErasureOutcome(...$erasures);
    }

    /**
     * The day a retained record's period counts from.
     */
    private function dated(object $entity): ?\DateTimeImmutable
    {
        return match (true) {
            // A country counts the period from the taxable supply, from the accounting period of the
            // document, or from the day a correction is decisive for: the latest of them keeps the
            // document as long as any of them asks.
            $entity instanceof Invoice => max(array_filter([$entity->issueDate(), $entity->taxPointDate(), $entity->decisiveDate()])),
            $entity instanceof InvoiceLine => $this->dated($entity->invoice()),
            // Delivered when it left; one that never left is a record of the try, made when it was asked for.
            $entity instanceof InvoiceSend => $entity->sentAt() ?? $entity->createdAt(),
            $entity instanceof Payment => $entity->receivedOn(),
            default => null,
        };
    }

    /**
     * Erases a retained record whose period has ended, as a record erasure
     * need not keep: the values that are the person's own when it is about
     * them, else the mentions of them only.
     */
    private function eraseRetained(DataSubject $named, FoundRecord $record, object $entity, ErasureContext $context): RecordErasure
    {
        switch (true) {
            case $entity instanceof Invoice && $this->isAbout($entity, $named):
                $this->eraseCustomer($named, $entity, $context);
                break;
            case $entity instanceof InvoiceSend:
                $this->eraseSend($named, $entity, $context);
                break;
            case $entity instanceof Payment:
                $this->erasePayment($named, $entity);
                break;
            default:
                $this->personal->eraseMentions($entity, $named);
        }

        return RecordErasure::erased($record->record, $record->id);
    }

    /**
     * The copy of the customer is rebuilt with its personal values erased,
     * its country kept, and the original PDF another system drew, which shows
     * the customer too, goes once the erasure is stored. The issuer is the
     * firm, and the bank account the firm's own, which the customer paid to.
     */
    private function eraseCustomer(DataSubject $named, Invoice $invoice, ErasureContext $context): void
    {
        $this->personal->erase($invoice, $named, ['customer', 'issuer', 'bankAccount']);
        $customer = $invoice->customer();
        $erased = static fn (?string $value): ?string => null === $value || '' === $value ? $value : PersonalData::ERASED;
        $original = $invoice->originalPdfKey();
        $invoice->eraseCustomer(new DocumentParty(
            PersonalData::ERASED,
            $erased($customer->registrationNumber),
            $erased($customer->vatId),
            new Address($erased($customer->address->street) ?? '', $erased($customer->address->city) ?? '', $erased($customer->address->postalCode) ?? '', $customer->address->countryCode),
            $erased($customer->registerEntry) ?? '',
            $erased($customer->email),
            $erased($customer->phone) ?? '',
            $erased($customer->web) ?? '',
            // Images of the firm's own library, never deleted (FirmImages).
            $customer->logo,
            $customer->stamp,
        ));
        if (null !== $original) {
            $id = $invoice->id();
            $context->afterwards(fn () => $this->originals->remove($id));
        }
    }

    /**
     * A send is frozen when it is queued, so its values are replaced in its
     * row. A send of the person's invoice loses its recipients, the customer's
     * name, its PDF and its links; any other only the person's addresses and
     * the mentions of them. The firm's own values stay.
     */
    private function eraseSend(DataSubject $named, InvoiceSend $send, ErasureContext $context): void
    {
        $about = $this->isAbout($send->invoice(), $named);
        $recipient = static fn (string $address): string => $about || $named->hasEmailAddress($address) ? PersonalData::ERASED : $address;
        $copyTo = $send->copyTo();
        $codes = $this->em->getClassMetadata(InvoiceSend::class)->getFieldValue($send, 'paymentCodes');
        $this->connection()->update('invoice_send', [
            'recipients_to' => array_map($recipient, $send->to()),
            'recipients_cc' => array_map($recipient, $send->cc()),
            'copy_to' => null !== $copyTo && $named->hasEmailAddress($copyTo) ? PersonalData::ERASED : $copyTo,
            'customer_name' => $about ? PersonalData::ERASED : $send->customerName(),
            'subject' => mb_substr((string) Mentions::replace($named, $send->subject()), 0, InvoiceSend::MAX_SUBJECT),
            'body' => mb_substr((string) Mentions::replace($named, $send->body()), 0, InvoiceSend::MAX_BODY),
            'last_error' => $this->shortened(Mentions::replace($named, $send->lastError())),
            'copy_error' => $this->shortened(Mentions::replace($named, $send->copyError())),
            'payment_codes' => Mentions::replaceIn($named, $codes),
        ], ['id' => $send->id()], ['recipients_to' => Types::JSON, 'recipients_cc' => Types::JSON, 'payment_codes' => Types::JSON]);
        if ($about) {
            $send->revoke($context->at);
            $id = $send->id();
            $context->afterwards(fn () => $this->sentFiles->remove($id));
        }
    }

    private function erasePayment(DataSubject $named, Payment $payment): void
    {
        // The note is frozen with the payment, so it is replaced in its row.
        $this->connection()->update('payment', ['note' => mb_substr((string) Mentions::replace($named, $payment->note()), 0, Payment::MAX_NOTE)], ['id' => $payment->id()]);
    }

    private function shortened(?string $error): ?string
    {
        return null === $error ? null : mb_substr($error, 0, InvoiceSend::MAX_ERROR);
    }

    /**
     * The subject with the names and the addresses the retained copies of the
     * customer still hold of them, from their invoices and the sends of those.
     *
     * @param array<string, array<string, object>> $entities by kind and id
     */
    private function named(DataSubject $subject, array $entities): DataSubject
    {
        $names = $subject->names;
        $addresses = $subject->emailAddresses;
        foreach ($entities[self::INVOICE] as $invoice) {
            if ($invoice instanceof Invoice && $this->isAbout($invoice, $subject)) {
                $names[] = $invoice->customer()->name;
                $addresses[] = $invoice->customer()->email ?? '';
            }
        }
        foreach ($entities[self::INVOICE_SEND] as $send) {
            if ($send instanceof InvoiceSend && $this->isAbout($send->invoice(), $subject)) {
                $names[] = $send->customerName();
            }
        }

        return new DataSubject($subject->partyIds, $subject->userIds, $addresses, $names);
    }

    private function isAbout(Invoice $invoice, DataSubject $subject): bool
    {
        return \in_array($invoice->customerParty()->id(), $subject->partyIds, true);
    }

    private function eraseOne(DataSubject $subject, FoundRecord $record, object $entity, ErasureContext $context): RecordErasure
    {
        $about = FoundBy::Contact === $record->by;
        switch (true) {
            case $entity instanceof FirmMailServer && !$context->deletes($record->record, $record->id):
                return RecordErasure::kept($record->record, $record->id);
            case $entity instanceof FirmMailServer: // A server that signs in or sends as the person goes with its sealed secret.
            case $entity instanceof PartyInvoicingDefault: // The terms of the person's contact.
                $this->em->remove($entity);

                return RecordErasure::deleted($record->record, $record->id);
            case $entity instanceof RecurringInvoice:
                if ($about) {
                    // The bank account is the firm's own, which the customer pays to.
                    $this->personal->erase($entity, $subject, ['bankAccount']);
                    // Nothing issues another invoice to a person who is erased.
                    $entity->end($context->at);
                } else {
                    $this->personal->eraseMentions($entity, $subject);
                }
                break;
            case $entity instanceof FirmInvoicing:
                $this->personal->eraseMentions($entity, $subject);
                if ($subject->hasEmailAddress($entity->contactEmail())) {
                    // The firm's other contacts stay: only the address is known to be the person's.
                    $entity->change($entity->rounding(), $entity->constantSymbol(), $entity->textBefore(), $entity->textAfter(), '', $entity->contactPhone(), $entity->contactWeb());
                }
                break;
            default:
                $about ? $this->personal->erase($entity, $subject) : $this->personal->eraseMentions($entity, $subject);
        }

        return RecordErasure::erased($record->record, $record->id);
    }

    private function serverLabel(string $id): ?string
    {
        $server = $this->em->find(FirmMailServer::class, $id);

        return null === $server ? null : $server->host().' · '.$server->username();
    }

    /**
     * @param class-string $class
     * @param list<string> $ids
     *
     * @return array<string, object> by id
     */
    private function entities(string $class, array $ids): array
    {
        $entities = [];
        $metadata = $this->em->getClassMetadata($class);
        foreach (array_chunk($ids, self::BATCH) as $batch) {
            foreach ($this->em->getRepository($class)->findBy(['id' => $batch]) as $entity) {
                $id = $metadata->getIdentifierValues($entity)['id'] ?? null;
                if (\is_string($id)) {
                    $entities[$id] = $entity;
                }
            }
        }

        return $entities;
    }

    private function write(string $kind, object $entity, PersonalDataExport $export): void
    {
        $values = $this->values->of($entity);
        if ($entity instanceof InvoiceSend) {
            // Read tracking is left out of the history, not out of what the person gets.
            $values['first_read_at'] = $entity->firstReadAt()?->format(self::DATE_TIME);
            $values['read_count'] = $entity->readCount();
        }
        $id = $values['id'] ?? null;
        if (!\is_string($id)) {
            return;
        }
        $export->record($kind, $id, $values);

        if ($entity instanceof InvoiceSend) {
            $this->file($export, $kind, $id, $entity->documentNumber(), $this->sentDocuments, $entity->pdfKey());
        }
        if ($entity instanceof Invoice) {
            $this->file($export, $kind, $id, $entity->number(), $this->originalDocuments, $entity->originalPdfKey());
        }
    }

    private function file(PersonalDataExport $export, string $kind, string $id, string $number, string $root, ?string $key): void
    {
        if (null === $key || 1 !== preg_match(self::FILE_KEY, $key) || !is_file($root.'/'.$key)) {
            return;
        }
        $name = NumberKey::of($number);
        $export->file($kind, $id, ('' === $name ? 'document' : $name).'.pdf', $root.'/'.$key);
    }

    /**
     * @return list<string>
     */
    private function invoices(DataSubject $subject, FoundBy $by): array
    {
        return match ($by) {
            FoundBy::Contact => $this->linked('invoice', ['customer_id'], $subject->partyIds),
            FoundBy::User => $this->linked('invoice', ['created_by', 'deleted_by'], $subject->userIds),
            FoundBy::EmailAddress => $this->holding('invoice', ['customer_email', 'issuer_email'], $subject->emailAddresses),
            FoundBy::Mention => $this->mentioning($subject, $by, 'invoice', ['description', 'text_before', 'text_after', 'deleted_reason', 'correction_reason']),
        };
    }

    /**
     * @return list<string>
     */
    private function recurringInvoices(DataSubject $subject, FoundBy $by): array
    {
        return match ($by) {
            FoundBy::Contact => $this->linked('recurring_invoice', ['customer_id'], $subject->partyIds),
            FoundBy::User => $this->linked('recurring_invoice', ['owner_id', 'deleted_by'], $subject->userIds),
            FoundBy::EmailAddress => [],
            FoundBy::Mention => $this->mentioning($subject, $by, 'recurring_invoice', ['name', 'description', 'text_before', 'text_after']),
        };
    }

    /**
     * The sends that name the subject themselves; those of their invoices
     * come as children.
     *
     * @return list<string>
     */
    private function sends(DataSubject $subject, FoundBy $by): array
    {
        return match ($by) {
            FoundBy::Contact => [],
            FoundBy::User => $this->linked('invoice_send', ['created_by'], $subject->userIds),
            FoundBy::EmailAddress => [...$this->holding('invoice_send', ['copy_to'], $subject->emailAddresses), ...$this->recipients($subject)],
            FoundBy::Mention => $this->mentioning($subject, $by, 'invoice_send', ['subject', 'body', 'last_error', 'copy_error', 'payment_codes']),
        };
    }

    /**
     * @return list<string>
     */
    private function payments(DataSubject $subject, FoundBy $by): array
    {
        return match ($by) {
            FoundBy::Contact, FoundBy::EmailAddress => [],
            FoundBy::User => $this->linked('payment', ['created_by', 'cancelled_by'], $subject->userIds),
            FoundBy::Mention => $this->mentioning($subject, $by, 'payment', ['note']),
        };
    }

    /**
     * @return list<string>
     */
    private function firmInvoicing(DataSubject $subject, FoundBy $by): array
    {
        return match ($by) {
            FoundBy::Contact, FoundBy::User => [],
            FoundBy::EmailAddress => $this->holding('firm_invoicing', ['contact_email'], $subject->emailAddresses),
            FoundBy::Mention => $this->mentioning($subject, $by, 'firm_invoicing', ['text_before', 'text_after']),
        };
    }

    /**
     * The sends with one of the subject's addresses among their recipients:
     * the JSON lists narrowed with LIKE, then compared address by address.
     *
     * @return list<string>
     */
    private function recipients(DataSubject $subject): array
    {
        $patterns = [];
        foreach ($subject->emailAddresses as $address) {
            // As written, and as JSON writes it, which escapes some characters.
            foreach ([$address, substr(json_encode($address, \JSON_THROW_ON_ERROR), 1, -1)] as $form) {
                $patterns[] = '%'.addcslashes($form, Mentions::ESCAPE.'%_').'%';
            }
        }
        $rows = $this->like('invoice_send', ['recipients_to', 'recipients_cc'], array_values(array_unique($patterns)), 'id, recipients_to, recipients_cc');

        $ids = [];
        foreach ($rows as $row) {
            foreach ([...$this->addresses($row['recipients_to']), ...$this->addresses($row['recipients_cc'])] as $address) {
                if ($subject->hasEmailAddress($address)) {
                    $ids[] = $row['id'];
                    break;
                }
            }
        }

        return $this->strings($ids);
    }

    /**
     * @return list<string>
     */
    private function addresses(mixed $json): array
    {
        $list = \is_string($json) ? json_decode($json, true) : null;

        return \is_array($list) ? array_values(array_filter($list, \is_string(...))) : [];
    }

    /**
     * The rows whose column links one of the ids.
     *
     * @param list<string> $columns
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private function linked(string $table, array $columns, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $conditions = array_map(static fn (string $column): string => $column.' IN (:ids)', $columns);

        return $this->column('SELECT id FROM '.$table.' WHERE '.implode(' OR ', $conditions), ['ids' => $ids], ['ids' => ArrayParameterType::STRING]);
    }

    /**
     * The rows whose column holds one of the lowercase e-mail addresses.
     *
     * @param list<string> $columns
     * @param list<string> $addresses
     *
     * @return list<string>
     */
    private function holding(string $table, array $columns, array $addresses): array
    {
        if ([] === $addresses) {
            return [];
        }
        $conditions = array_map(static fn (string $column): string => 'LOWER('.$column.') IN (:addresses)', $columns);

        return $this->column('SELECT id FROM '.$table.' WHERE '.implode(' OR ', $conditions), ['addresses' => $addresses], ['addresses' => ArrayParameterType::STRING]);
    }

    /**
     * The rows whose free text mentions the subject, searched only for the
     * reason Mention.
     *
     * @param list<string> $columns
     *
     * @return list<string>
     */
    private function mentioning(DataSubject $subject, FoundBy $by, string $table, array $columns): array
    {
        if (FoundBy::Mention !== $by) {
            return [];
        }

        return $this->strings(array_column($this->like($table, $columns, Mentions::patterns($subject), 'id'), 'id'));
    }

    /**
     * The rows where one of the columns, as lowercase text, is like one of
     * the patterns.
     *
     * @param list<string> $columns
     * @param list<string> $patterns
     *
     * @return list<array<string, mixed>>
     */
    private function like(string $table, array $columns, array $patterns, string $select): array
    {
        if ([] === $patterns) {
            return [];
        }
        $conditions = [];
        $parameters = [];
        foreach ($patterns as $i => $pattern) {
            $parameters['p'.$i] = $pattern;
            foreach ($columns as $column) {
                // A JSON column is text to LIKE once cast, in SQLite and PostgreSQL alike.
                $conditions[] = 'LOWER(CAST('.$column.' AS TEXT)) LIKE :p'.$i." ESCAPE '".Mentions::ESCAPE."'";
            }
        }

        return $this->connection()->fetchAllAssociative('SELECT '.$select.' FROM '.$table.' WHERE '.implode(' OR ', $conditions), $parameters);
    }

    /**
     * The children of the parents, in batches.
     *
     * @param list<string> $parents
     *
     * @return list<string>
     */
    private function children(string $table, string $parentColumn, array $parents, string $select = 'id'): array
    {
        $ids = [];
        foreach (array_chunk($parents, self::BATCH) as $batch) {
            $ids = [...$ids, ...$this->column('SELECT '.$select.' FROM '.$table.' WHERE '.$parentColumn.' IN (:parents)', ['parents' => $batch], ['parents' => ArrayParameterType::STRING])];
        }

        return $ids;
    }

    /**
     * @param array<string, mixed>                      $parameters
     * @param array<string, ArrayParameterType::STRING> $types
     *
     * @return list<string>
     */
    private function column(string $sql, array $parameters, array $types): array
    {
        return $this->strings($this->connection()->fetchFirstColumn($sql, $parameters, $types));
    }

    /**
     * The ids among the values a query gave, which are strings on every platform.
     *
     * @param array<mixed> $values
     *
     * @return list<string>
     */
    private function strings(array $values): array
    {
        return array_values(array_filter($values, \is_string(...)));
    }

    private function connection(): Connection
    {
        return $this->em->getConnection();
    }
}
