<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Integration\Privacy;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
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
use Foresi\Privacy\Contract\Mentions;
use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\PersonalDataExport;
use Foresi\Shared\Contract\Privacy\PersonalDataSource;
use Foresi\Shared\Contract\Privacy\RecordErasure;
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
 * they are accounting and tax records. The person's recurring invoices are
 * ended and their personal values erased, their invoicing defaults and a mail
 * server that sends as them are deleted, the firm's contact address is cleared
 * when it is theirs, and every other record only loses the mentions of them.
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

    /** What keeps an invoice and what belongs to it unchanged. */
    private const string LEGAL_BASIS = 'Accounting and tax records (VAT Act § 35(2), Accounting Act § 31(2))';

    /** The records erasure keeps unchanged. */
    private const array RETAINED = [self::INVOICE, self::INVOICE_LINE, self::INVOICE_SEND, self::PAYMENT];

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
        private PersonalValues $personal,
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
            if (!\in_array($kind, self::RETAINED, true)) {
                $entities[$kind] = $this->entities($class, array_map(static fn (FoundRecord $record): string => $record->id, $found->of($kind)));
            }
        }

        $erasures = [];
        foreach ($found->all() as $record) {
            if (\in_array($record->record, self::RETAINED, true)) {
                $erasures[] = RecordErasure::retained($record->record, $record->id, self::LEGAL_BASIS, null);
                continue;
            }
            $entity = $entities[$record->record][$record->id] ?? null;
            $erasures[] = null === $entity
                ? RecordErasure::deleted($record->record, $record->id)
                : $this->eraseOne($subject, $record, $entity, $context);
        }

        return new ErasureOutcome(...$erasures);
    }

    private function eraseOne(DataSubject $subject, FoundRecord $record, object $entity, ErasureContext $context): RecordErasure
    {
        $about = FoundBy::Contact === $record->by;
        switch (true) {
            case $entity instanceof FirmMailServer:
                if (!$context->deletes($record->record, $record->id)) {
                    return RecordErasure::kept($record->record, $record->id);
                }
                // A server that signs in or sends as the person goes with its sealed secret.
                $this->em->remove($entity);

                return RecordErasure::deleted($record->record, $record->id);
            case $entity instanceof PartyInvoicingDefault:
                // The terms of the person's contact.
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
