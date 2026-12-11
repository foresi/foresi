<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Timesheet\Integration\Country;

use Foresi\Audit\Domain\ActorKind;
use Foresi\Audit\Domain\AuditEntry;
use Foresi\Contacts\ContactsBundle;
use Foresi\Identity\Application\ManageApiTokens;
use Foresi\Identity\Domain\ApiScope;
use Foresi\Invoicing\Domain\Invoice;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Tests\Work\Infrastructure\Api\WorkApiTestCase;
use Foresi\Timesheet\Application\ManageTime;
use Foresi\Timesheet\Application\ProjectTimeSettings;
use Foresi\Timesheet\Domain\TimeEntry;
use Foresi\Work\Application\ManageProjects;
use Foresi\Work\Domain\Project;

/**
 * Logged time invoiced over REST and MCP by an owner, as the "Invoice time"
 * dialog and the new invoice form do it: the preview shows what the invoice
 * then bills, the time is locked in the issue, and nothing is billed twice.
 */
final class TimeInvoiceApiTest extends WorkApiTestCase
{
    private const string PREVIEW = '/api/v1/time-entries/invoice-preview';
    private const string INVOICE = '/api/v1/time-entries/invoice';

    private Project $website;
    private string $ownerToken;
    private \DateTimeImmutable $from;

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(ContactsBundle::class)) {
            self::markTestSkipped('The contacts module is not installed, so a project has no client.');
        }
        $this->from = new \DateTimeImmutable('first day of last month');
        $this->website = $this->clientProject('Website');
        $this->rate($this->website, '1000');
        $this->ownerToken = $this->token(['invoices:write', 'time_entries:write', 'hourly_rates:read']);
        $this->writer = $this->ownerToken;
    }

    public function testThePreviewIsWhatTheInvoiceBills(): void
    {
        $design = $this->logged($this->website, 90, 1);
        $review = $this->logged($this->website, 30, 2);

        $this->send('POST', self::PREVIEW, $this->body(['grouping' => 'project']), $this->ownerToken);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $preview = $this->json()['data'];
        self::assertIsArray($preview);
        self::assertSame('CZK', $preview['currency']);
        self::assertSame('2000.00', $preview['expected_total']);
        self::assertSame(['amount_minor' => 200000, 'currency' => 'CZK', 'minor_units' => 2], $preview['total']);
        self::assertSame([[$design, $review]], $this->column('entry_ids', 'data', 'lines'));
        self::assertSame(['2.0000'], $this->column('quantity', 'data', 'lines'));
        self::assertSame([], $preview['left_out']);
        self::assertFalse($this->entry($design)->isInvoiced(), 'the preview writes nothing');

        $this->send('POST', self::INVOICE, $this->body(['grouping' => 'project', 'expected_total' => '2000.00']), $this->ownerToken);

        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        $invoiceId = $this->at('data', 'id');
        self::assertIsString($invoiceId);
        self::assertSame('/api/v1/invoices/'.$invoiceId, $this->client->getResponse()->headers->get('Location'));
        self::assertSame($this->customerId, $this->at('data', 'customer', 'id'));
        $invoice = $this->em()->find(Invoice::class, $invoiceId);
        self::assertInstanceOf(Invoice::class, $invoice);
        foreach ([$design, $review] as $id) {
            $entry = $this->entry($id);
            self::assertSame($invoiceId, $entry->invoiceId());
            self::assertTrue(Money::of('1000', Currency::of('CZK'))->equals($entry->invoicedRate() ?? Money::ofMinor(0, Currency::of('EUR'))));
        }
        $entries = $this->em()->getRepository(AuditEntry::class)->findBy(['entityClass' => Invoice::class, 'entityId' => $invoiceId]);
        self::assertNotEmpty($entries);
        self::assertSame([ActorKind::ApiToken, $this->owner->id()], [$entries[0]->actorKind(), $entries[0]->userId()]);
    }

    public function testASecondCallFindsNothingLeft(): void
    {
        $this->logged($this->website, 60, 1);
        $this->send('POST', self::INVOICE, $this->body(), $this->ownerToken);
        self::assertResponseStatusCodeSame(201);

        $this->send('POST', self::INVOICE, $this->body(), $this->ownerToken);

        $this->assertProblem(409, 'nothing');
        self::assertCount(1, $this->em()->getRepository(Invoice::class)->findAll());
    }

    public function testARetryWithTheSameKeyIssuesOnce(): void
    {
        $this->logged($this->website, 60, 1);
        $this->keyed('time-1');
        self::assertResponseStatusCodeSame(201);
        $first = $this->at('data', 'id');

        $this->keyed('time-1');

        self::assertResponseStatusCodeSame(201);
        self::assertSame('true', $this->client->getResponse()->headers->get('Idempotent-Replayed'));
        self::assertSame($first, $this->at('data', 'id'));
        self::assertCount(1, $this->em()->getRepository(Invoice::class)->findAll());
    }

    public function testTimeLoggedSinceThePreviewRefusesTheInvoice(): void
    {
        $this->logged($this->website, 60, 1);
        $this->send('POST', self::PREVIEW, $this->body(), $this->ownerToken);
        $expected = $this->at('data', 'expected_total');
        $this->logged($this->website, 30, 3);

        $this->send('POST', self::INVOICE, $this->body(['expected_total' => $expected]), $this->ownerToken);

        $this->assertProblem(409, 'total_changed', ['expected_total' => '1000.00', 'total' => '1500.00']);
        self::assertCount(0, $this->em()->getRepository(Invoice::class)->findAll());
    }

    public function testASubsetOfEntriesIsInvoicedAndTheRestStays(): void
    {
        $kept = $this->logged($this->website, 60, 1);
        $left = $this->logged($this->website, 60, 2);

        $this->send('POST', self::INVOICE, $this->body(['entry_ids' => [$kept]]), $this->ownerToken);

        self::assertResponseStatusCodeSame(201);
        self::assertTrue($this->entry($kept)->isInvoiced());
        self::assertFalse($this->entry($left)->isInvoiced());
    }

    public function testEntriesAndProjectsOutsideAreNamed(): void
    {
        $this->logged($this->website, 60, 1);
        $own = $this->project('Internal');
        $unknown = '0192f1a4-0000-7000-8000-000000000000';

        $this->send('POST', self::PREVIEW, $this->body(['entry_ids' => [$unknown]]), $this->ownerToken);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'entry_ids', 'reason' => 'entries_outside', 'entry_ids' => [$unknown]]);

        $this->send('POST', self::INVOICE, $this->body(['project_ids' => [$own->id()]]), $this->ownerToken);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'project_ids', 'reason' => 'projects_outside', 'project_ids' => [$own->id()]]);
    }

    public function testTimeWithoutARateNamesTheProjectAndThePerson(): void
    {
        $this->rate($this->website, null);
        $this->logged($this->website, 60, 1);

        $this->send('POST', self::PREVIEW, $this->body(), $this->ownerToken);

        $this->assertProblem(409, 'rate_missing');
        $problem = $this->json();
        self::assertSame([$this->website->id()], $problem['project_ids']);
        self::assertIsArray($problem['person_ids']);
        self::assertCount(1, $problem['person_ids']);
        self::assertIsArray($problem['missing']);
        self::assertCount(1, $problem['missing']);
    }

    public function testRatesInAnotherCurrencyAreRefused(): void
    {
        $this->rate($this->website, '40', 'EUR');
        $this->logged($this->website, 60, 1);

        $this->send('POST', self::INVOICE, $this->body(), $this->ownerToken);

        $this->assertProblem(409, 'firm_currency');
    }

    public function testARunningTimerIsLeftOut(): void
    {
        // The timer runs today in the organisation's zone; the period reaches past it.
        $this->logged($this->website, 60, 1);
        $timer = $this->as(fn (): string => $this->service(ManageTime::class)->startTimer($this->website->id(), null, billable: true)->id());

        $this->send('POST', self::PREVIEW, $this->body(['until' => $this->from->modify('+3 months')->format('Y-m-d')]), $this->ownerToken);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame([['entry_id' => $timer, 'reason' => 'timer_running']], $this->at('data', 'left_out'));
    }

    public function testTheTimeOfAnArchivedProjectIsStillInvoiced(): void
    {
        $entry = $this->logged($this->website, 60, 1);
        $this->as(fn () => $this->service(ManageProjects::class)->archive($this->website->id()));

        $this->send('POST', self::INVOICE, $this->body(), $this->ownerToken);

        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        self::assertTrue($this->entry($entry)->isInvoiced());
    }

    public function testTrashFreesTheTimeForTheNextInvoice(): void
    {
        $entry = $this->logged($this->website, 60, 1);
        $this->send('POST', self::INVOICE, $this->body(), $this->ownerToken);
        $invoiceId = $this->at('data', 'id');
        self::assertIsString($invoiceId);

        $this->send('POST', '/api/v1/invoices/'.$invoiceId.'/trash', ['reason' => 'Issued by mistake'], $this->ownerToken);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertFalse($this->entry($entry)->isInvoiced());

        $this->send('POST', self::INVOICE, $this->body(), $this->ownerToken);
        self::assertResponseStatusCodeSame(201);
        self::assertNotSame($invoiceId, $this->entry($entry)->invoiceId());
    }

    public function testTheLinesOfAnInvoiceOfTimeAreNotReplacedOverTheApi(): void
    {
        $entry = $this->logged($this->website, 60, 1);
        $this->send('POST', self::INVOICE, $this->body(), $this->ownerToken);
        $invoiceId = $this->at('data', 'id');
        self::assertIsString($invoiceId);

        $this->send('PATCH', '/api/v1/invoices/'.$invoiceId, ['lines' => [['text' => 'Other', 'unit_price' => '1.00']]], $this->ownerToken);
        $this->assertProblem(409, 'billed_work');

        $this->send('PATCH', '/api/v1/invoices/'.$invoiceId, ['text_after' => 'Thank you.'], $this->ownerToken);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame($invoiceId, $this->entry($entry)->invoiceId());
    }

    public function testMcpAnswersAsRest(): void
    {
        $this->logged($this->website, 60, 1);
        $preview = $this->mcpTool('foresi_preview_time_invoice', $this->body());
        self::assertFalse($preview['isError'] ?? false, json_encode($preview, \JSON_THROW_ON_ERROR));
        $this->send('POST', self::PREVIEW, $this->body(), $this->ownerToken);
        self::assertSame($this->json()['data'], self::in($preview, 'structuredContent', 'data'));

        $issued = $this->mcpTool('foresi_invoice_time', $this->body(['idempotency_key' => 'mcp-time-1']));
        self::assertFalse($issued['isError'] ?? false, json_encode($issued, \JSON_THROW_ON_ERROR));
        self::assertIsString(self::in($issued, 'structuredContent', 'data', 'id'));
        self::assertCount(1, $this->em()->getRepository(Invoice::class)->findAll());
    }

    public function testAMemberIsRefused(): void
    {
        $this->logged($this->website, 60, 1);
        $member = $this->issued([ApiScope::from('invoices:write'), ApiScope::from('time_entries:write'), ApiScope::from('hourly_rates:read')]);

        $this->send('POST', self::PREVIEW, $this->body(), $member);
        $this->assertProblem(403, 'owner_only');
        $this->send('POST', self::INVOICE, $this->body(), $member);
        $this->assertProblem(403, 'owner_only');
        self::assertCount(0, $this->em()->getRepository(Invoice::class)->findAll());
    }

    public function testEachScopeIsNeeded(): void
    {
        $this->logged($this->website, 60, 1);
        // The preview shows rates.
        $this->send('POST', self::PREVIEW, $this->body(), $this->token(['invoices:read', 'time_entries:read']));
        $this->assertProblem(403, 'insufficient_scope');
        $this->send('POST', self::PREVIEW, $this->body(), $this->token(['invoices:read', 'time_entries:read', 'hourly_rates:read']));
        self::assertResponseIsSuccessful();

        $this->send('POST', self::INVOICE, $this->body(), $this->token(['time_entries:write']));
        $this->assertProblem(403, 'insufficient_scope');
        $this->send('POST', self::INVOICE, $this->body(), $this->token(['invoices:write']));
        $this->assertProblem(403, 'insufficient_scope');
        self::assertCount(0, $this->em()->getRepository(Invoice::class)->findAll());
    }

    /**
     * @param array<string, mixed> $more
     *
     * @return array<string, mixed>
     */
    private function body(array $more = []): array
    {
        return $more + [
            'customer_id' => $this->customerId,
            'from' => $this->from->format('Y-m-d'),
            'until' => $this->from->modify('last day of this month')->format('Y-m-d'),
        ];
    }

    private function clientProject(string $name): Project
    {
        return $this->as(fn (): Project => $this->service(ManageProjects::class)->create($name, $this->customerId));
    }

    private function rate(Project $project, ?string $amount, string $currency = 'CZK'): void
    {
        $this->as(fn () => $this->service(ProjectTimeSettings::class)->setHourlyRate($project->id(), null === $amount ? null : Money::of($amount, Currency::of($currency))));
    }

    /**
     * Billable time of the owner on the given day of last month.
     */
    private function logged(Project $project, int $minutes, int $day): string
    {
        return $this->as(fn (): string => $this->service(ManageTime::class)->log($project->id(), null, $this->from->modify('+'.($day - 1).' days'), $minutes, billable: true)->id());
    }

    private function entry(string $id): TimeEntry
    {
        $this->em()->clear();
        $entry = $this->em()->find(TimeEntry::class, $id);
        self::assertInstanceOf(TimeEntry::class, $entry);

        return $entry;
    }

    private function keyed(string $key): void
    {
        $this->client->request('POST', self::INVOICE, server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->ownerToken,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_IDEMPOTENCY_KEY' => $key,
        ], content: json_encode($this->body(), \JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<string> $scopes
     */
    private function token(array $scopes): string
    {
        return $this->flushed(fn (): string => self::getContainer()->get(ManageApiTokens::class)->issueAsOperator($this->owner->id(), 'Time', array_map(ApiScope::from(...), $scopes))->secret);
    }
}
