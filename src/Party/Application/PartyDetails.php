<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Application;

use Foresi\Party\Contract\PartyRef;
use Foresi\Party\Domain\ContactLink;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyAddress;
use Foresi\Party\Domain\PartyBankAccount;
use Foresi\Party\Domain\PartyEmail;

/**
 * What belongs to one party.
 */
interface PartyDetails
{
    /**
     * @return list<PartyAddress> the billing address first
     */
    public function addresses(PartyRef $party): array;

    public function billingAddress(PartyRef $party): ?PartyAddress;

    /**
     * @return list<PartyEmail>
     */
    public function emails(PartyRef $party): array;

    public function generalEmail(PartyRef $party): ?PartyEmail;

    /**
     * The addresses invoices go to and are copied to; the general e-mail is not one of them.
     *
     * @return list<PartyEmail>
     */
    public function invoicingEmails(PartyRef $party): array;

    /**
     * @return list<PartyBankAccount> the primary account first
     */
    public function bankAccounts(PartyRef $party): array;

    /**
     * Links where the party is the company, or the person.
     *
     * @return list<ContactLink>
     */
    public function contactLinks(PartyRef $party): array;

    /**
     * The audit entries of the party and of the addresses, e-mails, bank
     * accounts and contact links that belong to it, newest first.
     *
     * @return list<PartyHistoryEntry>
     */
    public function history(PartyRef $party): array;
}
