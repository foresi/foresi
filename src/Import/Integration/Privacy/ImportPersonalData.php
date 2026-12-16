<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Import\Integration\Privacy;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Foresi\Import\Application\ImportFiles;
use Foresi\Import\Domain\Import;
use Foresi\Import\Domain\ImportMissingRecord;
use Foresi\Import\Domain\ImportRow;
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
 * The imports a person uploaded and the rows that mention them (ADR 0058):
 * an import by its user, with the uploaded file while it is kept; a row or a
 * missing record by a mention of the person's names or e-mail addresses in
 * the cells it read or the values it replaced. Imports are purged after 30
 * days, so this finds only the recent ones.
 */
final readonly class ImportPersonalData implements PersonalDataSource
{
    public const string IMPORT = 'import';
    public const string IMPORT_ROW = 'import_row';
    public const string IMPORT_MISSING_RECORD = 'import_missing_record';

    /** The entity of each record kind. */
    private const array ENTITIES = [
        self::IMPORT => Import::class,
        self::IMPORT_ROW => ImportRow::class,
        self::IMPORT_MISSING_RECORD => ImportMissingRecord::class,
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
        private ImportFiles $files,
    ) {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        return new FoundRecords(
            ...$this->linked(self::IMPORT, 'import', 'actor_user_id', $subject->userIds, FoundBy::User),
            ...$this->mentioning(self::IMPORT, 'import', ['original_name'], [], $subject),
            ...$this->mentioning(self::IMPORT_ROW, 'import_row', [], ['raw', 'before'], $subject),
            ...$this->mentioning(self::IMPORT_MISSING_RECORD, 'import_missing_record', [], ['before'], $subject),
        );
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        foreach (self::ENTITIES as $record => $class) {
            $ids = array_map(static fn (FoundRecord $found): string => $found->id, $found->of($record));
            foreach ($this->em->getRepository($class)->findBy(['id' => $ids]) as $entity) {
                $export->record($record, $entity->id(), $this->values->of($entity));
                if ($entity instanceof Import) {
                    $this->file($entity, $export);
                }
            }
        }
    }

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        throw new \LogicException('Erasure of personal data comes in a later release.');
    }

    /**
     * The uploaded file of an import, unless it was purged.
     */
    private function file(Import $import, PersonalDataExport $export): void
    {
        $key = $import->fileKey();
        if (null === $key) {
            return;
        }
        try {
            $path = $this->files->path($key);
        } catch (\RuntimeException) {
            return;
        }
        $export->file(self::IMPORT, $import->id(), $import->originalName(), $path);
    }

    /**
     * The rows whose column holds one of the ids.
     *
     * @param list<string> $ids
     *
     * @return list<FoundRecord>
     */
    private function linked(string $record, string $table, string $column, array $ids, FoundBy $by): array
    {
        /** @var list<string> $found */
        $found = $this->em->getConnection()->fetchFirstColumn(
            \sprintf('SELECT id FROM %s WHERE %s IN (?)', $table, $column),
            [$ids],
            [ArrayParameterType::STRING],
        );

        return array_map(static fn (string $id): FoundRecord => new FoundRecord($record, $id, $by), $found);
    }

    /**
     * The rows whose free text mentions one of the person's names or e-mail
     * addresses; a JSON column is searched as its text, where a letter outside
     * ASCII is written as an escape.
     *
     * @param list<string> $columns     of text
     * @param list<string> $jsonColumns of JSON
     *
     * @return list<FoundRecord>
     */
    private function mentioning(string $record, string $table, array $columns, array $jsonColumns, DataSubject $subject): array
    {
        $conditions = [];
        $parameters = [];
        foreach ($columns as $column) {
            foreach (Mentions::patterns($subject) as $pattern) {
                $conditions[] = 'LOWER('.$column.") LIKE ? ESCAPE '".Mentions::ESCAPE."'";
                $parameters[] = $pattern;
            }
        }
        foreach ($jsonColumns as $column) {
            foreach ($this->jsonPatterns($subject) as $pattern) {
                $conditions[] = 'LOWER(CAST('.$column." AS TEXT)) LIKE ? ESCAPE '".Mentions::ESCAPE."'";
                $parameters[] = $pattern;
            }
        }
        if ([] === $conditions) {
            return [];
        }
        /** @var list<string> $ids */
        $ids = $this->em->getConnection()->fetchFirstColumn('SELECT id FROM '.$table.' WHERE '.implode(' OR ', $conditions), $parameters);

        return array_map(static fn (string $id): FoundRecord => new FoundRecord($record, $id, FoundBy::Mention), $ids);
    }

    /**
     * The patterns of a mention in JSON text: as written, and with the letters
     * outside ASCII escaped as JSON writes them.
     *
     * @return list<string>
     */
    private function jsonPatterns(DataSubject $subject): array
    {
        $patterns = Mentions::patterns($subject);
        foreach ([...$subject->names, ...$subject->emailAddresses] as $term) {
            $patterns[] = '%'.addcslashes(trim(json_encode(mb_strtolower($term), \JSON_THROW_ON_ERROR), '"'), Mentions::ESCAPE.'%_').'%';
        }

        return $patterns;
    }
}
