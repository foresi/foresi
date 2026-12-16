<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\DocumentTemplates\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Attachment\Application\AttachmentFiles;
use Foresi\Attachment\Application\AttachmentFileUnreadable;
use Foresi\Attachment\Application\Attachments;
use Foresi\DocumentTemplates\Domain\Document;
use Foresi\DocumentTemplates\Domain\DocumentLink;
use Foresi\DocumentTemplates\Domain\DocumentStatus;
use Foresi\DocumentTemplates\Domain\Signer;
use Foresi\DocumentTemplates\Domain\SignerStatus;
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

/**
 * The documents about a person: linked to their contact, signed by them,
 * created by their user, or whose title or filled-in values mention them,
 * with their files (the generated PDF, the signed copy and its certificate);
 * and the person's own signers.
 *
 * Erasure keeps a signed document unchanged, with its signers and files: a
 * contract the law requires to keep, to the end of its period counted from
 * the day it was signed. Of an unsigned document about the person, linked to
 * their contact or signed by them, it erases every filled-in value of a group
 * that names them, such as the client's, and their names elsewhere, removes
 * the generated PDF once the erasure is stored, and unlinks their contact;
 * their signers lose their name, address and contact. Of any other document,
 * only their names and addresses go.
 *
 * When the period of a signed document ends, it is erased as an unsigned one
 * is, its signed copy removed with the PDF. The person is known then only by
 * their contact and the records themselves: their names and addresses are
 * those their signers hold.
 */
final readonly class DocumentTemplatesPersonalData implements PersonalDataSource
{
    public const string DOCUMENT = 'document';
    public const string SIGNER = 'document_signer';

    /** The kind of a document's link to a contact, as Contacts names it. */
    private const string CONTACT = 'contact';
    private const int BATCH = 500;

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
        private Attachments $attachments,
        private AttachmentFiles $files,
        private PersonalValues $personalValues,
        private Retention $retention,
    ) {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        $signers = [];
        $documents = [];
        if ([] !== $subject->partyIds) {
            $signers[FoundBy::Contact->value] = ['s.partyPersonId IN (:parties)', ['parties' => $subject->partyIds]];
            $documents[FoundBy::Contact->value] = ['(d.id IN (SELECT IDENTITY(l.document) FROM '.DocumentLink::class." l WHERE l.kind = '".self::CONTACT."' AND l.targetId IN (:parties)) OR d.id IN (SELECT IDENTITY(s.document) FROM ".Signer::class.' s WHERE s.partyPersonId IN (:parties)))', ['parties' => $subject->partyIds]];
        }
        if ([] !== $subject->userIds) {
            $documents[FoundBy::User->value] = ['d.createdBy IN (:users)', ['users' => $subject->userIds]];
        }
        if ([] !== $subject->emailAddresses) {
            $signers[FoundBy::EmailAddress->value] = ['LOWER(s.email) IN (:emails)', ['emails' => $subject->emailAddresses]];
            $documents[FoundBy::EmailAddress->value] = ['d.id IN (SELECT IDENTITY(s.document) FROM '.Signer::class.' s WHERE LOWER(s.email) IN (:emails))', ['emails' => $subject->emailAddresses]];
        }

        $found = [];
        foreach ($documents as $by => [$condition, $parameters]) {
            foreach ($this->ids('SELECT d.id FROM '.Document::class.' d WHERE '.$condition, $parameters) as $id) {
                $found[] = new FoundRecord(self::DOCUMENT, $id, FoundBy::from($by));
            }
        }
        foreach ($this->mentioning(Mentions::patterns($subject), $this->jsonPatterns($subject)) as $id) {
            $found[] = new FoundRecord(self::DOCUMENT, $id, FoundBy::Mention);
        }
        foreach ($signers as $by => [$condition, $parameters]) {
            foreach ($this->ids('SELECT s.id FROM '.Signer::class.' s WHERE '.$condition, $parameters) as $id) {
                $found[] = new FoundRecord(self::SIGNER, $id, FoundBy::from($by));
            }
        }

        return new FoundRecords(...$found);
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        foreach (array_chunk($this->idsOf($found, self::DOCUMENT), self::BATCH) as $batch) {
            /** @var list<Document> $documents */
            $documents = $this->em->getRepository(Document::class)->findBy(['id' => $batch]);
            foreach ($documents as $document) {
                $export->record(self::DOCUMENT, $document->id(), $this->values->of($document));
            }
            foreach ($this->attachments->allOf(Document::ATTACHMENT_KIND, $batch) as $attachment) {
                try {
                    $path = $this->files->read($attachment->id(), $attachment->storageKey(), $attachment->sha256());
                } catch (AttachmentFileUnreadable) {
                    continue;
                }
                $export->file(self::DOCUMENT, $attachment->id(), $attachment->fileName(), $path);
            }
        }
        foreach (array_chunk($this->idsOf($found, self::SIGNER), self::BATCH) as $batch) {
            /** @var list<Signer> $signers */
            $signers = $this->em->getRepository(Signer::class)->findBy(['id' => $batch]);
            foreach ($signers as $signer) {
                $export->record(self::SIGNER, $signer->id(), $this->values->of($signer));
            }
        }
    }

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        $signers = $this->byId($this->loaded(Signer::class, $this->idsOf($found, self::SIGNER)));
        $documentIds = array_values(array_unique([...$this->idsOf($found, self::DOCUMENT), ...array_map(static fn (Signer $signer): string => $signer->documentId(), $signers)]));
        $documents = $this->byId($this->loaded(Document::class, $documentIds));
        if ($context->retentionEnded) {
            return $this->eraseEnded($subject, $found, $signers, $documents, $context);
        }
        $signed = $this->signed($documents);

        $erased = [];
        foreach ($found->of(self::DOCUMENT) as $record) {
            $document = $documents[$record->id] ?? null;
            if (!$document instanceof Document) {
                $erased[] = RecordErasure::deleted(self::DOCUMENT, $record->id);
            } elseif (isset($signed[$document->id()])) {
                $erased[] = $this->retention->retained(self::DOCUMENT, $document->id(), RetainedDocument::SignedDocument, $signed[$document->id()]);
            } elseif (FoundBy::Contact === $record->by || FoundBy::EmailAddress === $record->by) {
                $this->eraseDocument($document, $subject, $context);
                $erased[] = RecordErasure::erased(self::DOCUMENT, $document->id());
            } else {
                // Created by the person as staff, or naming them: the document stays the firm's.
                $this->personalValues->eraseMentions($document, $subject);
                $erased[] = RecordErasure::erased(self::DOCUMENT, $document->id());
            }
        }
        foreach ($found->of(self::SIGNER) as $record) {
            $signer = $signers[$record->id] ?? null;
            if (!$signer instanceof Signer) {
                $erased[] = RecordErasure::deleted(self::SIGNER, $record->id);
            } elseif (isset($signed[$signer->documentId()])) {
                // A signer is part of the document it signed, kept as long.
                $erased[] = $this->retention->retained(self::SIGNER, $signer->id(), RetainedDocument::SignedDocument, $signed[$signer->documentId()]);
            } else {
                $this->eraseSigner($signer, $subject);
                $erased[] = RecordErasure::erased(self::SIGNER, $signer->id());
            }
        }

        return new ErasureOutcome(...$erased);
    }

    /**
     * The signed documents and signers retained until now, erased as the
     * unsigned ones are: a document about the person, linked to their contact
     * or signed by them, whole; any other, such as one they created as staff,
     * only of their names. Their names and addresses are taken from their
     * signers before those are erased.
     *
     * @param array<string, Signer>   $signers
     * @param array<string, Document> $documents
     */
    private function eraseEnded(DataSubject $subject, FoundRecords $found, array $signers, array $documents, ErasureContext $context): ErasureOutcome
    {
        $names = $subject->names;
        $addresses = $subject->emailAddresses;
        $about = [];
        foreach ($signers as $signer) {
            $names[] = $signer->name();
            $addresses[] = (string) $signer->email();
            $about[$signer->documentId()] = true;
        }
        foreach ($this->linkedToContact($subject, array_keys($documents)) as $id) {
            $about[$id] = true;
        }
        $named = new DataSubject($subject->partyIds, $subject->userIds, $addresses, array_values(array_diff($names, [PersonalData::ERASED])));

        $erased = [];
        foreach ($found->of(self::DOCUMENT) as $record) {
            $document = $documents[$record->id] ?? null;
            if (!$document instanceof Document) {
                $erased[] = RecordErasure::deleted(self::DOCUMENT, $record->id);

                continue;
            }
            if (isset($about[$document->id()])) {
                $this->eraseDocument($document, $named, $context);
            } else {
                $this->personalValues->eraseMentions($document, $named);
            }
            $erased[] = RecordErasure::erased(self::DOCUMENT, $document->id());
        }
        foreach ($found->of(self::SIGNER) as $record) {
            $signer = $signers[$record->id] ?? null;
            if (!$signer instanceof Signer) {
                $erased[] = RecordErasure::deleted(self::SIGNER, $record->id);

                continue;
            }
            $this->eraseSigner($signer, $named);
            $erased[] = RecordErasure::erased(self::SIGNER, $signer->id());
        }

        return new ErasureOutcome(...$erased);
    }

    /**
     * Of these documents, those linked to the subject's contact.
     *
     * @param list<string> $documentIds
     *
     * @return list<string>
     */
    private function linkedToContact(DataSubject $subject, array $documentIds): array
    {
        if ([] === $subject->partyIds) {
            return [];
        }
        $linked = [];
        foreach (array_chunk($documentIds, self::BATCH) as $batch) {
            array_push($linked, ...$this->ids('SELECT IDENTITY(l.document) FROM '.DocumentLink::class." l WHERE l.kind = '".self::CONTACT."' AND l.targetId IN (:parties) AND IDENTITY(l.document) IN (:documents)", ['parties' => $subject->partyIds, 'documents' => $batch]));
        }

        return $linked;
    }

    /**
     * A signer of the person: their name and address erased, their contact unlinked.
     */
    private function eraseSigner(Signer $signer, DataSubject $subject): void
    {
        $this->personalValues->erase($signer, $subject);
        $metadata = $this->em->getClassMetadata(Signer::class);
        $metadata->setFieldValue($signer, 'email', null);
        $metadata->setFieldValue($signer, 'partyPersonId', null);
    }

    /**
     * An unsigned document about the person: the groups of filled-in values
     * that name them, such as the client's, erased whole, their names taken
     * out of the rest and of the title, its files, a signed copy and its
     * certificate included, removed and their contact unlinked.
     */
    private function eraseDocument(Document $document, DataSubject $subject, ErasureContext $context): void
    {
        $metadata = $this->em->getClassMetadata(Document::class);
        $values = $document->resolvedValues();
        if (null !== $values) {
            foreach ($values as $group => $value) {
                if (\is_array($value) && Mentions::matches($subject, json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR))) {
                    $values[$group] = self::erasedStrings($value);
                }
            }
            $metadata->setFieldValue($document, 'resolvedValues', $values);
        }
        $this->personalValues->erase($document, $subject);

        foreach ($this->attachments->allOf(Document::ATTACHMENT_KIND, [$document->id()]) as $attachment) {
            $key = $attachment->storageKey();
            $this->attachments->remove($attachment);
            $context->afterwards(fn () => $this->files->remove($key));
        }
        foreach (['pdfAttachmentId', 'pdfSha256', 'signedAttachmentId', 'signedSha256', 'certificateAttachmentId', 'certificateSha256'] as $file) {
            $metadata->setFieldValue($document, $file, null);
        }

        if ([] !== $subject->partyIds) {
            $this->em->createQuery('DELETE FROM '.DocumentLink::class." l WHERE IDENTITY(l.document) = :document AND l.kind = '".self::CONTACT."' AND l.targetId IN (:parties)")
                ->setParameter('document', $document->id())
                ->setParameter('parties', $subject->partyIds)
                ->execute();
        }
    }

    /**
     * The values with every text in them, at any depth, erased.
     *
     * @param array<mixed> $values
     *
     * @return array<mixed>
     */
    private static function erasedStrings(array $values): array
    {
        return array_map(static fn (mixed $value): mixed => match (true) {
            \is_array($value) => self::erasedStrings($value),
            \is_string($value) && '' !== $value => PersonalData::ERASED,
            default => $value,
        }, $values);
    }

    /**
     * The documents that are signed, completed, with a signed copy, or signed
     * by one of their signers, and the day each was signed: its latest
     * signature or its completion, the later. A signed copy stored before any
     * signer is marked signed tells no day: the document's creation, the
     * nearest day known, stands for it.
     *
     * @param array<string, Document> $documents
     *
     * @return array<string, \DateTimeImmutable>
     */
    private function signed(array $documents): array
    {
        $signatures = [];
        foreach (array_chunk(array_keys($documents), self::BATCH) as $batch) {
            /** @var list<Signer> $signers */
            $signers = $this->em->createQuery('SELECT s FROM '.Signer::class.' s WHERE IDENTITY(s.document) IN (:documents) AND s.status = :signed')
                ->setParameter('documents', $batch)
                ->setParameter('signed', SignerStatus::Signed)
                ->getResult();
            foreach ($signers as $signer) {
                $signatures[$signer->documentId()][] = $signer->signedAt();
            }
        }
        $signed = [];
        foreach ($documents as $id => $document) {
            if (DocumentStatus::Completed !== $document->status() && null === $document->signedAttachmentId() && !isset($signatures[$id])) {
                continue;
            }
            $days = array_filter([...$signatures[$id] ?? [], $document->completedAt()]);
            $signed[$id] = [] === $days ? $document->createdAt() : max($days);
        }

        return $signed;
    }

    /**
     * @template T of Document|Signer
     *
     * @param class-string<T> $class
     * @param list<string>    $ids
     *
     * @return list<T>
     */
    private function loaded(string $class, array $ids): array
    {
        $entities = [];
        foreach (array_chunk($ids, self::BATCH) as $batch) {
            $entities = [...$entities, ...$this->em->getRepository($class)->findBy(['id' => $batch])];
        }

        return $entities;
    }

    /**
     * @template T of Document|Signer
     *
     * @param list<T> $entities
     *
     * @return array<string, T>
     */
    private function byId(array $entities): array
    {
        $byId = [];
        foreach ($entities as $entity) {
            $byId[$entity->id()] = $entity;
        }

        return $byId;
    }

    /**
     * @return list<string>
     */
    private function idsOf(FoundRecords $found, string $record): array
    {
        return array_map(static fn (FoundRecord $one): string => $one->id, $found->of($record));
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return list<string>
     */
    private function ids(string $dql, array $parameters): array
    {
        $query = $this->em->createQuery($dql);
        foreach ($parameters as $name => $value) {
            $query->setParameter($name, $value);
        }

        $ids = [];
        foreach ($query->getSingleColumnResult() as $id) {
            $ids[] = $this->id($id);
        }

        return $ids;
    }

    private function id(mixed $id): string
    {
        return \is_string($id) ? $id : throw new \UnexpectedValueException('An id is a string.');
    }

    /**
     * The documents whose title, or whose filled-in values, a JSON column read
     * as text, mention the person.
     *
     * @param list<string> $patterns the patterns of the plain text
     * @param list<string> $escaped  the patterns of the JSON
     *
     * @return list<string>
     */
    private function mentioning(array $patterns, array $escaped): array
    {
        $metadata = $this->em->getClassMetadata(Document::class);
        $conditions = [];
        $parameters = [];
        foreach ($patterns as $pattern) {
            $conditions[] = 'LOWER('.$metadata->getColumnName('title').') LIKE ? ESCAPE \''.Mentions::ESCAPE."'";
            $parameters[] = $pattern;
        }
        foreach ($escaped as $pattern) {
            $conditions[] = 'LOWER(CAST('.$metadata->getColumnName('resolvedValues').' AS TEXT)) LIKE ? ESCAPE \''.Mentions::ESCAPE."'";
            $parameters[] = $pattern;
        }
        if ([] === $conditions) {
            return [];
        }

        return array_map($this->id(...), $this->em->getConnection()->fetchFirstColumn('SELECT id FROM '.$metadata->getTableName().' WHERE '.implode(' OR ', $conditions), $parameters));
    }

    /**
     * The patterns of the subject's names and e-mail addresses as a JSON
     * column holds them, as written and in lowercase, each letter beyond
     * ASCII escaped, such as "%nov\u00e1kov\u00e1%".
     *
     * @return list<string>
     */
    private function jsonPatterns(DataSubject $subject): array
    {
        $patterns = [];
        foreach ([...$subject->names, ...$subject->emailAddresses] as $term) {
            foreach ([$term, mb_strtolower($term)] as $variant) {
                $escaped = str_replace([Mentions::ESCAPE, '%', '_'], [Mentions::ESCAPE.Mentions::ESCAPE, Mentions::ESCAPE.'%', Mentions::ESCAPE.'_'], strtolower(substr(json_encode($variant, \JSON_THROW_ON_ERROR), 1, -1)));
                $patterns['%'.$escaped.'%'] = true;
            }
        }

        return array_keys($patterns);
    }
}
