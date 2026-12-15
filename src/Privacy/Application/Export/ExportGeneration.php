<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Export;

use Foresi\Privacy\Application\PrivacyRequests;
use Foresi\Privacy\Application\Sources;
use Foresi\Privacy\Application\Subjects;
use Foresi\Privacy\Domain\ExportState;
use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\UnitOfWork;
use Foresi\Shared\Domain\Module\ModuleId;
use Foresi\Shared\Infrastructure\Module\InstalledModules;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Generates the export of a request in the background (ADR 0058): asks every
 * module's source to find then export what it keeps about the person, adds to
 * each record its history from the audit log, and writes one ZIP with
 * data.json, README.html and the files. Anything that goes wrong marks the
 * export failed and leaves no file; an export that was ready before stays.
 *
 * data.json, format version FORMAT_VERSION:
 *
 *     {"format": "foresi-privacy-export", "format_version": 1, "generated_at": "<ISO 8601>",
 *      "request": {"id", "kind", "received_on", "due_on"},
 *      "subject": {"party_ids": [...], "user_ids": [...]},
 *      "modules": {"<module>": {"<record kind>": [{"id", "found_by", "values": {...}, "history": [...]}]}},
 *      "files": [{"module", "record", "id", "name", "path", "missing"}]}
 *
 * found_by is why the record was found (FoundBy), null for one a source
 * exported beside what it found; a history entry is {"at", "action",
 * "actor": {"kind", "user_id"}, "changes": {"<field>": [old, new]}}; path is
 * where the file is in the ZIP, null for a file that was missing.
 */
final readonly class ExportGeneration
{
    public const string FORMAT = 'foresi-privacy-export';
    public const int FORMAT_VERSION = 1;

    public function __construct(
        private PrivacyRequests $requests,
        private Subjects $subjects,
        private Sources $sources,
        private RecordHistories $histories,
        private ExportStore $store,
        private Readme $readme,
        private InstalledModules $modules,
        private UnitOfWork $unit,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return bool whether the export is ready
     */
    public function generate(GenerateExport $message): bool
    {
        $request = $this->requests->get($message->requestId);
        if (!$request instanceof PrivacyRequest || ExportState::Generating !== $request->exportState()) {
            return false;
        }
        $key = null;
        try {
            $key = $this->write($request, $message->locale);
            $previous = $request->exportFileKey();
            $this->unit->run(fn (): bool => $this->ready($request, $key));
            if (null !== $previous && $previous !== $key) {
                $this->store->delete($previous);
            }

            return true;
        } catch (\Throwable $failure) {
            if (null !== $key) {
                $this->store->delete($key);
            }
            $this->logger->error('The export of a privacy request failed.', ['request' => $request->id(), 'error' => $failure::class, 'code' => $failure->getCode()]);
            // A unit that failed replaced the entity manager: the request is read again from the fresh one.
            $id = $request->id();
            $this->unit->run(function () use ($id): bool {
                $this->requests->get($id)?->exportFailed();

                return true;
            });

            return false;
        }
    }

    private function ready(PrivacyRequest $request, string $key): bool
    {
        $request->exportReady($key, $this->now());

        return true;
    }

    private function write(PrivacyRequest $request, string $locale): string
    {
        $subject = $this->subjects->of($request);
        $export = new CollectedExport();
        $found = [];
        foreach ($this->sources->all() as $module => $source) {
            $records = $source->find($subject);
            foreach ($records->all() as $record) {
                $found[$module][$record->record][$record->id] = $record;
            }
            if ($records->isEmpty()) {
                continue;
            }
            $export->forModule($module);
            $source->export($subject, $records, $export);
        }
        $histories = $this->histories->of($export->ids());

        $modules = [];
        $counts = [];
        foreach ($export->records() as $module => $kinds) {
            foreach ($kinds as $kind => $byId) {
                foreach ($byId as $id => $values) {
                    $by = $found[$module][$kind][(string) $id] ?? null;
                    $modules[$module][$kind][] = [
                        'id' => (string) $id,
                        'found_by' => $by instanceof FoundRecord ? $by->by->value : null,
                        'values' => $values,
                        'history' => $histories[(string) $id] ?? [],
                    ];
                }
                $counts[$module][$kind] = \count($byId);
            }
        }
        $files = array_map(static fn (ExportedFile $file): array => [
            'module' => $file->module,
            'record' => $file->record,
            'id' => $file->id,
            'name' => $file->name,
            'path' => $file->readable ? $file->entry : null,
            'missing' => !$file->readable,
        ], $export->files());
        $now = $this->now();
        $data = [
            'format' => self::FORMAT,
            'format_version' => self::FORMAT_VERSION,
            'generated_at' => $now->format(\DATE_ATOM),
            'request' => [
                'id' => $request->id(),
                'kind' => $request->kind()->value,
                'received_on' => $request->receivedOn()->format('Y-m-d'),
                'due_on' => $request->dueOn()->format('Y-m-d'),
            ],
            'subject' => ['party_ids' => $subject->partyIds, 'user_ids' => $subject->userIds],
            'modules' => [] === $modules ? new \stdClass() : $modules,
            'files' => $files,
        ];
        $readme = $this->readme->render([
            'generated_at' => $now,
            'request' => $request,
            'counts' => $counts,
            'files' => \count(array_filter($export->files(), static fn (ExportedFile $file): bool => $file->readable)),
            'recipients' => $this->recipients(),
        ], $locale);

        return $this->store->write($request->id(), $data, $readme, array_values(array_filter($export->files(), static fn (ExportedFile $file): bool => $file->readable)));
    }

    /**
     * Who the data may go to beside the firm's staff (Art. 15(1)(c)), by what is installed.
     *
     * @return list<string> the keys of the README's list: ai_reader, webhooks
     */
    private function recipients(): array
    {
        $graph = $this->modules->graph();

        return array_values(array_filter(['ai-reader' => 'ai_reader', 'webhooks' => 'webhooks'], static fn (string $key, string $module): bool => $graph->has(ModuleId::of($module)), \ARRAY_FILTER_USE_BOTH));
    }

    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now());
    }
}
