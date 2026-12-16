<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Attachment\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Attachment\Application\AttachmentFiles;
use Foresi\Attachment\Application\AttachmentFileUnreadable;
use Foresi\Attachment\Application\Attachments;
use Foresi\Attachment\Domain\Attachment;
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

/**
 * The attachments the person's users uploaded or deleted, and those whose file
 * name mentions the person, deleted ones still in the trash too, each with its
 * file. The attachments of a record about the person are the record's module's
 * to export with the record.
 *
 * Erasure keeps the attachments and their files, which are the work of the
 * firm, with who uploaded or deleted them, and replaces the mentions of the
 * person in their file names. An attachment whose name mentions the person
 * is deletable: the owner sees its name and may choose to delete it with its
 * file. The attachments of a record about the person are the record's
 * module's to delete, with their files.
 */
final readonly class AttachmentPersonalData implements PersonalDataSource
{
    public const string ATTACHMENT = 'attachment';

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
        private AttachmentFiles $files,
        private PersonalValues $personal,
        private Attachments $attachments,
    ) {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        $found = [];
        // The mentions first: a file named after the person is one the owner may delete, whoever uploaded it.
        $patterns = Mentions::patterns($subject);
        if ([] !== $patterns) {
            $conditions = [];
            $parameters = [];
            foreach ($patterns as $index => $pattern) {
                $conditions[] = 'LOWER(a.fileName) LIKE :mention'.$index." ESCAPE '".Mentions::ESCAPE."'";
                $parameters['mention'.$index] = $pattern;
            }
            foreach ($this->named(implode(' OR ', $conditions), $parameters) as $id => $name) {
                $found[] = new FoundRecord(self::ATTACHMENT, $id, FoundBy::Mention, $name, true);
            }
        }
        if ([] !== $subject->userIds) {
            foreach (array_keys($this->named('a.uploadedBy IN (:users) OR a.deletedBy IN (:users)', ['users' => $subject->userIds])) as $id) {
                $found[] = new FoundRecord(self::ATTACHMENT, (string) $id, FoundBy::User);
            }
        }

        return new FoundRecords(...$found);
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        $ids = array_map(static fn (FoundRecord $one): string => $one->id, $found->of(self::ATTACHMENT));
        if ([] === $ids) {
            return;
        }
        foreach ($this->em->getRepository(Attachment::class)->findBy(['id' => $ids], ['id' => 'ASC']) as $attachment) {
            $export->record(self::ATTACHMENT, $attachment->id(), $this->values->of($attachment));
            try {
                $path = $this->files->read($attachment->id(), $attachment->storageKey(), $attachment->sha256());
            } catch (AttachmentFileUnreadable) {
                // A file that is missing or changed is left out; its record still names it.
                continue;
            }
            $export->file(self::ATTACHMENT, $attachment->id(), $attachment->fileName(), $path);
        }
    }

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        $erasures = [];
        foreach ($found->all() as $record) {
            if (self::ATTACHMENT !== $record->record) {
                throw new \LogicException(\sprintf('Attachment has no record of the kind "%s".', $record->record));
            }
            $attachment = $this->em->find(Attachment::class, $record->id);
            if (null === $attachment) {
                $erasures[] = RecordErasure::deleted($record->record, $record->id);

                continue;
            }
            if ($record->deletable && $context->deletes($record->record, $record->id)) {
                $key = $attachment->storageKey();
                $this->attachments->remove($attachment);
                $context->afterwards(fn () => $this->files->remove($key));
                $erasures[] = RecordErasure::deleted($record->record, $record->id);

                continue;
            }
            $this->personal->eraseMentions($attachment, $subject);
            $erasures[] = RecordErasure::erased($record->record, $record->id);
        }

        return new ErasureOutcome(...$erasures);
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return list<string>
     */
    /**
     * @param array<string, mixed> $parameters
     *
     * @return array<string, string> the file names of the attachments, by id
     */
    private function named(string $condition, array $parameters): array
    {
        $named = [];
        foreach ($this->em->createQuery('SELECT a.id, a.fileName FROM '.Attachment::class.' a WHERE '.$condition.' ORDER BY a.id')->setParameters($parameters)->getArrayResult() as $row) {
            $named[(string) $row['id']] = (string) $row['fileName'];
        }

        return $named;
    }
}
