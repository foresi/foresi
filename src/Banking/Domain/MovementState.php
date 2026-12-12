<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Domain;

/**
 * Where a bank movement stands. Only an unmatched movement waits for a pairing;
 * the others are done with, or never pair. A person marks an unmatched or a
 * recorded one as an own transfer or as the owner's money, and takes the mark
 * back (MarkMovement).
 */
enum MovementState: string
{
    /** Outgoing, recorded before refunds paired by themselves: paired only by hand. */
    case Recorded = 'recorded';
    /** Not paired, incoming or outgoing; the reason says why. */
    case Unmatched = 'unmatched';
    /** A payment of an invoice came from it. */
    case Paired = 'paired';
    /** Money from another account of the same firm: no customer paid anything. */
    case OwnTransfer = 'own_transfer';
    /**
     * Money of the owner, marked so by a person: incoming from their private
     * account (a private deposit), outgoing to it (a private withdrawal). No
     * customer paid anything, and no invoice is refunded.
     */
    case OwnerMoney = 'owner_money';
    /** The same movement came already in another message. */
    case PossibleDuplicate = 'possible_duplicate';

    /**
     * Whether a person marked it so, or intake found it an own transfer: no
     * invoice is paired with it, and the mark can be taken back.
     */
    public function isMarked(): bool
    {
        return self::OwnTransfer === $this || self::OwnerMoney === $this;
    }
}
