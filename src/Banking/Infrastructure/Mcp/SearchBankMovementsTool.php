<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Infrastructure\Mcp;

use Foresi\Banking\Application\MovementRefused;
use Foresi\Banking\Application\MovementRow;
use Foresi\Banking\Application\Query\MovementReads;
use Foresi\Banking\Infrastructure\Api\BankMovementJson;
use Foresi\Banking\Infrastructure\Api\BankMovementListQuery;
use Foresi\Shared\Contract\Mcp\ReadTool;
use Foresi\Shared\Contract\Mcp\ToolOutput;
use Foresi\Shared\Contract\Mcp\ToolRefusal;
use Foresi\Shared\Contract\Mcp\ToolSchema;
use Foresi\Shared\Infrastructure\Mcp\ToolArguments;

/**
 * The bank movements of the firm, narrowed and paged as GET
 * /api/v1/bank/movements does it, each as the API writes it.
 */
final readonly class SearchBankMovementsTool implements ReadTool
{
    public function __construct(private MovementReads $reads, private ToolArguments $arguments)
    {
    }

    public function name(): string
    {
        return 'foresi_search_bank_movements';
    }

    public function title(): string
    {
        return 'Search bank movements';
    }

    public function scope(): string
    {
        return 'bank:read';
    }

    public function description(): string
    {
        return 'Searches the movements on the firm\'s bank accounts, the latest recorded first. Every argument narrows the search; with none, it returns the latest movements. '
            .'state: unmatched waits for a pairing with an invoice (unmatched_reason says why, such as no_symbol); recorded is outgoing and waits for nobody; paired paid an invoice (invoices lists them); own_transfer is a transfer between accounts of the firm; owner_money is a private deposit (incoming) or withdrawal (outgoing) of the owner; possible_duplicate may count a movement twice. '
            .'markable says whether foresi_mark_bank_movement takes it. '
            .'Money is {amount_minor, currency, minor_units}: amount_minor in minor units; amounts are positive both ways, direction tells which way the money went. '
            .'When next_cursor is not null, more movements match: call again with the same arguments and next_cursor as cursor.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'state' => ToolSchema::choiceSchema(BankMovementListQuery::STATES, 'Only movements in this state.'),
                'direction' => ToolSchema::choiceSchema(BankMovementListQuery::DIRECTIONS, 'Only money that came in (incoming) or went out (outgoing).'),
                'account_id' => ToolSchema::idSchema('Only movements on this bank account of the firm.'),
                'booked_from' => ToolSchema::dateSchema('Only movements booked on this day or later.'),
                'booked_to' => ToolSchema::dateSchema('Only movements booked on this day or earlier.'),
                'q' => ['type' => 'string', 'maxLength' => 100, 'description' => 'Finds movements by counter name, message, variable symbol, counter account or amount, such as "34501,43".'],
            ] + ToolSchema::pagingSchema(),
            'additionalProperties' => false,
        ];
    }

    public function call(array $arguments): ToolOutput
    {
        $query = new BankMovementListQuery(
            ToolSchema::text($arguments, 'state'),
            ToolSchema::text($arguments, 'direction'),
            ToolSchema::text($arguments, 'account_id'),
            ToolSchema::text($arguments, 'booked_from'),
            ToolSchema::text($arguments, 'booked_to'),
            ToolSchema::text($arguments, 'q'),
            ToolSchema::limit($arguments),
            ToolSchema::text($arguments, 'cursor'),
        );
        $this->arguments->validate($query);
        try {
            $slice = $this->reads->slice($query->filter(), ToolArguments::afterId($query->cursor), $query->limit);
        } catch (MovementRefused) {
            throw ToolRefusal::forbidden('Only the owners and members of the organisation read its bank movements.');
        }

        return ToolArguments::page(array_map(static fn (MovementRow $row): array => BankMovementJson::row($row), $slice->rows), $slice->hasMore ? $slice->lastId() : null, 'bank movement', 'bank movements');
    }
}
