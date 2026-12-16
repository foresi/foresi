<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\ReceivedDocuments\Integration\Privacy;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Foresi\Attachment\Application\AttachmentFiles;
use Foresi\Attachment\Application\AttachmentFileUnreadable;
use Foresi\Attachment\Application\Attachments;
use Foresi\Party\Domain\Address;
use Foresi\Privacy\Contract\Mentions;
use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\ReceivedDocuments\Domain\DocumentReading;
use Foresi\ReceivedDocuments\Domain\MailIntake;
use Foresi\ReceivedDocuments\Domain\ReceivedDocument;
use Foresi\ReceivedDocuments\Domain\ReceivedDocumentLine;
use Foresi\ReceivedDocuments\Domain\ReceivedDocumentPayment;
use Foresi\ReceivedDocuments\Domain\SupplierSnapshot;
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
use Foresi\Shared\Domain\Id;

/**
 * The received documents about a person: those the person supplied, as the
 * contact or by name, those they created, recorded or trashed, and those
 * whose reason, lines or reading mention them. Each comes with its lines, its
 * reading and its files. Also the payments a person recorded and the mails a
 * person sent or owned the capture address of.
 *
 * Erasure keeps a recorded document, with its lines, reading and files, and
 * every payment unchanged: they are accounting and tax records, kept for the
 * period of the firm's country. A draft the person supplied, as the contact
 * or by their very name, is deleted with its files; another draft only loses
 * the mentions of them. A mail they sent has its personal values erased, and
 * another one only the mentions.
 *
 * When that period ends, a recorded document the person supplied as the
 * contact loses its personal values, its lines and reading the mentions of
 * them, and its files; another one only the mentions. It is not deleted as
 * such a draft is: its payments, its pairings in the cash flow and its
 * allocations still count its amounts. The person is known then only by
 * their contact and the documents: their names are those the documents they
 * supplied hold.
 */
final readonly class ReceivedDocumentsPersonalData implements PersonalDataSource
{
    public const string DOCUMENT = 'received_document';
    public const string LINE = 'received_document_line';
    public const string READING = 'received_document_reading';
    public const string PAYMENT = 'received_document_payment';
    public const string MAIL_INTAKE = 'received_document_mail_intake';

    /** Ids per query at most, well below the parameter limits of the databases. */
    private const int CHUNK = 500;

    /** The JSON columns of a reading, read as their text the same in SQLite and PostgreSQL. */
    private const array READING_TEXT = ['CAST(read_values AS TEXT)', 'CAST(applied AS TEXT)', 'CAST(suggested AS TEXT)', 'CAST(warnings AS TEXT)'];

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
        private Attachments $attachments,
        private AttachmentFiles $files,
        private PersonalValues $personal,
        private Retention $retention,
    ) {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        $parties = Id::onlyUuids($subject->partyIds);
        $users = Id::onlyUuids($subject->userIds);
        $patterns = Mentions::patterns($subject);

        /** @var array<string, FoundBy> $documents */
        $documents = [];
        $this->add($documents, FoundBy::Contact, $this->ids('SELECT id FROM received_document WHERE supplier_id IN (?)', $parties));
        foreach (['created_by', 'recorded_by', 'deleted_by'] as $column) {
            $this->add($documents, FoundBy::User, $this->ids('SELECT id FROM received_document WHERE '.$column.' IN (?)', $users));
        }
        $this->add($documents, FoundBy::Mention, $this->mentioning('SELECT id FROM received_document WHERE %s', ['supplier_name', 'deleted_reason'], $patterns));
        $this->add($documents, FoundBy::Mention, $this->mentioning('SELECT document_id FROM received_document_line WHERE %s', ['text'], $patterns));
        $this->add($documents, FoundBy::Mention, $this->mentioning('SELECT document_id FROM received_document_reading WHERE %s', self::READING_TEXT, $this->inJson($patterns)));

        $found = [];
        foreach ($documents as $id => $by) {
            $found[] = new FoundRecord(self::DOCUMENT, $id, $by);
        }
        foreach ($this->rows('SELECT id, document_id FROM received_document_line WHERE document_id IN (?) ORDER BY position', array_keys($documents)) as $row) {
            $found[] = new FoundRecord(self::LINE, $row['id'], $documents[$row['document_id']]);
        }
        foreach ($this->ids('SELECT document_id FROM received_document_reading WHERE document_id IN (?)', array_keys($documents)) as $id) {
            $found[] = new FoundRecord(self::READING, $id, $documents[$id]);
        }
        foreach ($this->ids('SELECT id FROM received_document_payment WHERE created_by IN (?)', $users) as $id) {
            $found[] = new FoundRecord(self::PAYMENT, $id, FoundBy::User);
        }
        foreach ($this->ids('SELECT id FROM received_document_mail_intake WHERE owner_user_id IN (?)', $users) as $id) {
            $found[] = new FoundRecord(self::MAIL_INTAKE, $id, FoundBy::User);
        }
        foreach ($this->ids('SELECT i.id FROM received_document_mail_intake i JOIN mail_message m ON m.id = i.id WHERE LOWER(m.from_address) IN (?)', $subject->emailAddresses) as $id) {
            $found[] = new FoundRecord(self::MAIL_INTAKE, $id, FoundBy::EmailAddress);
        }
        foreach ($this->mentioning('SELECT id FROM received_document_mail_intake WHERE %s', ['CAST(skipped AS TEXT)'], $this->inJson($patterns)) as $id) {
            $found[] = new FoundRecord(self::MAIL_INTAKE, $id, FoundBy::Mention);
        }

        return new FoundRecords(...$found);
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        $documents = $this->idsOf($found, self::DOCUMENT);
        foreach ($this->load(ReceivedDocument::class, 'id', $documents) as $document) {
            $export->record(self::DOCUMENT, $document->id(), $this->values->of($document));
        }
        foreach ($this->load(ReceivedDocumentLine::class, 'id', $this->idsOf($found, self::LINE)) as $line) {
            $export->record(self::LINE, $line->id(), $this->values->of($line));
        }
        foreach ($this->load(DocumentReading::class, 'document', $this->idsOf($found, self::READING)) as $reading) {
            $export->record(self::READING, $reading->documentId(), $this->values->of($reading));
        }
        foreach ($this->load(ReceivedDocumentPayment::class, 'id', $this->idsOf($found, self::PAYMENT)) as $payment) {
            $export->record(self::PAYMENT, $payment->id(), $this->values->of($payment));
        }
        foreach ($this->load(MailIntake::class, 'id', $this->idsOf($found, self::MAIL_INTAKE)) as $intake) {
            $export->record(self::MAIL_INTAKE, $intake->id(), $this->values->of($intake));
        }
        foreach (array_chunk($documents, self::CHUNK) as $chunk) {
            foreach ($this->attachments->allOf(ReceivedDocument::ATTACHMENT_KIND, $chunk) as $attachment) {
                try {
                    $path = $this->files->read($attachment->id(), $attachment->storageKey(), $attachment->sha256());
                } catch (AttachmentFileUnreadable) {
                    continue;
                }
                $export->file(self::DOCUMENT, $attachment->id(), $attachment->fileName(), $path);
            }
        }
    }

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        $documents = [];
        foreach ($this->load(ReceivedDocument::class, 'id', $this->idsOf($found, self::DOCUMENT)) as $document) {
            $documents[$document->id()] = $document;
        }
        $lines = [];
        foreach ($this->load(ReceivedDocumentLine::class, 'id', $this->idsOf($found, self::LINE)) as $line) {
            $lines[$line->id()] = $line;
            $documents[$line->document()->id()] ??= $line->document();
        }
        $readings = [];
        foreach ($this->load(DocumentReading::class, 'document', [...$this->idsOf($found, self::READING), ...array_keys($documents)]) as $reading) {
            $readings[$reading->documentId()] = $reading;
            $documents[$reading->documentId()] ??= $this->em->find(ReceivedDocument::class, $reading->documentId());
        }
        $payments = [];
        foreach ($this->load(ReceivedDocumentPayment::class, 'id', $this->idsOf($found, self::PAYMENT)) as $payment) {
            $payments[$payment->id()] = $payment;
        }
        if ($context->retentionEnded) {
            return $this->eraseEnded($subject, $found, $documents, $lines, $readings, $payments, $context);
        }
        $intakes = [];
        foreach ($this->load(MailIntake::class, 'id', $this->idsOf($found, self::MAIL_INTAKE)) as $intake) {
            $intakes[$intake->id()] = $intake;
        }

        // What becomes of each document: kept, deleted as the person's own draft, or rid of the mentions.
        $fates = [];
        $deleted = [];
        foreach ($documents as $id => $document) {
            if (!$document instanceof ReceivedDocument) {
                continue;
            }
            if ($document->isRecorded()) {
                $fates[$id] = 'retained';
            } elseif ($this->supplied($subject, $document)) {
                $fates[$id] = 'deleted';
                $deleted[] = $id;
            } else {
                $fates[$id] = 'erased';
            }
        }

        $erasures = [];
        foreach ($found->all() as $record) {
            $erasures[] = match ($record->record) {
                self::DOCUMENT, self::READING, self::LINE => $this->document($subject, $record, $this->documentId($record, $lines), $fates, $documents, $lines, $readings),
                self::PAYMENT => isset($payments[$record->id])
                    ? $this->retention->retained($record->record, $record->id, RetainedDocument::Payment, $payments[$record->id]->paidOn())
                    : RecordErasure::deleted($record->record, $record->id),
                self::MAIL_INTAKE => $this->intake($subject, $record, $intakes[$record->id] ?? null),
                default => throw new \LogicException(\sprintf('Received documents keep no record "%s".', $record->record)),
            };
        }

        $this->deleteDrafts($deleted, $documents, $readings, $context);

        return new ErasureOutcome(...$erasures);
    }

    /**
     * Whether the draft is the person's own: they are its contact, or its
     * supplier is named exactly as they are, as a document read from a file
     * names them before it has a contact.
     */
    private function supplied(DataSubject $subject, ReceivedDocument $document): bool
    {
        $supplier = $document->supplierParty()?->id();
        if (null !== $supplier && \in_array($supplier, $subject->partyIds, true)) {
            return true;
        }
        $name = mb_strtolower(trim($document->supplier()->name));

        return '' !== $name && \in_array($name, array_map(mb_strtolower(...), $subject->names), true);
    }

    /**
     * The document a found document, line or reading belongs to; "" for a line that is gone.
     *
     * @param array<string, ReceivedDocumentLine> $lines
     */
    private function documentId(FoundRecord $record, array $lines): string
    {
        return self::LINE === $record->record ? ($lines[$record->id] ?? null)?->document()->id() ?? '' : $record->id;
    }

    /**
     * @param array<string, string>                $fates
     * @param array<string, ReceivedDocument|null> $documents
     * @param array<string, ReceivedDocumentLine>  $lines
     * @param array<string, DocumentReading>       $readings
     */
    private function document(DataSubject $subject, FoundRecord $record, string $documentId, array $fates, array $documents, array $lines, array $readings): RecordErasure
    {
        $fate = $fates[$documentId] ?? null;
        $document = $documents[$documentId] ?? null;
        if ('retained' === $fate && $document instanceof ReceivedDocument) {
            // Its lines and reading are part of it, kept as long.
            return $this->retention->retained($record->record, $record->id, RetainedDocument::ReceivedDocument, $this->dated($document));
        }
        if ('erased' === $fate) {
            $entity = $this->entity($record, $documents, $lines, $readings);
            if (null !== $entity) {
                $this->personal->eraseMentions($entity, $subject);

                return RecordErasure::erased($record->record, $record->id);
            }
        }

        // Deleted with the person's draft, or gone already.
        return RecordErasure::deleted($record->record, $record->id);
    }

    /**
     * The day a received document is kept from: the later of its issue date
     * and its taxable supply date. It is a tax document of the period of its
     * taxable supply and an accounting record of the period it was issued in;
     * the later day ends the longer of the two, so it is kept as long as both
     * require. Without either, it is kept with no end.
     */
    private function dated(ReceivedDocument $document): ?\DateTimeImmutable
    {
        // Null orders before any day, so it is the later day, or null without either.
        return max($document->issueDate(), $document->taxPointDate());
    }

    /**
     * @param array<string, ReceivedDocument|null> $documents
     * @param array<string, ReceivedDocumentLine>  $lines
     * @param array<string, DocumentReading>       $readings
     */
    private function entity(FoundRecord $record, array $documents, array $lines, array $readings): ReceivedDocument|ReceivedDocumentLine|DocumentReading|null
    {
        return match ($record->record) {
            self::DOCUMENT => $documents[$record->id] ?? null,
            self::LINE => $lines[$record->id] ?? null,
            default => $readings[$record->id] ?? null,
        };
    }

    /**
     * The documents, lines, readings and payments retained until now, erased
     * as records the firm need not keep: a document the person supplied as
     * the contact loses its personal values, the mentions of them in its
     * lines and reading, and its files; another document, line or reading
     * only the mentions of them; a payment holds nothing of theirs but the
     * user who recorded it, whom Identity keeps as a former user.
     *
     * @param array<string, ReceivedDocument|null>   $documents
     * @param array<string, ReceivedDocumentLine>    $lines
     * @param array<string, DocumentReading>         $readings
     * @param array<string, ReceivedDocumentPayment> $payments
     */
    private function eraseEnded(DataSubject $subject, FoundRecords $found, array $documents, array $lines, array $readings, array $payments, ErasureContext $context): ErasureOutcome
    {
        // Retained documents were never erased, so each still names its supplier as written.
        $theirs = [];
        $names = $subject->names;
        foreach ($documents as $id => $document) {
            if ($document instanceof ReceivedDocument && \in_array($document->supplierParty()?->id(), $subject->partyIds, true)) {
                $theirs[$id] = $document;
                $names[] = $document->supplier()->name;
            }
        }
        $named = new DataSubject($subject->partyIds, $subject->userIds, $subject->emailAddresses, $names);

        $erasures = [];
        foreach ($found->all() as $record) {
            if (self::PAYMENT === $record->record) {
                $erasures[] = isset($payments[$record->id]) ? RecordErasure::erased($record->record, $record->id) : RecordErasure::deleted($record->record, $record->id);

                continue;
            }
            $entity = match ($record->record) {
                self::DOCUMENT, self::LINE, self::READING => $this->entity($record, $documents, $lines, $readings),
                default => throw new \LogicException(\sprintf('Received documents retain no record "%s".', $record->record)),
            };
            if (null === $entity) {
                $erasures[] = RecordErasure::deleted($record->record, $record->id);

                continue;
            }
            if ($entity instanceof ReceivedDocument && isset($theirs[$record->id])) {
                // The supplier first: what PersonalValues erases next finds it erased already.
                $this->eraseSupplier($entity);
                $this->personal->erase($entity, $named);
            } elseif (isset($theirs[$this->documentId($record, $lines)])) {
                $this->personal->erase($entity, $named);
            } else {
                $this->personal->eraseMentions($entity, $named);
            }
            $erasures[] = RecordErasure::erased($record->record, $record->id);
        }
        $this->removeOriginals(array_keys($theirs), $theirs, $context);

        return new ErasureOutcome(...$erasures);
    }

    /**
     * The supplier the document names, erased but for its country: an
     * address nested in the snapshot, both immutable, is built here, as
     * PersonalValues builds only one level again.
     */
    private function eraseSupplier(ReceivedDocument $document): void
    {
        $country = $document->supplier()->address->countryCode;
        $erased = new SupplierSnapshot(PersonalData::ERASED, null, null, new Address(PersonalData::ERASED, PersonalData::ERASED, PersonalData::ERASED, $country));
        new \ReflectionProperty(ReceivedDocument::class, 'supplier')->setValue($document, $erased);
    }

    /**
     * Removes the files of the documents, once the erasure is stored, and
     * forgets their original.
     *
     * @param list<string>                    $ids
     * @param array<string, ReceivedDocument> $documents
     */
    private function removeOriginals(array $ids, array $documents, ErasureContext $context): void
    {
        $keys = $this->removeAttachments($ids);
        $metadata = $this->em->getClassMetadata(ReceivedDocument::class);
        foreach ($ids as $id) {
            $metadata->setFieldValue($documents[$id], 'originalAttachmentId', null);
        }
        $this->removeFiles($keys, $context);
    }

    private function intake(DataSubject $subject, FoundRecord $record, ?MailIntake $intake): RecordErasure
    {
        if (!$intake instanceof MailIntake) {
            return RecordErasure::deleted($record->record, $record->id);
        }
        if (FoundBy::EmailAddress === $record->by) {
            $this->personal->erase($intake, $subject);
        } else {
            $this->personal->eraseMentions($intake, $subject);
        }

        return RecordErasure::erased($record->record, $record->id);
    }

    /**
     * Deletes the drafts with their lines, readings and original files; the
     * files once the erasure is stored.
     *
     * @param list<string>                         $ids
     * @param array<string, ReceivedDocument|null> $documents
     * @param array<string, DocumentReading>       $readings
     */
    private function deleteDrafts(array $ids, array $documents, array $readings, ErasureContext $context): void
    {
        $keys = $this->removeAttachments($ids);
        foreach ($ids as $id) {
            if (isset($readings[$id])) {
                $this->em->remove($readings[$id]);
            }
            if (($documents[$id] ?? null) instanceof ReceivedDocument) {
                $this->em->remove($documents[$id]);
            }
        }
        $this->removeFiles($keys, $context);
    }

    /**
     * Removes the attachments of the documents.
     *
     * @param list<string> $ids
     *
     * @return list<string> the keys of their files
     */
    private function removeAttachments(array $ids): array
    {
        $keys = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            foreach ($this->attachments->allOf(ReceivedDocument::ATTACHMENT_KIND, $chunk) as $attachment) {
                $this->attachments->remove($attachment);
                $keys[] = $attachment->storageKey();
            }
        }

        return $keys;
    }

    /**
     * Removes the files once the erasure is stored.
     *
     * @param list<string> $keys
     */
    private function removeFiles(array $keys, ErasureContext $context): void
    {
        if ([] !== $keys) {
            $files = $this->files;
            $context->afterwards(static function () use ($files, $keys): void {
                foreach ($keys as $key) {
                    $files->remove($key);
                }
            });
        }
    }

    /**
     * @param array<string, FoundBy> $found
     * @param list<string>           $ids
     */
    private function add(array &$found, FoundBy $by, array $ids): void
    {
        foreach ($ids as $id) {
            $found[$id] ??= $by;
        }
    }

    /**
     * The first column of a query whose one parameter is a list of values, asked in chunks.
     *
     * @param list<string> $values
     *
     * @return list<string>
     */
    private function ids(string $sql, array $values): array
    {
        $ids = [];
        foreach (array_chunk($values, self::CHUNK) as $chunk) {
            array_push($ids, ...$this->column($sql, [$chunk], [ArrayParameterType::STRING]));
        }

        return $ids;
    }

    /**
     * @param list<string> $ids
     *
     * @return list<array<string, string>>
     */
    private function rows(string $sql, array $ids): array
    {
        $rows = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            foreach ($this->em->getConnection()->fetchAllAssociative($sql, [$chunk], [ArrayParameterType::STRING]) as $row) {
                $rows[] = array_map($this->text(...), $row);
            }
        }

        return $rows;
    }

    /**
     * The first column of a query whose condition, put in for %s, is that one
     * of the expressions mentions the subject.
     *
     * @param list<string> $expressions
     * @param list<string> $patterns
     *
     * @return list<string>
     */
    private function mentioning(string $sql, array $expressions, array $patterns): array
    {
        if ([] === $patterns) {
            return [];
        }
        $conditions = [];
        $parameters = [];
        foreach ($patterns as $pattern) {
            foreach ($expressions as $expression) {
                $conditions[] = 'LOWER('.$expression.") LIKE ? ESCAPE '".Mentions::ESCAPE."'";
                $parameters[] = $pattern;
            }
        }

        return $this->column(\sprintf($sql, '('.implode(' OR ', $conditions).')'), $parameters);
    }

    /**
     * The patterns, and those with non-ASCII letters also as JSON writes them, escaped.
     *
     * @param list<string> $patterns
     *
     * @return list<string>
     */
    private function inJson(array $patterns): array
    {
        $all = [];
        foreach ($patterns as $pattern) {
            $all[] = $pattern;
            $escaped = substr(json_encode($pattern, \JSON_THROW_ON_ERROR), 1, -1);
            if ($escaped !== $pattern) {
                $all[] = $escaped;
            }
        }

        return $all;
    }

    /**
     * @return list<string>
     */
    private function idsOf(FoundRecords $found, string $record): array
    {
        return array_map(static fn (FoundRecord $record): string => $record->id, $found->of($record));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     * @param list<string>    $ids
     *
     * @return list<T>
     */
    private function load(string $class, string $field, array $ids): array
    {
        $entities = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            array_push($entities, ...$this->em->getRepository($class)->findBy([$field => $chunk]));
        }

        return $entities;
    }

    /**
     * The first column of a query as text, an id or a missing value as "".
     *
     * @param list<mixed>              $parameters
     * @param list<ArrayParameterType> $types
     *
     * @return list<string>
     */
    private function column(string $sql, array $parameters, array $types = []): array
    {
        return array_map($this->text(...), $this->em->getConnection()->fetchFirstColumn($sql, $parameters, $types));
    }

    /**
     * A value the database returned, as text.
     */
    private function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
