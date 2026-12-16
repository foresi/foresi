<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Infrastructure\Api;

use Foresi\Privacy\Application\Finding;
use Foresi\Privacy\Application\RequestView;
use Foresi\Privacy\Domain\ExportState;

/**
 * A request as REST and MCP answer it, the schema PrivacyRequest of config/api/schemas.yaml.
 */
final class PrivacyJson
{
    /**
     * @param string|null $download where the ready export is downloaded
     *
     * @return array<string, mixed>
     */
    public static function request(RequestView $view, ?string $download = null): array
    {
        $request = $view->request;
        $ready = ExportState::Ready === $request->exportState();
        $json = [
            'id' => $request->id(),
            'kind' => $request->kind()->value,
            'state' => $request->state()->value,
            'subject' => ['party_id' => $request->partyId(), 'user_id' => $request->userId(), 'name' => $view->subjectName],
            'received_on' => $request->receivedOn()->format('Y-m-d'),
            'due_on' => $request->dueOn()->format('Y-m-d'),
            'overdue' => $view->overdue,
            'extension' => 0 === $request->extensionMonths() ? null : ['months' => $request->extensionMonths(), 'reason' => $request->extensionReason()],
            'handled_by' => null === $request->handledBy() ? null : ['user_id' => $request->handledBy(), 'name' => $view->handlerName],
            'closing_note' => $request->closingNote(),
            'closed_at' => $request->closedAt()?->format(\DATE_ATOM),
            'created_at' => $request->createdAt()->format(\DATE_ATOM),
            'export' => [
                'state' => $request->exportState()->value,
                'ready_at' => $ready ? $request->exportReadyAt()?->format(\DATE_ATOM) : null,
                'expires_at' => $ready ? $request->exportExpiresAt()?->format(\DATE_ATOM) : null,
                'download' => $ready ? $download : null,
            ],
        ];
        if (null !== $view->found) {
            $json['found'] = array_map(static fn (Finding $finding): array => ['module' => $finding->module, 'record' => $finding->record, 'count' => $finding->count], $view->found);
        }

        return $json;
    }
}
