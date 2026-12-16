<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Invoicing\Application;

use Doctrine\DBAL\Connection;
use Foresi\Invoicing\Application\DocumentLinks;
use Foresi\Invoicing\Application\FirmInvoicingSettings;
use Foresi\Invoicing\Application\InvoiceSends;
use Foresi\Invoicing\Application\LinkTokens;
use Foresi\Invoicing\Application\MailServers;
use Foresi\Invoicing\Application\SendInvoice;
use Foresi\Invoicing\Application\SendRefused;
use Foresi\Invoicing\Application\SendRequest;
use Foresi\Invoicing\Contract\MailSecrets;
use Foresi\Invoicing\Contract\TotalRounding;
use Foresi\Invoicing\Domain\FirmMailServer;
use Foresi\Invoicing\Domain\Invoice;
use Foresi\Invoicing\Domain\InvoiceSend;
use Foresi\Invoicing\Domain\MailEncryption;
use Foresi\Invoicing\Infrastructure\Mail\RouterDocumentLinks;
use Foresi\Tests\Support\Mail\RecordingMailGateway;
use Foresi\Tests\Support\Messenger\RunMessages;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * An invoice of a firm with a mail server, ready to be sent, and the worker of
 * the mail queue.
 */
abstract class SendingTestCase extends InvoiceTestCase
{
    use ClockSensitiveTrait;

    protected InvoiceSends $sends;
    protected LinkTokens $tokens;
    protected Connection $connection;
    protected RecordingMailGateway $gateway;
    protected InMemoryTransport $mailQueue;
    protected RunMessages $worker;

    /** Whether the mails link the page of the document; false sends as an installation without the screens does. */
    protected bool $linked = true;

    private SwitchedDocumentLinks $links;

    protected function setUp(): void
    {
        self::mockTime('2026-11-03 10:00:00');
        parent::setUp();
        RecordingMailGateway::reset();
        $container = self::getContainer();
        $this->sends = $container->get(InvoiceSends::class);
        $this->tokens = $container->get(LinkTokens::class);
        $this->connection = $container->get(Connection::class);
        $this->gateway = new RecordingMailGateway();
        $queue = $container->get('messenger.transport.mail');
        self::assertInstanceOf(InMemoryTransport::class, $queue);
        $this->mailQueue = $queue;
        $this->worker = new RunMessages($queue, $container->get(MessageBusInterface::class));
        $this->serverFor();
        // The mail links its page as with the screens, which have it, also where they are not installed.
        $router = $container->get(UrlGeneratorInterface::class);
        $urls = $this->linked ? DocumentLinkRoutes::generator($router) : $router;
        $this->links = new SwitchedDocumentLinks(new RouterDocumentLinks($urls, 'http://localhost', true, 'test'));
        $container->set(DocumentLinks::class, $this->links);
    }

    /** Sends from now on with these links, such as on another base. */
    protected function useLinks(DocumentLinks $links): void
    {
        $this->links->use($links);
    }

    protected function tearDown(): void
    {
        RecordingMailGateway::reset();
        parent::tearDown();
    }

    protected function serverFor(): void
    {
        $secrets = self::getContainer()->get(MailSecrets::class);
        self::getContainer()->get(MailServers::class)->save(FirmMailServer::define('smtp.example.com', 587, MailEncryption::Starttls, 'invoices@example.com', $secrets->seal('correct-horse-battery'), 'invoices@example.com', 'Example Firm'));
        $this->em->flush();
    }

    protected function contactEmail(string $address): void
    {
        $settings = self::getContainer()->get(FirmInvoicingSettings::class);
        $firm = $settings->get();
        $firm->change(TotalRounding::None, '', '', '', $address, '', '');
        $settings->save($firm);
        $this->em->flush();
    }

    /**
     * @param array<string, mixed> $overrides named arguments of SendRequest
     */
    protected function request(Invoice|string $invoice, array $overrides = []): SendRequest
    {
        return new \ReflectionClass(SendRequest::class)->newInstanceArgs(array_merge([
            'invoiceId' => $invoice instanceof Invoice ? $invoice->id() : $invoice,
            'to' => ['billing@example.com'],
            'cc' => [],
            'copyToMe' => false,
            'subject' => 'Invoice 20260001',
            'body' => "Dear customer,\nplease find invoice 20260001.\n\n{link}",
        ], $overrides));
    }

    /**
     * Fetched when first used, so a test may replace what it depends on before.
     */
    protected function sending(): SendInvoice
    {
        return self::getContainer()->get(SendInvoice::class);
    }

    /**
     * @param array<string, mixed> $overrides named arguments of SendRequest
     */
    protected function sent(Invoice $invoice, array $overrides = []): InvoiceSend
    {
        return $this->sending()->send($this->request($invoice, $overrides));
    }

    protected function refusalOfSend(callable $send): string
    {
        try {
            $send();
        } catch (SendRefused $refused) {
            return $refused->reason;
        }
        self::fail('Expected the send to be refused.');
    }

    /**
     * The stored row of a send, read again on every call.
     *
     * @return array<string, mixed>
     *
     * @phpstan-impure
     */
    protected function row(string $id): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM invoice_send WHERE id = ?', [$id]);
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @return array<string, mixed>
     *
     * @phpstan-impure
     */
    protected function invoiceRow(Invoice $invoice): array
    {
        $row = $this->connection->fetchAssociative('SELECT version, delivered_at, deleted_at FROM invoice WHERE id = ?', [$invoice->id()]);
        self::assertIsArray($row);

        return $row;
    }

    protected function sendCount(): int
    {
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM invoice_send');
        self::assertIsNumeric($count);

        return (int) $count;
    }

    protected function sentDocumentsDir(): string
    {
        return self::getContainer()->getParameter('app.sent_documents_dir');
    }

    /**
     * @param array<string, mixed> $row
     */
    protected static function text(array $row, string $column): string
    {
        $value = $row[$column];
        self::assertIsString($value, $column);

        return $value;
    }

    /**
     * @param array<string, mixed> $row
     */
    protected static function integer(array $row, string $column): int
    {
        $value = $row[$column];
        self::assertIsNumeric($value, $column);

        return (int) $value;
    }

    /**
     * A boolean column, which SQLite gives as 0 or 1 and PostgreSQL as false or true.
     *
     * @param array<string, mixed> $row
     */
    protected static function flag(array $row, string $column): bool
    {
        $value = $row[$column];
        if (\is_bool($value)) {
            return $value;
        }
        self::assertIsNumeric($value, $column);

        return 1 === (int) $value;
    }

    /**
     * A stored moment to the second, as the databases write it differently after that.
     *
     * @param array<string, mixed> $row
     */
    protected static function moment(array $row, string $column): string
    {
        return substr(self::text($row, $column), 0, 19);
    }

    /**
     * An installation without the screens, which have the page a link opens: its mails carry the PDF instead.
     * Call it before the first send, which builds what depends on it.
     */
    protected function withoutScreens(): void
    {
        $this->useLinks(new RouterDocumentLinks(new \Symfony\Component\Routing\Generator\UrlGenerator(new \Symfony\Component\Routing\RouteCollection(), new \Symfony\Component\Routing\RequestContext()), 'http://localhost', false));
    }

    protected function linkOf(string $sendId, \Foresi\Invoicing\Domain\LinkAudience $audience = \Foresi\Invoicing\Domain\LinkAudience::Customer): string
    {
        return 'http://localhost/d/'.$this->tokens->token($sendId, $audience);
    }
}
