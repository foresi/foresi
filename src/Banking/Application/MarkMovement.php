<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Application;

use Foresi\Banking\Domain\BankMovement;
use Foresi\Banking\Domain\MovementState;
use Foresi\Banking\Domain\UnmatchedReason;
use Foresi\Identity\Contract\StaffCheck;
use Foresi\Shared\Application\ConflictRetry;
use Foresi\Shared\Application\TransactionalWork;

/**
 * A person marks a movement no invoice is paired with as the owner's money (a
 * private deposit or withdrawal) or as a transfer between accounts of the firm,
 * so it leaves the queue of movements waiting for a pairing and never pairs; and
 * takes the mark back, as Fakturoid's "Vyřešeno jinak" and QuickBooks' "Undo"
 * do. The screen and the API both come here; the audit log keeps each change.
 *
 * Taken back, the movement goes the way it went when it came in: the matcher
 * looks at it under the lock, an incoming one or one that may be a refund
 * waits unmatched with the matcher's reason, and an outgoing one nothing fits is
 * recorded only. Then the automatic pairing runs as after intake, so a movement
 * whose symbol fits one invoice pays it, as it would have.
 */
final readonly class MarkMovement
{
    public function __construct(
        private BankMovements $movements,
        private Matcher $matcher,
        private FirmPairingRules $rules,
        private PairingChoices $choices,
        private PairMovement $pairing,
        private StaffCheck $staff,
        private TransactionalWork $work,
        private ConflictRetry $retry,
    ) {
    }

    /**
     * @throws MovementRefused forbidden, not_found or not_markable; nothing is stored
     */
    public function mark(string $movementId, MovementMark $mark): BankMovement
    {
        $this->denyUnlessStaff();

        return $this->retry->run(fn (): BankMovement => $this->work->run(function () use ($movementId, $mark): BankMovement {
            $movement = $this->locked($movementId);
            if (!$movement->isMarkable()) {
                throw MovementRefused::notMarkable();
            }
            $movement->mark($mark->state());

            return $movement;
        }));
    }

    /**
     * @return string|null the payment the automatic pairing made after it, or null
     *
     * @throws MovementRefused forbidden, not_found or not_marked; nothing is stored
     */
    public function unmark(string $movementId): ?string
    {
        $this->denyUnlessStaff();
        $state = $this->retry->run(fn (): MovementState => $this->work->run(function () use ($movementId): MovementState {
            $movement = $this->locked($movementId);
            if (!$movement->state()->isMarked()) {
                throw MovementRefused::notMarked();
            }
            $decision = $this->matcher->decide($movement, $this->matcher->candidates($movement), $this->rules->get(), $this->matcher->settlementLimit($movement));
            $recordedOnly = !$movement->isIncoming() && !$decision->pairs() && [] === $this->choices->of($movement)->suggested;
            $movement->unmark($recordedOnly ? null : ($decision->reason ?? UnmatchedReason::NoInvoice));

            return $movement->state();
        }));

        return MovementState::Unmatched === $state ? $this->pairing->auto($movementId) : null;
    }

    private function locked(string $movementId): BankMovement
    {
        try {
            return $this->movements->lock($movementId);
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
