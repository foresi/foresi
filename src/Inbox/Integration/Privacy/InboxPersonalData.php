<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Inbox\Integration\Privacy;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Foresi\Inbox\Domain\InboxItem;
use Foresi\Inbox\Domain\ItemOutput;
use Foresi\Inbox\Domain\Suggestion;
use Foresi\Inbox\Domain\SuggestionStep;
use Foresi\Mail\Contract\MessageRetention;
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
 * The inbox about a person: the items matched to their contact, in their
 * inbox, or sent or forwarded from their address; the suggestions on those
 * items, proposed or decided by their user, or quoting them; and the steps of
 * those suggestions or whose input mentions them. The mail itself is Mail's.
 *
 * Erasure removes an item about the person, matched to their contact or sent
 * or forwarded from their address, with its suggestions, steps and outputs,
 * and releases its mail to Mail's purge. An item in the person's own inbox
 * stays with the firm, as do the suggestions they proposed or decided: only
 * the person's names and addresses are taken out of their text.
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
        private PersonalValues $personalValues,
        private MessageRetention $retention,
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
            $sent = $this->sentBy($subject->emailAddresses);
            $items[FoundBy::EmailAddress->value] = [] === $sent
                ? ['LOWER(i.originalFrom) IN (:emails)', ['emails' => $subject->emailAddresses]]
                : ['(LOWER(i.originalFrom) IN (:emails) OR i.id IN (:sent))', ['emails' => $subject->emailAddresses, 'sent' => $sent]];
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
        $erased = [];
        /** @var array<string, InboxItem> $items */
        $items = $this->byId($this->load(InboxItem::class, $found->of(self::ITEM)));
        $sent = [];
        if ([] !== $subject->emailAddresses) {
            foreach (array_chunk(array_map(static fn (InboxItem $item): string => $item->mailMessageId(), array_values($items)), self::BATCH) as $mails) {
                $sent += array_flip($this->sentBy($subject->emailAddresses, $mails));
            }
        }
        $removed = [];
        foreach ($found->of(self::ITEM) as $record) {
            $item = $items[$record->id] ?? null;
            if (!$item instanceof InboxItem) {
                $erased[] = RecordErasure::deleted(self::ITEM, $record->id);
            } elseif (isset($sent[$item->id()]) || $this->isAbout($item, $subject)) {
                $removed[$item->id()] = $item;
                $erased[] = RecordErasure::deleted(self::ITEM, $item->id());
            } else {
                // In the person's own inbox: the mail of someone else, the firm's.
                $this->personalValues->eraseMentions($item, $subject);
                $erased[] = RecordErasure::erased(self::ITEM, $item->id());
            }
        }

        /** @var array<string, Suggestion> $suggestions */
        $suggestions = $this->byId($this->load(Suggestion::class, $found->of(self::SUGGESTION)));
        foreach ($found->of(self::SUGGESTION) as $record) {
            $suggestion = $suggestions[$record->id] ?? null;
            if (!$suggestion instanceof Suggestion || isset($removed[$suggestion->item()->id()])) {
                $erased[] = RecordErasure::deleted(self::SUGGESTION, $record->id);

                continue;
            }
            $this->personalValues->eraseMentions($suggestion, $subject);
            $erased[] = RecordErasure::erased(self::SUGGESTION, $suggestion->id());
        }

        /** @var array<string, SuggestionStep> $steps */
        $steps = $this->byId($this->load(SuggestionStep::class, $found->of(self::STEP)));
        foreach ($found->of(self::STEP) as $record) {
            $step = $steps[$record->id] ?? null;
            if (!$step instanceof SuggestionStep || isset($removed[$step->suggestion()->item()->id()])) {
                $erased[] = RecordErasure::deleted(self::STEP, $record->id);

                continue;
            }
            $this->personalValues->eraseMentions($step, $subject);
            $erased[] = RecordErasure::erased(self::STEP, $step->id());
        }

        $this->remove(array_values($removed), $context);

        return new ErasureOutcome(...$erased);
    }

    /**
     * Whether the item is about the person: matched to their contact, or
     * forwarded from their address. A mail they sent is found by its sender.
     */
    private function isAbout(InboxItem $item, DataSubject $subject): bool
    {
        return \in_array($item->contactId(), $subject->partyIds, true)
            || (null !== $item->originalFrom() && $subject->hasEmailAddress($item->originalFrom()));
    }

    /**
     * Removes the items with their suggestions, steps and outputs, and releases
     * their mail to Mail's purge, which removes it with its raw file after the
     * erasure is stored.
     *
     * @param list<InboxItem> $items
     */
    private function remove(array $items, ErasureContext $context): void
    {
        foreach (array_chunk($items, self::BATCH) as $batch) {
            $ids = array_map(static fn (InboxItem $item): string => $item->id(), $batch);
            $this->em->createQuery('DELETE FROM '.SuggestionStep::class.' t WHERE IDENTITY(t.suggestion) IN (SELECT s.id FROM '.Suggestion::class.' s WHERE IDENTITY(s.item) IN (:items))')
                ->setParameter('items', $ids)
                ->execute();
            $this->em->createQuery('DELETE FROM '.Suggestion::class.' s WHERE IDENTITY(s.item) IN (:items)')
                ->setParameter('items', $ids)
                ->execute();
            $this->em->createQuery('DELETE FROM '.ItemOutput::class.' o WHERE IDENTITY(o.item) IN (:items)')
                ->setParameter('items', $ids)
                ->execute();
            foreach ($batch as $item) {
                $this->retention->release($item->mailMessageId(), $context->at);
                $this->em->remove($item);
            }
        }
    }

    /**
     * The items whose mail one of the addresses sent, of these mails only when given.
     *
     * @param list<string>      $emailAddresses lowercase
     * @param list<string>|null $mails
     *
     * @return list<string>
     */
    private function sentBy(array $emailAddresses, ?array $mails = null): array
    {
        $sql = 'SELECT i.id FROM inbox_item i JOIN mail_message m ON m.id = i.mail_message_id WHERE LOWER(m.from_address) IN (?)';
        $parameters = [$emailAddresses];
        $types = [ArrayParameterType::STRING];
        if (null !== $mails) {
            $sql .= ' AND i.mail_message_id IN (?)';
            $parameters[] = $mails;
            $types[] = ArrayParameterType::STRING;
        }

        return array_map($this->id(...), $this->em->getConnection()->fetchFirstColumn($sql, $parameters, $types));
    }

    /**
     * @template T of object
     *
     * @param class-string<T>   $class
     * @param list<FoundRecord> $found
     *
     * @return list<T>
     */
    private function load(string $class, array $found): array
    {
        $entities = [];
        foreach (array_chunk(array_map(static fn (FoundRecord $record): string => $record->id, $found), self::BATCH) as $batch) {
            $entities = [...$entities, ...$this->em->getRepository($class)->findBy(['id' => $batch])];
        }

        return $entities;
    }

    /**
     * @template T of InboxItem|Suggestion|SuggestionStep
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
