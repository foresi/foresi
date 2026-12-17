<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Integration\Privacy;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Foresi\Moneta\Domain\MonetaAccount;
use Foresi\Moneta\Domain\MonetaConnection;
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
 * The MONETA records about a person: the connections they made and the
 * accounts whose owner they are by name. The sealed token never leaves.
 *
 * Erasure keeps a connection with who made it, which is the firm's work, and
 * replaces the person's name in the holder of an account.
 */
final readonly class MonetaPersonalData implements PersonalDataSource
{
    public const string CONNECTION = 'moneta_connection';
    public const string ACCOUNT = 'moneta_account';

    /** Ids per query at most, well below the parameter limits of the databases. */
    private const int CHUNK = 500;

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
        private PersonalValues $personal,
    ) {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        $found = [];
        foreach ($this->ids('SELECT id FROM moneta_connection WHERE connected_by IN (?)', $subject->userIds) as $id) {
            $found[] = new FoundRecord(self::CONNECTION, $id, FoundBy::User);
        }
        foreach ($this->mentioning('SELECT id FROM moneta_account WHERE %s', ['owner_name'], Mentions::patterns($subject)) as $id) {
            $found[] = new FoundRecord(self::ACCOUNT, $id, FoundBy::Mention);
        }

        return new FoundRecords(...$found);
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        foreach ($this->load(MonetaConnection::class, $found, self::CONNECTION) as $connection) {
            $export->record(self::CONNECTION, $connection->id(), $this->values->of($connection));
        }
        foreach ($this->load(MonetaAccount::class, $found, self::ACCOUNT) as $account) {
            $export->record(self::ACCOUNT, $account->id(), $this->values->of($account));
        }
    }

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        $entities = [];
        foreach ([...$this->load(MonetaConnection::class, $found, self::CONNECTION), ...$this->load(MonetaAccount::class, $found, self::ACCOUNT)] as $entity) {
            $entities[($entity instanceof MonetaConnection ? self::CONNECTION : self::ACCOUNT)."\0".$entity->id()] = $entity;
        }

        $erasures = [];
        foreach ($found->all() as $record) {
            $entity = $entities[$record->record."\0".$record->id] ?? null;
            if (null === $entity) {
                $erasures[] = RecordErasure::deleted($record->record, $record->id);
                continue;
            }
            $this->personal->eraseMentions($entity, $subject);
            if ($entity instanceof MonetaAccount) {
                // The holder's name is a value of its own, not free text, so only the person's name goes.
                $owner = Mentions::replace($subject, $entity->owner());
                if ($owner !== $entity->owner()) {
                    $entity->renameOwner($owner);
                }
            }
            $erasures[] = RecordErasure::erased($record->record, $record->id);
        }

        return new ErasureOutcome(...$erasures);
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
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    private function load(string $class, FoundRecords $found, string $record): array
    {
        $ids = array_map(static fn (FoundRecord $found): string => $found->id, $found->of($record));
        $entities = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            array_push($entities, ...$this->em->getRepository($class)->findBy(['id' => $chunk]));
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
