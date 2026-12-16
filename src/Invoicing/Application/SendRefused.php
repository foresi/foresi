<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application;

/**
 * A send was not queued, and nothing of it was stored. The reason is one of the
 * constants, a stable name the screen translates.
 */
final class SendRefused extends \RuntimeException
{
    public const string TRASHED = 'trashed';
    public const string NO_SERVER = 'no_server';
    public const string NO_RECIPIENT = 'no_recipient';
    public const string BAD_ADDRESS = 'bad_address';
    public const string TOO_MANY_RECIPIENTS = 'too_many_recipients';
    public const string BAD_SUBJECT = 'bad_subject';
    public const string BAD_BODY = 'bad_body';
    public const string LOCAL_LINK_BASE = 'local_link_base';
    public const string INSECURE_LINK_BASE = 'insecure_link_base';
    public const string RATE_LIMITED = 'rate_limited';
    public const string UNDRAWABLE = 'undrawable';
    /** Another send took this reminder step of the invoice first. */
    public const string REMINDER_TAKEN = 'reminder_taken';
    /** An address is not one of the customer's contact, which a send of the API asks for. */
    public const string NOT_OF_CONTACT = 'recipient_not_of_contact';
    /** A send of the invoice went out or waits to, and the request asked to be the first. */
    public const string ALREADY_SENT = 'already_sent';
    /** The customer's contact is restricted on a person's erasure request (GDPR Art. 18): the firm sends it no mail. */
    public const string CONTACT_RESTRICTED = 'contact_restricted';

    /**
     * @param list<string> $details what the reason is about, such as the address or the unknown tokens
     */
    public function __construct(public readonly string $reason, public readonly array $details = [])
    {
        parent::__construct(\sprintf('The send was refused: %s.', $reason));
    }
}
