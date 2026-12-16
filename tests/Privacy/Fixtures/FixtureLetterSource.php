<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Fixtures;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Privacy\Contract\Mentions;
use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Privacy\Contract\RetainedDocument;
use Foresi\Privacy\Contract\Retention;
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
 * The personal data source of the letters, only in the tests: a letter is
 * found by its contact, its user, or a mention of the person in its body, and
 * exported with its copy. Setting $failing makes find() throw.
 */
final class FixtureLetterSource implements PersonalDataSource
{
    public const string RECORD = 'letter';

    public bool $failing = false;

    /** The erasure says nothing of the first letter it found, as a faulty source might. */
    public bool $forgetting = false;

    /** The erasure also erases a part of a letter it did not find, as a source may. */
    public bool $erasingParts = false;

    /** The erasure also deletes this letter it did not find, as a source deletes a part of a record about the person. */
    public ?string $alsoDeleting = null;

    /** Whether a sent letter is kept for its country's period from the day it was sent, else on KEPT_ON with no end. */
    public bool $byCountry = false;

    /** Whether a sent letter is still kept when its period has ended, as a module may keep it on another duty. */
    public bool $keepingAfterEnd = false;

    public function __construct(private readonly EntityManagerInterface $em, private readonly RecordValues $values, private readonly PersonalValues $personal, private readonly Retention $retention)
    {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        if ($this->failing) {
            throw new \RuntimeException('The letters cannot be read.');
        }
        $found = [];
        foreach ($this->em->getRepository(FixtureLetter::class)->findBy([], ['id' => 'ASC']) as $letter) {
            $by = match (true) {
                null !== $letter->partyId && \in_array($letter->partyId, $subject->partyIds, true) => FoundBy::Contact,
                null !== $letter->userId && \in_array($letter->userId, $subject->userIds, true) => FoundBy::User,
                Mentions::matches($subject, $letter->body) => FoundBy::Mention,
                default => null,
            };
            if (null !== $by) {
                $found[] = FixtureLetterState::InUse === $letter->state && FoundBy::Mention !== $by
                    ? new FoundRecord(self::RECORD, $letter->id, $by, 'Letter in use', true)
                    : new FoundRecord(self::RECORD, $letter->id, $by);
            }
        }

        return new FoundRecords(...$found);
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        foreach ($found->of(self::RECORD) as $record) {
            $letter = $this->em->find(FixtureLetter::class, $record->id);
            if (!$letter instanceof FixtureLetter) {
                continue;
            }
            $export->record(self::RECORD, $letter->id, $this->values->of($letter));
            if (null !== $letter->copyPath) {
                $export->file(self::RECORD, $letter->id, 'copy.txt', $letter->copyPath);
            }
        }
    }

    /** A sent letter is kept, as an issued document would be. */
    public const string KEPT_ON = 'A test of letters sent';

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        $erased = [];
        foreach ($found->of(self::RECORD) as $record) {
            $letter = $this->em->find(FixtureLetter::class, $record->id);
            if (!$letter instanceof FixtureLetter) {
                $erased[] = RecordErasure::deleted(self::RECORD, $record->id);
                continue;
            }
            if (FixtureLetterState::Sent === $letter->state && (!$context->retentionEnded || $this->keepingAfterEnd)) {
                $erased[] = $this->byCountry
                    ? $this->retention->retained(self::RECORD, $letter->id, RetainedDocument::IssuedInvoice, $letter->sentOn)
                    : RecordErasure::retained(self::RECORD, $letter->id, self::KEPT_ON, null);
                continue;
            }
            if (FixtureLetterState::InUse === $letter->state) {
                if ($context->deletes(self::RECORD, $letter->id)) {
                    $this->em->remove($letter);
                    $erased[] = RecordErasure::deleted(self::RECORD, $letter->id);
                } else {
                    $erased[] = RecordErasure::kept(self::RECORD, $letter->id);
                }
                continue;
            }
            if (FoundBy::Mention === $record->by) {
                $this->personal->eraseMentions($letter, $subject);
            } else {
                foreach ($this->personal->erase($letter, $subject) as $path) {
                    $context->afterwards(static function () use ($path): void {
                        if (is_file($path)) {
                            unlink($path);
                        }
                    });
                }
                $letter->copyPath = null;
            }
            $erased[] = RecordErasure::erased(self::RECORD, $letter->id);
        }

        if ($this->forgetting) {
            array_shift($erased);
        }
        if (null !== $this->alsoDeleting) {
            $part = $this->em->find(FixtureLetter::class, $this->alsoDeleting);
            if ($part instanceof FixtureLetter) {
                $this->em->remove($part);
                $erased[] = RecordErasure::deleted(self::RECORD, $part->id);
            }
        }
        if ($this->erasingParts && [] !== $erased) {
            $erased[] = RecordErasure::deleted('letter_part', $erased[0]->id);
        }

        return new ErasureOutcome(...$erased);
    }
}
