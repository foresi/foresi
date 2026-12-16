<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Erasure\Ledger;

use Foresi\Privacy\Domain\ErasureRunKind;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;

/**
 * One erasure run as the ledger file keeps it (ADR 0064): enough to apply
 * it again to a restored database, and ids only, so the ledger itself holds
 * no personal data. The records are what each module found, not their labels.
 */
final readonly class LedgerLine
{
    public const int VERSION = 1;

    /**
     * @param list<string>                                                                        $partyIds
     * @param list<string>                                                                        $userIds
     * @param list<array{string, string}>                                                         $deletions the records the owner chose to delete whole, as record and id
     * @param array<string, list<array{record: string, id: string, by: string, deletable: bool}>> $found     by module id
     */
    public function __construct(
        public string $id,
        public string $requestId,
        public ErasureRunKind $kind,
        public \DateTimeImmutable $at,
        public ?string $by,
        public array $partyIds,
        public array $userIds,
        public array $deletions,
        public array $found,
    ) {
    }

    /**
     * @param list<string>                $partyIds
     * @param list<string>                $userIds
     * @param list<array{string, string}> $deletions
     * @param array<string, FoundRecords> $found
     */
    public static function of(string $id, string $requestId, ErasureRunKind $kind, \DateTimeImmutable $at, ?string $by, array $partyIds, array $userIds, array $deletions, array $found): self
    {
        $records = [];
        foreach ($found as $module => $moduleFound) {
            $records[$module] = array_map(static fn (FoundRecord $record): array => ['record' => $record->record, 'id' => $record->id, 'by' => $record->by->value, 'deletable' => $record->deletable], $moduleFound->all());
        }

        return new self($id, $requestId, $kind, $at, $by, $partyIds, $userIds, $deletions, $records);
    }

    /**
     * @return array<string, FoundRecords> by module id
     */
    public function foundRecords(): array
    {
        $found = [];
        foreach ($this->found as $module => $records) {
            $found[$module] = new FoundRecords(...array_map(static fn (array $record): FoundRecord => new FoundRecord($record['record'], $record['id'], FoundBy::from($record['by']), deletable: $record['deletable']), $records));
        }

        return $found;
    }

    public function toJson(): string
    {
        return json_encode([
            'v' => self::VERSION,
            'id' => $this->id,
            'request' => $this->requestId,
            'kind' => $this->kind->value,
            'at' => $this->at->format(\DATE_RFC3339_EXTENDED),
            'by' => $this->by,
            'parties' => $this->partyIds,
            'users' => $this->userIds,
            'delete' => $this->deletions,
            'found' => (object) $this->found,
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
    }

    /**
     * @throws \UnexpectedValueException when the line is not one this version wrote
     */
    public static function fromJson(string $json): self
    {
        try {
            $line = json_decode($json, true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $invalid) {
            throw new \UnexpectedValueException('The line is not JSON: '.$invalid->getMessage(), 0, $invalid);
        }
        if (!\is_array($line) || self::VERSION !== ($line['v'] ?? null)) {
            throw new \UnexpectedValueException(\sprintf('The line is not of ledger version %d.', self::VERSION));
        }
        $at = \DateTimeImmutable::createFromFormat(\DATE_RFC3339_EXTENDED, self::string($line, 'at'));
        $kind = ErasureRunKind::tryFrom(self::string($line, 'kind'));
        if (!$at instanceof \DateTimeImmutable || !$kind instanceof ErasureRunKind) {
            throw new \UnexpectedValueException('The line has no valid time or kind.');
        }
        $by = $line['by'] ?? null;
        $found = [];
        foreach (self::list($line, 'found', true) as $module => $records) {
            if (!\is_string($module) || !\is_array($records)) {
                throw new \UnexpectedValueException('The found records are not listed by module.');
            }
            foreach ($records as $record) {
                $way = \is_array($record) && \is_string($record['by'] ?? null) ? FoundBy::tryFrom($record['by']) : null;
                if (!$way instanceof FoundBy || !\is_string($record['record'] ?? null) || !\is_string($record['id'] ?? null) || !\is_bool($record['deletable'] ?? null)) {
                    throw new \UnexpectedValueException(\sprintf('A found record of %s is not valid.', $module));
                }
                $found[$module][] = ['record' => $record['record'], 'id' => $record['id'], 'by' => $way->value, 'deletable' => $record['deletable']];
            }
            $found[$module] ??= [];
        }
        $deletions = [];
        foreach (self::list($line, 'delete') as $deletion) {
            if (!\is_array($deletion) || !\is_string($deletion[0] ?? null) || !\is_string($deletion[1] ?? null)) {
                throw new \UnexpectedValueException('A record to delete is not a record and an id.');
            }
            $deletions[] = [$deletion[0], $deletion[1]];
        }

        return new self(
            self::string($line, 'id'),
            self::string($line, 'request'),
            $kind,
            $at,
            \is_string($by) ? $by : null,
            self::strings($line, 'parties'),
            self::strings($line, 'users'),
            $deletions,
            $found,
        );
    }

    /**
     * @param array<mixed> $line
     */
    private static function string(array $line, string $key): string
    {
        $value = $line[$key] ?? null;
        if (!\is_string($value) || '' === $value) {
            throw new \UnexpectedValueException(\sprintf('The line has no %s.', $key));
        }

        return $value;
    }

    /**
     * @param array<mixed> $line
     *
     * @return array<mixed>
     */
    private static function list(array $line, string $key, bool $map = false): array
    {
        $value = $line[$key] ?? null;
        if (!\is_array($value) || (!$map && !array_is_list($value))) {
            throw new \UnexpectedValueException(\sprintf('The line has no list of %s.', $key));
        }

        return $value;
    }

    /**
     * @param array<mixed> $line
     *
     * @return list<string>
     */
    private static function strings(array $line, string $key): array
    {
        $ids = [];
        foreach (self::list($line, $key) as $value) {
            $ids[] = \is_string($value) ? $value : throw new \UnexpectedValueException(\sprintf('The %s are not ids.', $key));
        }

        return $ids;
    }
}
