<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Idoklad\Integration\Privacy;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Foresi\Idoklad\Domain\IdokladImportRun;
use Foresi\Idoklad\Domain\IdokladLink;
use Foresi\Idoklad\Domain\IdokladRecord;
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
use Foresi\Shared\Domain\Id;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The iDoklad records about a person: the pulled records that became their
 * contact, with the links that say so, the pulled records whose payload
 * mentions them, with the PDF pulled for each, and the import runs whose
 * report mentions them. A run does not keep who started it.
 *
 * Erasure removes a pulled record about the person, a copy of what iDoklad
 * holds, with its PDF once the erasure is stored; what the import made of it
 * is its module's. A link stays, holding no more than the ids, so a later run
 * does not import the person again. The person's names and addresses are
 * taken out of the reports of the runs.
 */
final readonly class IdokladPersonalData implements PersonalDataSource
{
    public const string RECORD = 'idoklad_record';
    public const string LINK = 'idoklad_link';
    public const string IMPORT_RUN = 'idoklad_import_run';

    /** Ids per query at most, well below the parameter limits of the databases. */
    private const int CHUNK = 500;

    /** The key of a pulled PDF, as DiskIdokladFiles stores it: the record's id, once under a tenant. */
    private const string PDF_KEY = '/^(?:[0-9a-f-]{36}\/)?([0-9a-f-]{36})\.pdf$/D';

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
        private PersonalValues $personalValues,
        #[Autowire(param: 'app.idoklad_files_dir')]
        private string $pdfDirectory,
    ) {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        $patterns = Mentions::patterns($subject);
        $found = [];
        foreach ($this->rows('SELECT l.id AS link, r.id AS record FROM idoklad_link l LEFT JOIN idoklad_record r ON r.resource = l.resource AND r.external_id = l.external_id WHERE l.target_id IN (?)', Id::onlyUuids($subject->partyIds)) as $row) {
            $found[] = new FoundRecord(self::LINK, $row['link'], FoundBy::Contact);
            if ('' !== $row['record']) {
                $found[] = new FoundRecord(self::RECORD, $row['record'], FoundBy::Contact);
            }
        }
        foreach ($this->mentioning('SELECT id FROM idoklad_record WHERE %s', ['payload'], $patterns) as $id) {
            $found[] = new FoundRecord(self::RECORD, $id, FoundBy::Mention);
        }
        foreach ($this->mentioning('SELECT id FROM idoklad_import_run WHERE %s', ['CAST(report AS TEXT)'], $this->inJson($patterns)) as $id) {
            $found[] = new FoundRecord(self::IMPORT_RUN, $id, FoundBy::Mention);
        }

        return new FoundRecords(...$found);
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        foreach ($this->load(IdokladRecord::class, $found, self::RECORD) as $record) {
            $export->record(self::RECORD, $record->id(), $this->values->of($record));
            $path = $this->pdfOf($record);
            if (null !== $path) {
                $export->file(self::RECORD, $record->id(), $record->resource()->value.'-'.$record->externalId().'.pdf', $path);
            }
        }
        foreach ($this->load(IdokladLink::class, $found, self::LINK) as $link) {
            $export->record(self::LINK, $link->id(), $this->values->of($link));
        }
        foreach ($this->load(IdokladImportRun::class, $found, self::IMPORT_RUN) as $run) {
            $export->record(self::IMPORT_RUN, $run->id(), $this->values->of($run));
        }
    }

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        $erased = [];
        $records = $this->byId($this->load(IdokladRecord::class, $found, self::RECORD));
        foreach ($found->of(self::RECORD) as $one) {
            $record = $records[$one->id] ?? null;
            if ($record instanceof IdokladRecord) {
                $path = $this->pdfPathOf($record);
                $this->em->remove($record);
                if (null !== $path) {
                    $context->afterwards(static function () use ($path): void {
                        if (is_file($path)) {
                            unlink($path);
                        }
                    });
                }
            }
            $erased[] = RecordErasure::deleted(self::RECORD, $one->id);
        }
        $links = $this->byId($this->load(IdokladLink::class, $found, self::LINK));
        foreach ($found->of(self::LINK) as $one) {
            // The ids only: kept, so a later run leaves the person's contact alone and does not import them again.
            $erased[] = isset($links[$one->id]) ? RecordErasure::erased(self::LINK, $one->id) : RecordErasure::deleted(self::LINK, $one->id);
        }
        $runs = $this->byId($this->load(IdokladImportRun::class, $found, self::IMPORT_RUN));
        foreach ($found->of(self::IMPORT_RUN) as $one) {
            $run = $runs[$one->id] ?? null;
            if (!$run instanceof IdokladImportRun) {
                $erased[] = RecordErasure::deleted(self::IMPORT_RUN, $one->id);

                continue;
            }
            $this->personalValues->eraseMentions($run, $subject);
            $erased[] = RecordErasure::erased(self::IMPORT_RUN, $one->id);
        }

        return new ErasureOutcome(...$erased);
    }

    /**
     * The pulled PDF of the record, when its key names the record's file.
     */
    private function pdfPathOf(IdokladRecord $record): ?string
    {
        $key = $record->pdfKey();
        if (null === $key || 1 !== preg_match(self::PDF_KEY, $key, $parts) || $parts[1] !== $record->id()) {
            return null;
        }

        return $this->pdfDirectory.'/'.$key;
    }

    /**
     * @template T of IdokladRecord|IdokladLink|IdokladImportRun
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
     * The pulled PDF of the record on disk, when its key names the record's file.
     */
    private function pdfOf(IdokladRecord $record): ?string
    {
        $path = $this->pdfPathOf($record);

        return null !== $path && is_file($path) ? $path : null;
    }

    /**
     * The rows of a query whose one parameter is a list of ids, asked in chunks.
     *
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
