<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Infrastructure;

use Foresi\Audit\Application\AuditRedaction;
use Foresi\Audit\Application\RedactableEntry;
use Foresi\Audit\Domain\ActorKind;
use Foresi\Audit\Domain\AuditAction;
use Foresi\Audit\Domain\AuditEntry;
use Foresi\Privacy\Application\Erasure\HistoryRedaction;
use Foresi\Privacy\Application\Erasure\RedactedEntry;
use Foresi\Privacy\Domain\HistoryErasure;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Tests\Privacy\Fixtures\FixtureLetter;
use Foresi\Tests\Privacy\Support\PrivacyTestCase;

final class DoctrineHistoryRedactionTest extends PrivacyTestCase
{
    public function testWhatIsRootedOnARecordAboutThePersonLosesItsValuesAndAnEntityNoLongerMappedOnlyTheNames(): void
    {
        $letter = $this->letter('Dear Jana Example.', $this->jana->id());
        $part = $this->entry('Foresi\Gone\LetterPart', 'part-1', ['note' => [null, 'Call jana@example.com'], 'size' => [null, 3]], FixtureLetter::class, $letter->id);
        $other = $this->entry('Foresi\Gone\LetterPart', 'part-2', ['note' => [null, 'Call Jana Example']], FixtureLetter::class, 'another-letter');

        $redacted = $this->em->getConnection()->transactional(fn (): array => $this->redaction()->redact($this->subject(), [$letter->id => true], []));

        self::assertSame(['note' => [null, 'Call [erased]'], 'size' => [null, 3]], $this->changes($part), 'Unmapped: only the names and addresses go.');
        self::assertSame(['note' => [null, 'Call Jana Example']], $this->changes($other), 'Another record\'s history is not touched.');
        self::assertContains('part-1', array_map(static fn (RedactedEntry $entry): string => $entry->entityId, $redacted));
        self::assertNotContains('part-2', array_map(static fn (RedactedEntry $entry): string => $entry->entityId, $redacted));
    }

    public function testARetainedRecordKeepsItsHistoryEvenUnderARecordThatIsErasedAndNothingToRedactRecordsNothing(): void
    {
        $letter = $this->letter('Dear Jana Example.', $this->jana->id());
        $retained = $this->entry('Foresi\Gone\LetterPart', 'kept-part', ['note' => [null, 'Jana Example']], FixtureLetter::class, $letter->id);
        $plain = $this->entry('Foresi\Gone\LetterPart', 'plain-part', ['note' => [null, 'No one']], FixtureLetter::class, $letter->id);

        $redacted = $this->em->getConnection()->transactional(fn (): array => $this->redaction()->redact($this->subject(), [$letter->id => false], ['kept-part']));

        self::assertSame(['note' => [null, 'Jana Example']], $this->changes($retained));
        self::assertSame(['note' => [null, 'No one']], $this->changes($plain));
        self::assertSame([$letter->id], array_values(array_unique(array_map(static fn (RedactedEntry $entry): string => $entry->entityId, $redacted))));
        self::assertSame([], $this->redaction()->redact($this->subject(), [], []), 'No records, no history.');
    }

    public function testTheAuditLogIsRedactedOnlyInsideATransactionAndKeepsItsFields(): void
    {
        $id = $this->entry('Foresi\Gone\LetterPart', 'part-3', ['note' => [null, 'Jana Example']], FixtureLetter::class, 'root');
        $entry = new RedactableEntry($id, 'Foresi\Gone\LetterPart', 'part-3', FixtureLetter::class, 'root', ['note' => [null, 'Jana Example']]);
        $audit = self::getContainer()->get(AuditRedaction::class);

        try {
            $audit->redact($entry, ['note' => [null, '[erased]']]);
            self::fail('Redacted outside a transaction.');
        } catch (\LogicException $refused) {
            self::assertStringContainsString('inside the transaction', $refused->getMessage());
        }
        try {
            $this->em->getConnection()->transactional(static fn () => $audit->redact($entry, ['other' => [null, '[erased]']]));
            self::fail('Redacted other fields.');
        } catch (\LogicException $refused) {
            self::assertStringContainsString('keeps the fields', $refused->getMessage());
        }
        self::assertSame(['note' => [null, 'Jana Example']], $this->changes($id));
    }

    public function testTheRecordOfARedactionIsStoredWithoutAnActorForTheApplicationsOwnWork(): void
    {
        $stored = new HistoryErasure('0193a000-0000-7000-8000-000000000001', '0193a000-0000-7000-8000-000000000002', FixtureLetter::class, 'letter', ['body'], $this->clock->now(), null);
        $this->em->persist($stored);
        $this->em->flush();
        $this->em->clear();

        $found = $this->em->find(HistoryErasure::class, $stored->id());
        self::assertInstanceOf(HistoryErasure::class, $found);
        self::assertSame([['body'], null], [$found->fields(), $found->erasedBy()]);
    }

    /**
     * @param array<string, array<mixed>> $changes
     */
    private function entry(string $class, string $id, array $changes, string $rootClass, string $rootId): string
    {
        $entry = new AuditEntry($class, $id, AuditAction::Created, $changes, null, ActorKind::System, $this->clock->now(), null, $rootClass, $rootId);
        $this->em->persist($entry);
        $this->em->flush();

        return $entry->id();
    }

    /**
     * @return array<string, array<mixed>>
     */
    private function changes(string $entryId): array
    {
        $this->em->clear();
        $entry = $this->em->find(AuditEntry::class, $entryId);
        self::assertInstanceOf(AuditEntry::class, $entry);

        return $entry->changes();
    }

    private function subject(): DataSubject
    {
        return new DataSubject([$this->jana->id()], [], ['jana@example.com'], ['Jana Example']);
    }

    private function redaction(): HistoryRedaction
    {
        return self::getContainer()->get(HistoryRedaction::class);
    }
}
