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
use Foresi\Privacy\Contract\Mentions;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\ReceivedDocuments\Domain\DocumentReading;
use Foresi\ReceivedDocuments\Domain\MailIntake;
use Foresi\ReceivedDocuments\Domain\ReceivedDocument;
use Foresi\ReceivedDocuments\Domain\ReceivedDocumentLine;
use Foresi\ReceivedDocuments\Domain\ReceivedDocumentPayment;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\PersonalDataExport;
use Foresi\Shared\Contract\Privacy\PersonalDataSource;
use Foresi\Shared\Domain\Id;

/**
 * The received documents about a person: those the person supplied, as the
 * contact or by name, those they created, recorded or trashed, and those
 * whose reason, lines or reading mention them. Each comes with its lines, its
 * reading and its files. Also the payments a person recorded and the mails a
 * person sent or owned the capture address of.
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
        throw new \LogicException('Erasure of personal data comes in a later release.');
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
