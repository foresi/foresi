<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Application\Query;

use Foresi\Banking\Application\BankMovements;
use Foresi\Banking\Application\MovementRefused;
use Foresi\Banking\Application\MovementRow;
use Foresi\Banking\Application\UnknownBankMovement;
use Foresi\Identity\Contract\StaffCheck;

/**
 * The bank movements as the API and MCP read them: for the owners and the
 * members of the organisation, as the bank screen is.
 */
final readonly class MovementReads
{
    public function __construct(private BankMovements $movements, private StaffCheck $staff)
    {
    }

    /**
     * @param string|null $afterId the id of the last movement of the slice before
     *
     * @throws MovementRefused forbidden
     */
    public function slice(MovementSliceFilter $filter, ?string $afterId, int $limit): MovementSlice
    {
        $this->denyUnlessStaff();
        $rows = $this->movements->slice($filter, $afterId, $limit + 1);

        return new MovementSlice(\array_slice($rows, 0, $limit), \count($rows) > $limit);
    }

    /**
     * @throws MovementRefused forbidden or not_found
     */
    public function row(string $movementId): MovementRow
    {
        $this->denyUnlessStaff();
        try {
            return $this->movements->row($movementId);
        } catch (UnknownBankMovement) {
            throw MovementRefused::notFound();
        }
    }

    private function denyUnlessStaff(): void
    {
        if (!$this->staff->isStaff()) {
            throw MovementRefused::forbidden();
        }
    }
}
