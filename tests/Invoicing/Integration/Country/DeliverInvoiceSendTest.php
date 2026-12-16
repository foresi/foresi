<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Invoicing\Integration\Country;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Foresi\Invoicing\Application\InvoiceBalances;
use Foresi\Invoicing\Application\InvoiceSendQueue;
use Foresi\Invoicing\Application\MailAttachment;
use Foresi\Invoicing\Application\MailMessage;
use Foresi\Invoicing\Application\MailRefused;
use Foresi\Invoicing\Application\RequeueStuckSends;
use Foresi\Invoicing\Application\UnknownInvoice;
use Foresi\Invoicing\Contract\DocumentLanguage;
use Foresi\Invoicing\Contract\InvoicingDefaults;
use Foresi\Invoicing\Contract\PartyInvoicingDefaults;
use Foresi\Invoicing\Contract\PaymentMethod;
use Foresi\Invoicing\Domain\FirmReminders;
use Foresi\Invoicing\Domain\Invoice;
use Foresi\Invoicing\Domain\InvoiceSend;
use Foresi\Invoicing\Domain\LinkAudience;
use Foresi\Invoicing\Domain\SendPurpose;
use Foresi\Invoicing\Infrastructure\Doctrine\PaymentBalances;
use Foresi\Invoicing\Infrastructure\Mail\SymfonyMailGateway;
use Foresi\Invoicing\Infrastructure\Messenger\MarkSendFailed;
use Foresi\Invoicing\Infrastructure\Messenger\SendLeaseHeld;
use Foresi\Party\Domain\PartyEmail;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Id;
use Foresi\Tests\Invoicing\Application\SendingTestCase;
use Foresi\Tests\Invoicing\Infrastructure\Support\SettledBalances;
use Foresi\Tests\Support\Mail\RecordingMailGateway;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

final class DeliverInvoiceSendTest extends SendingTestCase
{
    public function testDeliveryMarksSentAndDeliveredInOneStep(): void
    {
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice);
        self::mockTime('2026-11-03 10:01:00');

        $this->worker->run();
        $this->em->clear();

        $row = $this->row($send->id());
        self::assertSame('sent', $row['status']);
        self::assertSame('2026-11-03 10:01:00', self::moment($row, 'sent_at'));
        self::assertSame('<'.$send->id().'@example.com>', $row['message_id']);
        self::assertNull($row['claimed_at']);
        self::assertSame('2026-11-03 10:01:00', self::moment($this->invoiceRow($invoice), 'delivered_at'));
        self::assertCount(1, $this->gateway->messages());
    }

    public function testTheMailContainsTheLinkOnceAndNoOtherHeaders(): void
    {
        $this->contactEmail('office@example.com');
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice, ['cc' => ['accounts@example.com']]);

        $this->worker->run();

        $message = $this->onlyMessage();
        $link = $this->linkOf($send->id());
        self::assertSame(1, substr_count($message->text, $link));
        self::assertStringNotContainsString('{link}', $message->text);
        self::assertSame(['billing@example.com'], $message->to);
        self::assertSame(['accounts@example.com'], $message->cc);
        self::assertSame('office@example.com', $message->replyTo);
        self::assertSame('invoices@example.com', $message->from);
        self::assertSame('Example Firm', $message->fromName);

        $raw = new SymfonyMailGateway(self::getContainer()->get(\Foresi\Invoicing\Contract\MailSecrets::class), self::getContainer()->get(\Foresi\Invoicing\Application\MailHostPolicy::class))->email($message)->toString();
        [$head] = explode("\r\n\r\n", $raw, 2);
        $lines = preg_split('/\r\n(?![ \t])/', $head);
        self::assertIsArray($lines);
        $names = array_map(static fn (string $line): string => strtolower(explode(':', $line, 2)[0]), $lines);
        self::assertCount(1, array_keys($names, 'to', true));
        self::assertCount(1, array_keys($names, 'cc', true));
        self::assertNotContains('bcc', $names);
        self::assertEqualsCanonicalizing(['from', 'reply-to', 'to', 'cc', 'subject', 'message-id', 'mime-version', 'date', 'content-type'], array_values(array_filter($names, static fn (string $name): bool => '' !== $name)));
    }

    public function testABodyWithoutLinkGetsItAppended(): void
    {
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice, ['body' => 'Dear customer, here is invoice 20260001.']);

        $this->worker->run();

        $message = $this->onlyMessage();
        $link = $this->linkOf($send->id());
        self::assertSame("Dear customer, here is invoice 20260001.\n\n".$link, $message->text);
        self::assertSame(1, substr_count($message->html, 'href="'.$link.'"'));
    }

    public function testWithoutTheScreensThePdfGoesAttachedAndTheLinkNamesIt(): void
    {
        $this->withoutScreens();
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice, ['body' => "Dear customer,\nthe invoice: {link}\n\n[Open the invoice]({link})"]);

        $this->worker->run();

        $message = $this->onlyMessage();
        $name = MailAttachment::documentFileName($send->documentNumber());
        self::assertCount(1, $message->attachments);
        self::assertSame($name, $message->attachments[0]->name);
        self::assertSame('application/pdf', $message->attachments[0]->contentType);
        self::assertStringStartsWith('%PDF', $message->attachments[0]->bytes);
        self::assertSame($send->pdfSha256(), hash('sha256', $message->attachments[0]->bytes));
        self::assertSame("Dear customer,\nthe invoice: {$name} (v příloze)\n\nOpen the invoice", $message->text);
        self::assertStringNotContainsString('href=', $message->html);
        self::assertStringContainsString('Open the invoice', $message->html);
        self::assertSame('sent', $this->row($send->id())['status']);

        $raw = new SymfonyMailGateway(self::getContainer()->get(\Foresi\Invoicing\Contract\MailSecrets::class), self::getContainer()->get(\Foresi\Invoicing\Application\MailHostPolicy::class))->email($message)->toString();
        self::assertStringContainsString('filename='.$name, $raw);
    }

    public function testWithoutTheScreensABodyWithoutTheLinkGetsNothingAppended(): void
    {
        $this->withoutScreens();
        $invoice = $this->issue->issue($this->input());
        $this->sent($invoice, ['body' => 'Dear customer, here is invoice 20260001.']);

        $this->worker->run();

        $message = $this->onlyMessage();
        self::assertSame('Dear customer, here is invoice 20260001.', $message->text);
        self::assertCount(1, $message->attachments);
    }

    public function testWithoutTheScreensTheCopyCarriesThePdfToo(): void
    {
        $this->withoutScreens();
        $this->contactEmail('office@example.com');
        $invoice = $this->issue->issue($this->input());
        $this->sent($invoice, ['copyToMe' => true]);

        $this->worker->run();

        $messages = $this->gateway->messages();
        self::assertCount(2, $messages);
        self::assertSame(['office@example.com'], $messages[1]->to);
        self::assertEquals($messages[0]->attachments, $messages[1]->attachments);
    }

    public function testWithoutTheScreensAPdfThatCannotBeReadFailsTheSend(): void
    {
        $this->withoutScreens();
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice);
        file_put_contents($this->sentDocumentsDir().'/'.$send->pdfKey(), 'changed');

        $failure = $this->deliveryFailure();

        self::assertInstanceOf(UnrecoverableMessageHandlingException::class, $failure);
        self::assertSame('failed', $this->row($send->id())['status']);
        self::assertSame([], $this->gateway->messages());
    }

    public function testMarkupInBodyIsEscapedInHtml(): void
    {
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice, ['body' => "<script>alert(1)</script> & <b>bold</b>\n\n{link}"]);

        $this->worker->run();

        $message = $this->onlyMessage();
        self::assertStringNotContainsString('<script>', $message->html);
        self::assertStringNotContainsString('<b>', $message->html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; &amp; &lt;b&gt;bold&lt;/b&gt;', $message->html);
        self::assertStringContainsString('<a href="'.$this->linkOf($send->id()).'" rel="noopener noreferrer nofollow">', $message->html);
        self::assertStringContainsString('<script>alert(1)</script>', $message->text);
    }

    public function testTheBodyIsSentAsMarkdown(): void
    {
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice, ['body' => "Pay **by Friday**:\n\n- online\n\n[Open the invoice]({link})"]);

        $this->worker->run();

        $message = $this->onlyMessage();
        self::assertStringContainsString('<strong>by Friday</strong>', $message->html);
        self::assertStringContainsString("<ul>\n<li>online</li>\n</ul>", $message->html);
        self::assertStringContainsString('<a href="'.$this->linkOf($send->id()).'" rel="noopener noreferrer nofollow">Open the invoice</a>', $message->html);
        self::assertStringContainsString('[Open the invoice]('.$this->linkOf($send->id()).')', $message->text);
    }

    public function testATemporaryFailureRecordsTheAttemptAndRethrows(): void
    {
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice);
        $this->gateway->failNext(1, false);
        self::mockTime('2026-11-03 10:02:00');

        $failure = $this->deliveryFailure();

        self::assertNotInstanceOf(UnrecoverableMessageHandlingException::class, $failure);
        $row = $this->row($send->id());
        self::assertSame('queued', $row['status']);
        self::assertSame(1, self::integer($row, 'attempts'));
        self::assertSame('2026-11-03 10:02:00', self::moment($row, 'last_attempt_at'));
        self::assertSame('SMTP 451: the mail server asks to try again later.', $row['last_error']);
        self::assertNull($row['claimed_at']);
        self::assertNull($this->invoiceRow($invoice)['delivered_at']);
    }

    public function testASettingsProblemIsRecordedAsOne(): void
    {
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice);
        $this->gateway->failNext(1, true, true);

        $failure = $this->deliveryFailure();

        self::assertInstanceOf(UnrecoverableMessageHandlingException::class, $failure);
        $row = $this->row($send->id());
        self::assertSame('failed', $row['status']);
        self::assertSame('SMTP 535: the mail server refused the login.', $row['last_error']);
        self::assertTrue(self::flag($row, 'settings_problem'));
    }

    public function testAPermanentFailureFailsWithoutRetry(): void
    {
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice);
        $this->gateway->failNext(1, true);

        $failure = $this->deliveryFailure();

        self::assertInstanceOf(UnrecoverableMessageHandlingException::class, $failure);
        $row = $this->row($send->id());
        self::assertSame('failed', $row['status']);
        self::assertSame(1, self::integer($row, 'attempts'));
        self::assertSame('SMTP 550: the mail server refused the message.', $row['last_error']);
        self::assertFalse(self::flag($row, 'settings_problem'));
        self::assertNotNull($row['failed_at']);
        self::assertNull($this->invoiceRow($invoice)['delivered_at']);
    }

    public function testRetriesRunOutIntoVisibleFailure(): void
    {
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice);
        $this->gateway->failNext(MarkSendFailed::ATTEMPTS, false);
        $failure = $this->deliveryFailure();
        self::assertSame('queued', $this->row($send->id())['status']);

        // The worker's own listener puts the first failure back on the queue.
        $this->events()->dispatch(new WorkerMessageFailedEvent($this->worker->last(), 'mail', $failure));
        self::assertSame('queued', $this->row($send->id())['status'], 'a retry is still to come');

        // The five retries fail too, and then the queue gives up.
        for ($retry = 1; $retry < MarkSendFailed::ATTEMPTS; ++$retry) {
            $failure = $this->deliveryFailure(redeliver: true);
        }
        self::assertSame(MarkSendFailed::ATTEMPTS, self::integer($this->row($send->id()), 'attempts'));
        self::mockTime('2026-11-03 15:00:00');
        $this->events()->dispatch(new WorkerMessageFailedEvent($this->worker->last()->with(new RedeliveryStamp(5)), 'mail', $failure));

        $row = $this->row($send->id());
        self::assertSame('failed', $row['status']);
        self::assertSame('2026-11-03 15:00:00', self::moment($row, 'failed_at'));
        self::assertSame('SMTP 451: the mail server asks to try again later.', $row['last_error']);
        self::assertNull($this->invoiceRow($invoice)['delivered_at']);
        self::assertSame([], $this->gateway->messages());
    }

    public function testTheTriesOfTheSendDecideNotTheMessageThatRunsOutFirst(): void
    {
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice);
        $this->gateway->failNext(1, false);
        $failure = $this->deliveryFailure();

        // A second message for the same send, from the job during a backlog, runs out of retries first.
        $this->events()->dispatch(new WorkerMessageFailedEvent($this->worker->last()->with(new RedeliveryStamp(5)), 'mail', $failure));

        $row = $this->row($send->id());
        self::assertSame('queued', $row['status'], 'one try of six: the other message still retries');
        self::assertSame(1, self::integer($row, 'attempts'));
        self::assertNull($row['failed_at']);
    }

    public function testASendWhoseRetriesEndedWithTriesLeftIsHandedBack(): void
    {
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice);
        $this->gateway->failNext(1, false);
        $this->deliveryFailure();
        $this->mailQueue->reset();
        $job = self::getContainer()->get(RequeueStuckSends::class);

        // The longest wait between two retries is 256 minutes: until then a retry may still come.
        self::mockTime('2026-11-03 14:00:00');
        $job->run(null);
        self::assertSame([], [...$this->mailQueue->getSent()]);

        // Past it, no message comes back to the send: the job hands it back.
        self::mockTime('2026-11-03 16:30:00');
        $job->run(null);
        self::assertCount(1, [...$this->mailQueue->getSent()]);
        $this->worker->run();
        self::assertSame('sent', $this->row($send->id())['status']);
    }

    public function testRedeliveryOfASentRowSendsNothing(): void
    {
        $invoice = $this->issue->issue($this->input());
        $this->sent($invoice);
        $this->worker->run();

        $this->worker->redeliver($this->worker->last());

        self::assertCount(1, $this->gateway->messages());
    }

    public function testADeliveryUnderWayIsNotStartedTwice(): void
    {
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice);
        $this->connection->executeStatement('UPDATE invoice_send SET claimed_at = ? WHERE id = ?', ['2026-11-03 09:58:00', $send->id()]);

        $this->worker->run(1);
        self::assertSame([], $this->gateway->attempts(), 'another worker has it');
        $waiting = $this->onlyWaiting(1);
        self::assertSame(185_000, $waiting->last(DelayStamp::class)?->getDelay(), 'back when the lease of 09:58 ends, and a little after');
        self::assertNull($waiting->last(RedeliveryStamp::class), 'waiting uses no retry');
        self::assertSame('queued', $this->row($send->id())['status']);

        // A retry that has to wait keeps the count it had.
        $this->mailQueue->reset();
        $this->worker->redeliver($this->worker->last()->with(new RedeliveryStamp(2)));
        $waiting = $this->onlyWaiting();
        self::assertSame([2], array_map(static fn (RedeliveryStamp $stamp): int => $stamp->getRetryCount(), $waiting->all(RedeliveryStamp::class)));
        self::assertNull($waiting->last(ReceivedStamp::class));

        // When it is due, the claim is older than the lease: its worker died.
        self::mockTime('2026-11-03 10:04:00');
        self::assertSame(1, $this->worker->run());
        self::assertCount(1, $this->gateway->messages());
        self::assertSame('sent', $this->row($send->id())['status']);
    }

    public function testACancelledRowSendsNothing(): void
    {
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice);
        $this->trash->trash($invoice->id(), 'Wrong customer');

        $this->worker->run();

        self::assertSame([], $this->gateway->attempts());
        self::assertSame('cancelled', $this->row($send->id())['status']);
    }

    public function testTheRetryKeepsTheSameMessageId(): void
    {
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice);
        $this->gateway->failNext(1, false);
        $this->deliveryFailure();

        $this->worker->redeliver($this->worker->last());

        $attempts = $this->gateway->attempts();
        self::assertCount(2, $attempts);
        self::assertSame('<'.$send->id().'@example.com>', $attempts[0]->messageId);
        self::assertSame($attempts[0]->messageId, $attempts[1]->messageId);
        self::assertSame($attempts[0]->text, $attempts[1]->text);
        self::assertSame('sent', $this->row($send->id())['status']);
        self::assertSame(1, self::integer($this->row($send->id()), 'attempts'));
    }

    public function testCopyGoesSeparatelyWithItsOwnTokenAndItsFailureKeepsTheSend(): void
    {
        $this->contactEmail('office@example.com');
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice, ['copyToMe' => true, 'cc' => ['accounts@example.com']]);
        self::assertSame('office@example.com', $this->row($send->id())['copy_to']);

        $this->worker->run();

        $messages = $this->gateway->messages();
        self::assertCount(2, $messages);
        [$customer, $copy] = $messages;
        self::assertSame(['office@example.com'], $copy->to);
        self::assertSame([], $copy->cc);
        self::assertSame($customer->subject, $copy->subject);
        self::assertStringContainsString($this->linkOf($send->id(), LinkAudience::Copy), $copy->text);
        self::assertStringNotContainsString($this->linkOf($send->id()), $copy->text);
        self::assertSame('<'.$send->id().'.copy@example.com>', $copy->messageId);
        $row = $this->row($send->id());
        self::assertNotNull($row['copy_sent_at']);
        self::assertNull($row['copy_error']);

        // A redelivery owes nothing.
        $this->worker->redeliver($this->worker->last());
        self::assertCount(2, $this->gateway->messages());

        $this->contactEmail(RecordingMailGateway::REFUSING_RECIPIENT);
        $second = $this->sent($invoice, ['copyToMe' => true]);
        $this->worker->run();
        $row = $this->row($second->id());
        self::assertSame('sent', $row['status']);
        self::assertNull($row['copy_sent_at']);
        self::assertSame('SMTP 550: the mail server refused the message.', $row['copy_error']);
        self::assertNull($row['claimed_at']);
    }

    public function testASendWhoseLinkNoLongerMatchesFailsWithoutMailing(): void
    {
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice);
        // Queued under another application secret: the link derived now would lead nowhere.
        $this->connection->executeStatement('UPDATE invoice_send SET token_hash = ? WHERE id = ?', [hash('sha256', 'an older secret'), $send->id()]);

        $failure = $this->deliveryFailure();

        self::assertInstanceOf(UnrecoverableMessageHandlingException::class, $failure);
        self::assertSame([], $this->gateway->attempts());
        $row = $this->row($send->id());
        self::assertSame('failed', $row['status']);
        self::assertSame(MailRefused::LINK_CHANGED, $row['last_error_code']);
        self::assertNull($this->invoiceRow($invoice)['delivered_at']);
    }

    public function testACopyWhoseLinkNoLongerMatchesIsNotMailed(): void
    {
        $this->contactEmail('office@example.com');
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice, ['copyToMe' => true]);
        $this->connection->executeStatement('UPDATE invoice_send SET copy_token_hash = ? WHERE id = ?', [hash('sha256', 'an older secret'), $send->id()]);

        $this->worker->run();

        self::assertCount(1, $this->gateway->attempts(), 'the customer only');
        $row = $this->row($send->id());
        self::assertSame('sent', $row['status']);
        self::assertNull($row['copy_sent_at']);
        self::assertSame(MailRefused::LINK_CHANGED, $row['copy_error_code']);
        self::assertNull($row['claimed_at']);
    }

    public function testTrashDuringDeliveryLeavesTheInvoiceTrashed(): void
    {
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice);
        RecordingMailGateway::whileSending(function () use ($invoice): void {
            $this->trash->trash($invoice->id(), 'Wrong customer');
        });

        $this->worker->run();
        $this->em->clear();

        $row = $this->row($send->id());
        self::assertSame('sent', $row['status'], 'the server took it: that is what happened');
        self::assertNotNull($row['revoked_at']);
        $stored = $this->invoiceRow($invoice);
        self::assertNotNull($stored['deleted_at']);
        self::assertNull($stored['delivered_at']);
        self::assertCount(1, $this->gateway->messages());
    }

    public function testAnAcceptedMailWhoseRecordFailedIsFinishedNotSentAgain(): void
    {
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice);
        $this->gateway->failNext(1, false);
        $this->deliveryFailure();
        // While the server takes the mail, the invoice drops out of reach, so marking it delivered fails.
        $this->hideWhileSending('invoice', $invoice->id());

        self::mockTime('2026-11-03 10:05:00');
        $failure = $this->deliveryFailure(redeliver: true);
        $this->showAgain('invoice');

        self::assertNotInstanceOf(SendLeaseHeld::class, $failure);
        $row = $this->row($send->id());
        self::assertSame(['sent', '2026-11-03 10:05:00'], [$row['status'], self::moment($row, 'claimed_at')], 'accepted, and still claimed for the rest');
        self::assertNull($this->invoiceRow($invoice)['delivered_at']);
        self::assertCount(1, $this->gateway->messages());

        // The queue's retry a minute later waits for the lease; the next one finishes the bookkeeping.
        self::mockTime('2026-11-03 10:06:00');
        $this->mailQueue->reset();
        $this->worker->redeliver($this->worker->last());
        self::assertSame(245_000, $this->onlyWaiting()->last(DelayStamp::class)?->getDelay());
        self::mockTime('2026-11-03 10:10:05');
        $this->worker->redeliver($this->worker->last());

        $row = $this->row($send->id());
        self::assertSame('sent', $row['status']);
        self::assertNull($row['claimed_at']);
        self::assertSame('2026-11-03 10:05:00', self::moment($this->invoiceRow($invoice), 'delivered_at'), 'delivered when the server took it');
        self::assertCount(1, $this->gateway->messages(), 'the customer got it once');
    }

    public function testRetriesRunningOutAfterAcceptanceNeitherFailNorStrandTheSend(): void
    {
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice);
        $this->hideWhileSending('invoice', $invoice->id());
        $failure = $this->deliveryFailure();
        $this->showAgain('invoice');

        // The queue gives up.
        self::mockTime('2026-11-03 15:00:00');
        $this->events()->dispatch(new WorkerMessageFailedEvent($this->worker->last()->with(new RedeliveryStamp(5)), 'mail', $failure));
        self::assertSame('sent', $this->row($send->id())['status'], 'an accepted mail never fails');

        // The job hands it back once; delivery finishes the bookkeeping without mailing.
        $this->mailQueue->reset();
        self::getContainer()->get(RequeueStuckSends::class)->run(null);
        self::getContainer()->get(RequeueStuckSends::class)->run(null);
        self::assertCount(1, [...$this->mailQueue->getSent()], 'not twice in a row');
        $this->worker->run();

        self::assertNull($this->row($send->id())['claimed_at']);
        self::assertNotNull($this->invoiceRow($invoice)['delivered_at']);
        self::assertCount(1, $this->gateway->messages());
    }

    public function testACopyWhoseRecordFailedIsNeverSentTwice(): void
    {
        $this->contactEmail('office@example.com');
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice, ['copyToMe' => true]);
        // The customer's mail goes through; while the copy goes, the send drops out of reach.
        RecordingMailGateway::whileSending(function () use ($send): void {
            RecordingMailGateway::whileSending(function () use ($send): void {
                $this->hideWhileSending('invoice_send', $send->id());
            });
        });

        $this->deliveryFailure();
        $this->showAgain('invoice_send');
        self::mockTime('2026-11-03 10:06:00');
        $this->worker->redeliver($this->worker->last());

        self::assertCount(2, $this->gateway->attempts(), 'the customer once, the copy once');
        $row = $this->row($send->id());
        self::assertSame('sent', $row['status']);
        self::assertNull($row['copy_sent_at']);
        self::assertSame('The copy was handed to the mail server, but its answer was not recorded.', $row['copy_error']);
        self::assertNull($row['claimed_at']);
        self::assertNotNull($this->invoiceRow($invoice)['delivered_at']);
    }

    public function testAWorkerThatDiedHoldingTheClaimIsHandedBack(): void
    {
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice);
        $this->gateway->failNext(1, false);
        $this->deliveryFailure();
        // A later try claimed it at 10:20 and its worker died; its retries are gone with it.
        $this->connection->executeStatement('UPDATE invoice_send SET claimed_at = ? WHERE id = ?', ['2026-11-03 10:20:00', $send->id()]);
        $this->mailQueue->reset();
        $job = self::getContainer()->get(RequeueStuckSends::class);

        self::mockTime('2026-11-03 10:30:00');
        $job->run(null);
        self::assertSame([], [...$this->mailQueue->getSent()], 'a worker may still come back within the lease');

        self::mockTime('2026-11-03 10:36:00');
        $job->run(null);
        self::assertCount(1, [...$this->mailQueue->getSent()]);
        self::mockTime('2026-11-03 10:41:00');
        $job->run(null);
        self::assertCount(1, [...$this->mailQueue->getSent()], 'queued again at most once in fifteen minutes');

        $this->worker->run();
        self::assertSame('sent', $this->row($send->id())['status']);
        self::assertCount(1, $this->gateway->messages());
    }

    public function testASendInItsRetriesIsNotHandedBack(): void
    {
        $invoice = $this->issue->issue($this->input());
        $this->sent($invoice);
        $this->gateway->failNext(1, false);
        $this->deliveryFailure();
        $this->mailQueue->reset();

        // Its retry waits up to four hours in the queue already.
        self::mockTime('2026-11-03 12:00:00');
        self::getContainer()->get(RequeueStuckSends::class)->run(null);

        self::assertSame([], [...$this->mailQueue->getSent()]);
    }

    public function testDeliveryCancelsAReminderPaidMeanwhile(): void
    {
        $balances = SettledBalances::install(self::getContainer(), $this->connection);
        [$invoice, $reminder] = $this->queuedReminder();
        $balances->pay($invoice->id());

        $this->worker->run();

        $this->assertCancelled($reminder);
    }

    public function testDeliveryCancelsAReminderTrashedMeanwhile(): void
    {
        [$invoice, $reminder] = $this->queuedReminder();
        // A delivered invoice cannot go to the trash through the application today; the row says it did.
        $this->connection->executeStatement('UPDATE invoice SET deleted_at = ? WHERE id = ?', ['2026-11-03 10:00:30', $invoice->id()]);

        $this->worker->run();

        $this->assertCancelled($reminder);
    }

    public function testDeliveryCancelsAReminderWhoseContactWasSwitchedOffMeanwhile(): void
    {
        [, $reminder] = $this->queuedReminder();
        self::getContainer()->get(PartyInvoicingDefaults::class)->change($this->customer->id(), new InvoicingDefaults(14, Currency::of('CZK'), DocumentLanguage::Czech, PaymentMethod::BankTransfer, false, false));
        $this->em->flush();

        $this->worker->run();

        $this->assertCancelled($reminder);
    }

    public function testDeliveryCancelsAReminderOfAFirmThatSwitchedRemindersOffMeanwhile(): void
    {
        [, $reminder] = $this->queuedReminder();
        $this->remindersOfTheFirm(false);

        $this->worker->run();

        $this->assertCancelled($reminder);
    }

    public function testAReminderWithoutARecipientAnyMoreFailsVisibly(): void
    {
        [$invoice, $reminder] = $this->queuedReminder();
        $this->em->createQuery('DELETE FROM '.PartyEmail::class.' e')->execute();
        $this->connection->executeStatement("UPDATE invoice SET customer_email = '' WHERE id = ?", [$invoice->id()]);

        $this->worker->run();
        $this->em->clear();

        $row = $this->row($reminder->id());
        self::assertSame('failed', $row['status']);
        self::assertSame(MailRefused::NO_RECIPIENT, $row['last_error_code']);
        self::assertNotNull($row['failed_at']);
        self::assertSame([], $this->gateway->attempts());
    }

    public function testAnOwedReminderIsDelivered(): void
    {
        SettledBalances::install(self::getContainer(), $this->connection);
        [, $reminder] = $this->queuedReminder();

        $this->worker->run();

        self::assertSame('sent', $this->row($reminder->id())['status']);
        self::assertCount(1, $this->gateway->messages());
    }

    public function testAReminderByAPersonIgnoresTheAutomaticRules(): void
    {
        [$invoice] = $this->queuedReminder();
        $this->mailQueue->reset();
        $this->remindersOfTheFirm(false);
        $invoice = $this->store->get($invoice->id());
        $hash = str_repeat('a', 64);
        $id = Id::generate();
        // The link hash as a real send stores it, so the delivery's link check lets it through.
        $tokenHash = $this->tokens->hash($this->tokens->token($id, LinkAudience::Customer));
        $byHand = InvoiceSend::queue($id, $invoice, ['billing@example.com'], [], null, 'Reminder', 'Please pay. {link}', 'b4b5c1a0-0000-7000-8000-000000000001', new \DateTimeImmutable('2026-11-03 10:00:00'), $tokenHash, null, 'sent/manual.pdf', $hash, purpose: SendPurpose::Reminder, reminderStep: 2);
        $this->em->persist($byHand);
        $this->em->flush();
        self::getContainer()->get(InvoiceSendQueue::class)->deliver($byHand->id());

        $this->worker->run();

        self::assertSame('sent', $this->row($byHand->id())['status'], 'switching automatic reminders off does not stop one sent by hand');
    }

    public function testAReminderUnderWayWaitsAndIsCheckedAgainWhenItsTurnComes(): void
    {
        $balances = SettledBalances::install(self::getContainer(), $this->connection);
        [$invoice, $reminder] = $this->queuedReminder();
        $this->connection->executeStatement('UPDATE invoice_send SET claimed_at = ? WHERE id = ?', ['2026-11-03 09:58:00', $reminder->id()]);

        $this->worker->run(1);
        $waiting = $this->onlyWaiting(1);
        self::assertNull($waiting->last(RedeliveryStamp::class), 'waiting for the lease uses no retry');
        self::assertSame('queued', $this->row($reminder->id())['status']);

        // Paid while the other worker's lease ran: the claim that follows still asks.
        $balances->pay($invoice->id());
        self::mockTime('2026-11-03 10:04:00');
        $this->worker->run();

        $this->assertCancelled($reminder);
    }

    public function testAReminderNoLongerOwedIsCancelledBeforeItsLinkIsChecked(): void
    {
        [, $reminder] = $this->queuedReminder();
        $this->connection->executeStatement('UPDATE invoice_send SET token_hash = ? WHERE id = ?', [hash('sha256', 'an older secret'), $reminder->id()]);
        $this->remindersOfTheFirm(false);

        $this->worker->run();

        $this->assertCancelled($reminder);
        self::assertNull($this->row($reminder->id())['last_error_code']);
    }

    public function testAnOwedReminderWhoseLinkNoLongerMatchesFailsWithoutMailing(): void
    {
        [, $reminder] = $this->queuedReminder();
        $this->connection->executeStatement('UPDATE invoice_send SET token_hash = ? WHERE id = ?', [hash('sha256', 'an older secret'), $reminder->id()]);

        $failure = $this->deliveryFailure();

        self::assertInstanceOf(UnrecoverableMessageHandlingException::class, $failure);
        self::assertSame([], $this->gateway->attempts());
        $row = $this->row($reminder->id());
        self::assertSame('failed', $row['status']);
        self::assertSame(MailRefused::LINK_CHANGED, $row['last_error_code']);
    }

    public function testAReminderCheckThatCannotBeMadeCountsAsATryOfTheSend(): void
    {
        // The balances answer while the reminder is queued and fail when the worker asks.
        $balances = new class(new PaymentBalances($this->connection)) implements InvoiceBalances {
            public bool $failing = false;

            public function __construct(private readonly InvoiceBalances $inner)
            {
            }

            public function outstanding(array $invoiceIds): array
            {
                if (!$this->failing) {
                    return $this->inner->outstanding($invoiceIds);
                }
                throw new \RuntimeException('The balances are out of reach.');
            }

            public function isAuthoritative(): bool
            {
                return true;
            }
        };
        self::getContainer()->set(PaymentBalances::class, $balances);
        [, $reminder] = $this->queuedReminder();
        $balances->failing = true;

        $failure = $this->deliveryFailure();

        self::assertNotInstanceOf(SendLeaseHeld::class, $failure);
        $row = $this->row($reminder->id());
        self::assertSame('queued', $row['status']);
        self::assertSame(1, self::integer($row, 'attempts'), 'one of the send\'s own tries, so MarkSendFailed can give up on it');
        self::assertSame(MailRefused::CHECK_FAILED, $row['last_error_code'], 'its own code: the mail server was never asked');
        self::assertNull($row['claimed_at'], 'the retry may check again at once');
        self::assertSame([], $this->gateway->attempts());
    }

    public function testAReminderWhoseInvoiceCannotBeFoundFailsAtOnceWithoutRetries(): void
    {
        // The balances answer while the reminder is queued and fail when the worker asks.
        $balances = new class(new PaymentBalances($this->connection)) implements InvoiceBalances {
            public bool $failing = false;

            public function __construct(private readonly InvoiceBalances $inner)
            {
            }

            public function outstanding(array $invoiceIds): array
            {
                if (!$this->failing) {
                    return $this->inner->outstanding($invoiceIds);
                }
                throw new UnknownInvoice();
            }

            public function isAuthoritative(): bool
            {
                return true;
            }
        };
        self::getContainer()->set(PaymentBalances::class, $balances);
        [, $reminder] = $this->queuedReminder();
        $balances->failing = true;

        $this->worker->run();

        $row = $this->row($reminder->id());
        self::assertSame('failed', $row['status'], 'stopped for good, where the log shows it');
        self::assertSame(MailRefused::CHECK_FAILED, $row['last_error_code']);
        self::assertSame(1, self::integer($row, 'attempts'), 'no retries burnt on what cannot change');
        self::assertSame([], $this->gateway->attempts());
    }

    public function testAnInvoiceSendToAPaidInvoiceStillGoes(): void
    {
        $balances = SettledBalances::install(self::getContainer(), $this->connection);
        $invoice = $this->issue->issue($this->input());
        $send = $this->sent($invoice);
        $balances->pay($invoice->id());

        $this->worker->run();

        self::assertSame('sent', $this->row($send->id())['status'], 'only reminders ask what is still owed');
    }

    /**
     * A delivered invoice with reminders switched on and its first reminder queued by the run.
     *
     * @return array{Invoice, InvoiceSend}
     */
    private function queuedReminder(): array
    {
        $invoice = $this->delivered->mark($this->issue->issue($this->input())->id());
        $this->remindersOfTheFirm(true);
        $reminder = $this->sent($invoice, ['purpose' => SendPurpose::Reminder, 'reminderStep' => 1]);
        $this->em->clear();
        $this->customer = $this->em->find(\Foresi\Party\Domain\Party::class, $this->customer->id()) ?? self::fail('No customer.');

        return [$invoice, $reminder];
    }

    private function remindersOfTheFirm(bool $enabled): void
    {
        $settings = $this->em->getRepository(FirmReminders::class)->findOneBy([]) ?? FirmReminders::standard();
        $settings->change($enabled, 7, 7, null, new \DateTimeImmutable('2026-11-01'));
        $this->em->persist($settings);
        $this->em->flush();
    }

    private function assertCancelled(InvoiceSend $reminder): void
    {
        $this->em->clear();
        $row = $this->row($reminder->id());
        self::assertSame('cancelled', $row['status']);
        self::assertNotNull($row['cancelled_at']);
        self::assertNull($row['claimed_at']);
        self::assertSame([], $this->gateway->attempts());
    }

    /**
     * Puts a row out of reach during the next send: from then on every write of
     * it fails, so whatever is written about it next fails.
     */
    private function hideWhileSending(string $table, string $id): void
    {
        $connection = $this->connection;
        $hide = static function () use ($connection, $table, $id): void {
            if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
                $connection->executeStatement("CREATE OR REPLACE FUNCTION test_out_of_reach() RETURNS trigger AS $$ BEGIN RAISE EXCEPTION 'out of reach'; END $$ LANGUAGE plpgsql");
                $connection->executeStatement(\sprintf("CREATE TRIGGER test_out_of_reach BEFORE UPDATE ON %s FOR EACH ROW WHEN (OLD.id = '%s') EXECUTE FUNCTION test_out_of_reach()", $table, $id));

                return;
            }
            $connection->executeStatement(\sprintf("CREATE TRIGGER test_out_of_reach BEFORE UPDATE ON %s WHEN OLD.id = '%s' BEGIN SELECT RAISE(ABORT, 'out of reach'); END", $table, $id));
        };
        if ('invoice_send' === $table) {
            $hide();

            return;
        }
        RecordingMailGateway::whileSending($hide);
    }

    private function showAgain(string $table): void
    {
        $this->connection->executeStatement($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform
            ? 'DROP TRIGGER test_out_of_reach ON '.$table
            : 'DROP TRIGGER test_out_of_reach');
        $this->em->clear();
    }

    /**
     * The one message the queue got after the first $before, not due before its delay.
     */
    private function onlyWaiting(int $before = 0): Envelope
    {
        $waiting = \array_slice([...$this->mailQueue->getSent()], $before);
        self::assertCount(1, $waiting);
        self::assertSame([], [...$this->mailQueue->get()], 'not due yet');

        return $waiting[0];
    }

    private function onlyMessage(): MailMessage
    {
        $messages = $this->gateway->messages();
        self::assertCount(1, $messages);

        return $messages[0];
    }

    private function deliveryFailure(bool $redeliver = false): \Throwable
    {
        try {
            $redeliver ? $this->worker->redeliver($this->worker->last()) : $this->worker->run();
        } catch (HandlerFailedException $failed) {
            return $failed->getPrevious() ?? $failed;
        }
        self::fail('The delivery was expected to fail.');
    }

    private function events(): EventDispatcherInterface
    {
        return self::getContainer()->get(EventDispatcherInterface::class);
    }
}
