<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Banking\Integration\Country\Ui;

use Foresi\Audit\Application\AuditActor;
use Foresi\Audit\Domain\ActorKind;
use Foresi\Banking\Application\AcceptRefused;
use Foresi\Banking\Application\AcceptRejectedMessage;
use Foresi\Banking\Application\BankMessageParsers;
use Foresi\Banking\Application\BankMovements;
use Foresi\Banking\Application\GenerateAddress;
use Foresi\Banking\Application\InboundMessages;
use Foresi\Banking\Application\Ownership;
use Foresi\Banking\Application\PaymentPairing;
use Foresi\Banking\Application\PendingChanges;
use Foresi\Banking\Application\ProcessMessage;
use Foresi\Banking\Application\ReceivedStatements;
use Foresi\Banking\Application\RetryInboundMessage;
use Foresi\Banking\Contract\BankMessageParser;
use Foresi\Banking\Contract\ParseResult;
use Foresi\Banking\Domain\InboundMessage;
use Foresi\Banking\Domain\InboundStatus;
use Foresi\Banking\Integration\Ui\Navigation\BankNotices;
use Foresi\Identity\Application\MembershipDirectory;
use Foresi\Identity\Application\Organisation;
use Foresi\Identity\Application\StaffCheck;
use Foresi\Identity\Domain\Role;
use Foresi\Invoicing\Application\PaymentState;
use Foresi\Mail\Application\ReceiveOutcome;
use Foresi\Mail\Contract\InboundMail;
use Foresi\Mail\Domain\InboundChannel;
use Foresi\Party\Domain\FirmBankAccount;
use Foresi\Tests\Banking\Integration\Invoicing\Support\InvoiceInboundTestCase;
use Foresi\Tests\Banking\Support\FixedParser;
use Foresi\Tests\Banking\Support\InboundMailKit;
use Foresi\Tests\Party\Support\FirmAccounts;
use Foresi\Tests\Support\Scalars;
use Foresi\Ui\Contract\Notice\ShellNotice;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The pipeline from a stored message to recorded movements, one step at a time:
 * whose account it is, what a parser could not read, what someone decided, and
 * that processing a message again never records it twice.
 */
final class ProcessMessageTest extends InvoiceInboundTestCase
{
    private const string OTHER_IBAN = 'CZ5508000000001234567899';

    public function testAnotherAccountOfTheFirmIsAccepted(): void
    {
        // KB+ sends every notice to one address: the one of the firm's other account here.
        $invoice = $this->kbInvoice();
        $second = FirmAccounts::add($this->em, self::OTHER_IBAN);
        $this->em->flush();
        $address = self::getContainer()->get(GenerateAddress::class)->generate($second->id());
        $id = $this->received($this->notice('incoming-booked', to: $address));

        self::assertSame(InboundStatus::Processed, $this->process->process($id));

        $movements = $this->movementsOf($id);
        self::assertCount(1, $movements);
        // Booked on the account the bank named, not the one of the address.
        self::assertSame([$this->account->id(), 'paired'], [$movements[0]['firm_bank_account_id'], $movements[0]['state']]);
        self::assertSame(PaymentState::Paid, $this->stateOf($invoice));
    }

    public function testAnArchivedAccountIsRejectedAndCannotBeAccepted(): void
    {
        $id = $this->received($this->notice('incoming-booked'));
        $account = $this->em->find(FirmBankAccount::class, $this->account->id());
        self::assertInstanceOf(FirmBankAccount::class, $account);
        $account->archive(new \DateTimeImmutable('2026-11-10'));
        $this->em->flush();

        self::assertSame(InboundStatus::Rejected, $this->process->process($id));

        self::assertSame('account_mismatch', $this->messageRow($id)['failure']);
        self::assertSame([], $this->movementsOf($id));
        try {
            $this->accept()->accept($id);
            self::fail('A movement on an account that is not an active account of the firm is never recorded.');
        } catch (AcceptRefused $refused) {
            self::assertSame(AcceptRefused::ACCOUNT_MISMATCH, $refused->reason);
        }
        self::assertSame('rejected', $this->messageRow($id)['status']);
        self::assertSame([], $this->movementsOf($id));
    }

    public function testANotBookedNoticeIsIgnored(): void
    {
        $id = $this->received($this->notice('incoming-not-booked'));

        self::assertSame(InboundStatus::Ignored, $this->process->process($id));

        $row = $this->messageRow($id);
        self::assertSame(['ignored', null, 'status:Zamítnuto', 'cz.kb', 'verified'], [$row['status'], $row['failure'], $row['failure_detail'], $row['parser_id'], $row['trust']]);
        self::assertSame([], $this->movementsOf($id));
    }

    public function testAnUnknownLayoutFailsWithItsReasonAndKeepsTheRaw(): void
    {
        $raw = $this->notice('incoming-unknown-status');
        $id = $this->received($raw);

        self::assertSame(InboundStatus::Failed, $this->process->process($id));

        $row = $this->messageRow($id);
        self::assertSame(['failed', 'unknown_layout', 'cz.kb', 2, 1], [$row['status'], $row['failure'], $row['parser_id'], self::int($row['parser_version']), self::int($row['attempts'])]);
        self::assertStringContainsString('Odloženo', Scalars::text($row['failure_detail']));
        self::assertSame([], $this->movementsOf($id));
        $stored = $this->em->getConnection()->fetchAssociative('SELECT raw_key, raw_sha256 FROM mail_message WHERE id = ?', [$id]);
        self::assertIsArray($stored);
        self::assertSame($raw, self::getContainer()->get(\Foresi\Mail\Application\InboundFiles::class)->read($id, Scalars::text($stored['raw_key']), Scalars::text($stored['raw_sha256'])));
    }

    /**
     * Anyone may send mail with the Message-ID of a notice the bank is about to
     * send. Arriving first, such junk must not keep the real notice out.
     */
    public function testJunkWithTheBanksMessageIdDoesNotKeepTheRealNoticeOut(): void
    {
        $invoice = $this->kbInvoice();
        $real = $this->notice('incoming-booked');
        self::assertSame(1, preg_match('/^Message-ID: <([^>]+)>$/m', $real, $match));
        $junk = $this->received(InboundMailKit::mail($this->address, $match[1], body: "Nothing to see.\r\n"));
        self::assertSame(InboundStatus::NotBankMail, $this->process->process($junk));

        $id = $this->received($real);

        self::assertNotSame($junk, $id);
        self::assertSame(hash('sha256', $real), Scalars::text($this->em->getConnection()->fetchOne('SELECT dedup_key FROM mail_message WHERE id = ?', [$id])), 'Kept under its bytes.');
        self::assertSame(InboundStatus::Processed, $this->process->process($id));
        self::assertSame('verified', $this->messageRow($id)['trust']);
        self::assertSame(PaymentState::Paid, $this->stateOf($invoice));
        // The same real notice again is still one row.
        self::assertSame(ReceiveOutcome::Duplicate, $this->receive->receive($real, InboundChannel::Imap));
    }

    /**
     * The channel a message came by decides whose results count: the relay's
     * receiving server is trusted for the webhook, never for the bank inbox.
     */
    public function testTheChannelOfAMessageDecidesWhoseResultsCount(): void
    {
        $header = "Authentication-Results: relay.example.net; dkim=pass header.d=kb.cz; dmarc=pass header.from=kb.cz\n";
        $posted = $this->received($header.$this->notice('incoming-booked', auth: null, messageId: 'posted@kb.example.com'));
        $polled = $header.$this->notice('incoming-booked', auth: null, messageId: 'polled@kb.example.com');
        self::assertSame(ReceiveOutcome::Stored, $this->receive->receive($polled, InboundChannel::Imap));
        $polledId = Scalars::text($this->em->getConnection()->fetchOne('SELECT id FROM mail_message WHERE raw_sha256 = ?', [hash('sha256', $polled)]));

        $this->process->process($posted);
        $this->process->process($polledId);

        self::assertSame(['verified', 'dmarc'], [$this->messageRow($posted)['trust'], $this->messageRow($posted)['trust_basis']]);
        self::assertSame(['unverified', 'no-results'], [$this->messageRow($polledId)['trust'], $this->messageRow($polledId)['trust_basis']]);
    }

    /**
     * Mail judges a sender against its own From domain when no domains are named;
     * a bank parser that names none still trusts no sender, however well the mail
     * is signed for its own domain.
     */
    public function testAParserWithoutSenderDomainsTrustsNoSender(): void
    {
        $id = $this->received($this->notice('incoming-booked', 'dmarc-pass'));
        // Takes every mail, as a parser that names no sender domains would have to.
        $parsers = new BankMessageParsers([new class implements BankMessageParser {
            public function id(): string
            {
                return 'example.bank';
            }

            public function version(): int
            {
                return 1;
            }

            public function senderDomains(): array
            {
                return [];
            }

            public function supports(InboundMail $mail): bool
            {
                return true;
            }

            public function parse(InboundMail $mail): ParseResult
            {
                return FixedParser::kbMovement();
            }
        }]);

        self::assertSame(InboundStatus::Rejected, $this->processWith($parsers)->process($id));

        $row = $this->messageRow($id);
        self::assertSame(['failed', 'sender', ProcessMessage::UNTRUSTED], [$row['trust'], $row['trust_basis'], $row['failure']]);
        self::assertSame([], $this->movementsOf($id), 'nothing is recorded from an untrusted sender');
    }

    public function testRetryIsManualAndIdempotent(): void
    {
        $retry = new RetryInboundMessage($this->process);
        $failed = $this->received($this->notice('incoming-unknown-status'));
        $this->process->process($failed);

        // A failed message is read again on request.
        self::assertSame(InboundStatus::Failed, $retry->retry($failed));
        self::assertSame(2, self::int($this->messageRow($failed)['attempts']));

        $invoice = $this->kbInvoice();
        $paid = $this->received($this->notice('incoming-booked'));
        self::assertSame(InboundStatus::Processed, $retry->retry($paid));
        // Pressed again: a processed message is left as it is.
        self::assertSame(InboundStatus::Processed, $retry->retry($paid));

        self::assertCount(1, $this->movementsOf($paid));
        self::assertSame(1, self::int($this->messageRow($paid)['attempts']));
        self::assertSame(1, $this->paymentCount());
        self::assertSame(PaymentState::Paid, $this->stateOf($invoice));
    }

    public function testAcceptingARejectedNoticeRecordsItUnpaired(): void
    {
        $invoice = $this->kbInvoice();
        $id = $this->received($this->notice('incoming-booked', auth: 'aligned-dkim-fail'));
        self::assertSame(InboundStatus::Rejected, $this->process->process($id));
        $accept = $this->accept();

        self::assertSame(InboundStatus::Processed, $accept->accept($id));

        $row = $this->messageRow($id);
        self::assertSame(['processed', 'unverified', 'accepted-by-user', null], [$row['status'], $row['trust'], $row['trust_basis'], $row['failure']]);
        $movements = $this->movementsOf($id);
        self::assertCount(1, $movements);
        self::assertSame(['unmatched', 'unverified', 'unverified', 'accepted-by-user', null], [$movements[0]['state'], $movements[0]['unmatched_reason'], $movements[0]['trust'], $movements[0]['trust_basis'], $movements[0]['payment_id']]);
        self::assertSame(PaymentState::Unpaid, $this->stateOf($invoice));
        // Who recorded it, and when, stays on the message.
        $audit = $this->em->getConnection()->fetchAllAssociative('SELECT action, changes, occurred_at FROM audit_entry WHERE entity_class = ? AND entity_id = ?', [InboundMessage::class, $id]);
        self::assertCount(1, $audit);
        self::assertSame('updated', $audit[0]['action']);
        self::assertSame(['status' => ['rejected', 'processed'], 'trust_basis' => ['dkim-fail', 'accepted-by-user']], json_decode(Scalars::text($audit[0]['changes']), true));
        self::assertNotNull($audit[0]['occurred_at']);

        $this->expectExceptionObject(new AcceptRefused(AcceptRefused::NOT_REJECTED));
        $accept->accept($id);
    }

    public function testOnlyTheOwnerRecordsAMessageAnyway(): void
    {
        $id = $this->received($this->notice('incoming-booked', auth: 'aligned-dkim-fail'));
        self::assertSame(InboundStatus::Rejected, $this->process->process($id));

        try {
            $this->accept(owner: false)->accept($id);
            self::fail('A member does not record a forged-looking message.');
        } catch (AcceptRefused $refused) {
            self::assertSame(AcceptRefused::NOT_OWNER, $refused->reason);
        }
        self::assertSame('rejected', $this->messageRow($id)['status']);
        self::assertCount(0, $this->movementsOf($id));
    }

    public function testAMessageThatIsNotRejectedCannotBeAccepted(): void
    {
        $id = $this->received($this->notice('incoming-unknown-status'));
        $this->process->process($id);

        try {
            $this->accept()->accept($id);
            self::fail('Only a rejected message is recorded anyway.');
        } catch (AcceptRefused $refused) {
            self::assertSame(AcceptRefused::NOT_REJECTED, $refused->reason);
        }
        self::assertSame('failed', $this->messageRow($id)['status']);
    }

    public function testProcessingTheSameMessageTwiceMakesOneMovement(): void
    {
        $this->kbInvoice();
        $id = $this->received($this->notice('incoming-booked'));

        self::assertSame(InboundStatus::Processed, $this->process->process($id));
        self::assertSame(InboundStatus::Processed, $this->process->process($id));

        self::assertCount(1, $this->movementsOf($id));
        self::assertSame(1, $this->paymentCount());
        self::assertSame(1, self::int($this->messageRow($id)['attempts']));
    }

    public function testATamperedRawFileFails(): void
    {
        $this->kbInvoice();
        $id = $this->received($this->notice('incoming-booked'));
        $key = Scalars::text($this->em->getConnection()->fetchOne('SELECT raw_key FROM mail_message WHERE id = ?', [$id]));
        $path = Scalars::text(self::getContainer()->getParameter('app.inbound_mail_dir')).'/'.$key;
        file_put_contents($path, str_replace('150,00 CZK', '950,00 CZK', (string) file_get_contents($path)));

        self::assertSame(InboundStatus::Failed, $this->process->process($id));

        $row = $this->messageRow($id);
        self::assertSame(['failed', 'raw_changed', null], [$row['status'], $row['failure'], $row['parser_id']]);
        self::assertSame([], $this->movementsOf($id));
        self::assertSame(0, $this->paymentCount());
    }

    public function testAStoredFileThatIsNoMailFailsAsUnreadable(): void
    {
        $this->kbInvoice();
        $id = $this->received($this->notice('incoming-booked'));
        $connection = $this->em->getConnection();
        $key = Scalars::text($connection->fetchOne('SELECT raw_key FROM mail_message WHERE id = ?', [$id]));
        $bytes = "this is not a mail\r\n";
        file_put_contents(Scalars::text(self::getContainer()->getParameter('app.inbound_mail_dir')).'/'.$key, $bytes);
        $connection->executeStatement('UPDATE mail_message SET raw_sha256 = ? WHERE id = ?', [hash('sha256', $bytes), $id]);

        self::assertSame(InboundStatus::Failed, $this->process->process($id));

        $row = $this->messageRow($id);
        self::assertSame(['failed', 'unreadable', null], [$row['status'], $row['failure'], $row['parser_id']]);
        self::assertSame('The stored message is not a mail.', $row['failure_detail']);
        self::assertSame([], $this->movementsOf($id));
    }

    public function testAnUnexpectedErrorUndoesTheRunAndCountsTheAttempt(): void
    {
        $this->kbInvoice();
        $id = $this->received($this->notice('incoming-booked'));
        $broken = new class implements PendingChanges {
            public function store(): void
            {
                throw new \RuntimeException('The database went away.');
            }
        };

        try {
            $this->processWith(pending: $broken)->process($id);
            self::fail('The error reaches the queue, which tries again.');
        } catch (\RuntimeException $failure) {
            self::assertSame('The database went away.', $failure->getMessage());
        }

        // Given back as it was, with the attempt counted, and nothing recorded.
        $row = $this->messageRow($id);
        self::assertSame(['received', 1, null], [$row['status'], self::int($row['attempts']), $row['processed_at']]);
        self::assertSame([], $this->movementsOf($id));
        self::assertSame(InboundStatus::Processed, $this->process->process($id));
        self::assertCount(1, $this->movementsOf($id));
    }

    public function testNoticesAppearForFailuresAndUnmatched(): void
    {
        $before = $this->notices(staff: true);
        self::assertSame([], $before);

        $this->process->process($this->received($this->notice('incoming-unknown-status')));
        $this->process->process($this->received($this->notice('incoming-booked', auth: 'aligned-dkim-fail', messageId: 'forged@kb.example.com')));
        // No invoice has its symbol: recorded and unmatched.
        $this->process->process($this->received($this->notice('incoming-booked')));

        $notices = $this->notices(staff: true);
        self::assertSame([
            ['error', '2 bank e-mails could not be processed. Check them and try again.', '/bank?view=messages'],
            ['info', 'An incoming payment is not paired with an invoice.', '/bank?view=unmatched'],
        ], array_map(static fn (ShellNotice $notice): array => [$notice->tone, $notice->text, $notice->href], $notices));
        self::assertSame([], $this->notices(staff: false));
        // The real routes lead to the bank screen.
        self::assertSame(['/bank?view=messages', '/bank?view=unmatched'], array_map(static fn (ShellNotice $notice): string => $notice->href, iterator_to_array($this->bankNotices(true, self::getContainer()->get(UrlGeneratorInterface::class))->notices(), false)));
    }

    private function accept(bool $owner = true): AcceptRejectedMessage
    {
        $ownership = new readonly class($owner) implements Ownership {
            public function __construct(private bool $owner)
            {
            }

            public function isOwner(): bool
            {
                return $this->owner;
            }
        };

        return new AcceptRejectedMessage(self::getContainer()->get(InboundMessages::class), $this->process, $ownership);
    }

    /**
     * @return list<ShellNotice>
     */
    private function notices(bool $staff): array
    {
        $urls = new class implements UrlGeneratorInterface {
            /**
             * @param array<mixed> $parameters
             */
            public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
            {
                return '/bank?'.http_build_query($parameters);
            }

            public function setContext(RequestContext $context): void
            {
            }

            public function getContext(): RequestContext
            {
                return new RequestContext();
            }
        };

        return iterator_to_array($this->bankNotices($staff, $urls)->notices(), false);
    }

    private function bankNotices(bool $staff, UrlGeneratorInterface $urls): BankNotices
    {
        $container = self::getContainer();
        $memberships = new readonly class($staff) implements MembershipDirectory {
            public function __construct(private bool $staff)
            {
            }

            public function roleOf(string $userId): Role
            {
                return $this->staff ? Role::Member : Role::Guest;
            }

            public function organisationOf(string $userId): Organisation
            {
                return new Organisation('Example Firm', $this->staff ? Role::Member : Role::Guest);
            }
        };
        $actor = new class implements AuditActor {
            public function userId(): string
            {
                return '01963c5e-0000-7000-8000-0000000000aa';
            }

            public function kind(): ActorKind
            {
                return ActorKind::User;
            }
        };
        $translator = $container->get(TranslatorInterface::class);
        $translator->setLocale('en');

        return new BankNotices($container->get(InboundMessages::class), $container->get(BankMovements::class), new StaffCheck($memberships, $actor), $urls, $translator, new RequestStack(), $container->get(ClockInterface::class), $container->get(ReceivedStatements::class), $container->get(PaymentPairing::class));
    }
}
