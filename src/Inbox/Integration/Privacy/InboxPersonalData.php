<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Inbox\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Inbox\Domain\InboxItem;
use Foresi\Inbox\Domain\Suggestion;
use Foresi\Inbox\Domain\SuggestionStep;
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
 * The inbox about a person: the items matched to their contact, in their
 * inbox or forwarded from their address; the suggestions on those items,
 * proposed or decided by their user, or quoting them; and the steps of those
 * suggestions or whose input mentions them. The mail itself is Mail's.
 */
final readonly class InboxPersonalData implements PersonalDataSource
{
    public const string ITEM = 'inbox_item';
    public const string SUGGESTION = 'inbox_suggestion';
    public const string STEP = 'inbox_suggestion_step';

    private const int BATCH = 500;

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
    ) {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        $items = [];
        if ([] !== $subject->partyIds) {
            $items[FoundBy::Contact->value] = ['i.contactId IN (:parties)', ['parties' => $subject->partyIds]];
        }
        if ([] !== $subject->userIds) {
            $items[FoundBy::User->value] = ['i.ownerUserId IN (:users)', ['users' => $subject->userIds]];
        }
        if ([] !== $subject->emailAddresses) {
            $items[FoundBy::EmailAddress->value] = ['LOWER(i.originalFrom) IN (:emails)', ['emails' => $subject->emailAddresses]];
        }
        $suggestions = [];
        foreach ($items as $by => [$condition, $parameters]) {
            $suggestions[$by] = ['IDENTITY(s.item) IN (SELECT i.id FROM '.InboxItem::class.' i WHERE '.$condition.')', $parameters];
        }
        if ([] !== $subject->userIds) {
            $suggestions[FoundBy::User->value] = ['IDENTITY(s.item) IN (SELECT i.id FROM '.InboxItem::class.' i WHERE i.ownerUserId IN (:users)) OR s.proposedByUserId IN (:users) OR s.decidedBy IN (:users)', ['users' => $subject->userIds]];
        }
        $patterns = Mentions::patterns($subject);
        if ([] !== $patterns) {
            $suggestions[FoundBy::Mention->value] = $this->mentions('s', ['quote', 'rationale', 'rejectReason'], $patterns);
        }

        $found = [];
        foreach ($items as $by => [$condition, $parameters]) {
            foreach ($this->ids('SELECT i.id FROM '.InboxItem::class.' i WHERE '.$condition, $parameters) as $id) {
                $found[] = new FoundRecord(self::ITEM, $id, FoundBy::from($by));
            }
        }
        foreach ($suggestions as $by => [$condition, $parameters]) {
            foreach ($this->ids('SELECT s.id FROM '.Suggestion::class.' s WHERE '.$condition, $parameters) as $id) {
                $found[] = new FoundRecord(self::SUGGESTION, $id, FoundBy::from($by));
            }
            foreach ($this->ids('SELECT t.id FROM '.SuggestionStep::class.' t WHERE IDENTITY(t.suggestion) IN (SELECT s.id FROM '.Suggestion::class.' s WHERE '.$condition.')', $parameters) as $id) {
                $found[] = new FoundRecord(self::STEP, $id, FoundBy::from($by));
            }
        }
        foreach ($this->mentioningInputs($this->jsonPatterns($subject)) as $id) {
            $found[] = new FoundRecord(self::STEP, $id, FoundBy::Mention);
        }

        return new FoundRecords(...$found);
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        foreach ([self::ITEM => InboxItem::class, self::SUGGESTION => Suggestion::class, self::STEP => SuggestionStep::class] as $record => $class) {
            $ids = array_map(static fn (FoundRecord $one): string => $one->id, $found->of($record));
            foreach (array_chunk($ids, self::BATCH) as $batch) {
                foreach ($this->em->getRepository($class)->findBy(['id' => $batch]) as $entity) {
                    $export->record($record, $entity->id(), $this->values->of($entity));
                }
            }
        }
    }

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        throw new \LogicException('Erasure of personal data comes in a later release.');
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
     * The condition that one of the fields mentions one of the patterns.
     *
     * @param list<string> $fields
     * @param list<string> $patterns
     *
     * @return array{string, array<string, string>}
     */
    private function mentions(string $alias, array $fields, array $patterns): array
    {
        $conditions = [];
        $parameters = [];
        foreach ($patterns as $index => $pattern) {
            $parameters['mention'.$index] = $pattern;
            foreach ($fields as $field) {
                $conditions[] = "LOWER({$alias}.{$field}) LIKE :mention{$index} ESCAPE '".Mentions::ESCAPE."'";
            }
        }

        return ['('.implode(' OR ', $conditions).')', $parameters];
    }

    /**
     * The steps whose input, a JSON column read as text, mentions the person.
     *
     * @param list<string> $patterns
     *
     * @return list<string>
     */
    private function mentioningInputs(array $patterns): array
    {
        $metadata = $this->em->getClassMetadata(SuggestionStep::class);
        $conditions = [];
        $parameters = [];
        foreach ($patterns as $pattern) {
            foreach (['proposedInput', 'finalInput'] as $field) {
                $conditions[] = 'LOWER(CAST('.$metadata->getColumnName($field).' AS TEXT)) LIKE ? ESCAPE \''.Mentions::ESCAPE."'";
                $parameters[] = $pattern;
            }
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
