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
use Foresi\DocumentTemplates\Domain\Signer;
use Foresi\Privacy\Contract\Mentions;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\PersonalDataExport;
use Foresi\Shared\Contract\Privacy\PersonalDataSource;

/**
 * The documents about a person: linked to their contact, signed by them,
 * created by their user, or whose title or filled-in values mention them,
 * with their files (the generated PDF, the signed copy and its certificate);
 * and the person's own signers.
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
        throw new \LogicException('Erasure of personal data comes in a later release.');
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
