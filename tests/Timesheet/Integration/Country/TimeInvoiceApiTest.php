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
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\User;
use Foresi\Invoicing\Application\Api\InvoiceWrites;
use Foresi\Invoicing\Application\Api\InvoicingRefused;
use Foresi\Invoicing\Contract\BilledWorkDraft;
use Foresi\Invoicing\Contract\BilledWorkHeader;
use Foresi\Invoicing\Contract\BilledWorkOrigin;
use Foresi\Invoicing\Contract\DocumentKind;
use Foresi\Invoicing\Domain\Invoice;
use Foresi\Invoicing\Infrastructure\BilledWorkIssueOrigin;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Tests\Work\Infrastructure\Api\WorkApiTestCase;
use Foresi\Timesheet\Application\ManageTime;
use Foresi\Timesheet\Application\ProjectTimeSettings;
use Foresi\Timesheet\Domain\TimeEntry;
use Foresi\Timesheet\Integration\Invoicing\Api\PreviewTimeInvoiceTool;
use Foresi\Timesheet\Integration\Invoicing\TimeInvoicing;
use Foresi\Timesheet\Integration\Invoicing\TimeInvoicingRefused;
use Foresi\Timesheet\Integration\Invoicing\TimeScope;
use Foresi\Timesheet\Integration\Invoicing\TimeSelection;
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
    private const string UNBILLED = '/api/v1/time-entries/unbilled';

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

    public function testTheUnbilledTimeIsListedByProjectAsMoney(): void
    {
        // 25 h 50 min at 950 CZK: 25.83 h, as an invoice bills them, worth 24,538.50 CZK.
        $this->rate($this->website, '950');
        $this->logged($this->website, 1_000, 1);
        $this->logged($this->website, 550, 3);
        // A project of no rate: its time counts, worth nothing until one is set.
        $internal = $this->clientProject('Internal');
        $this->logged($internal, 45, 2);
        $day = fn (int $day): string => $this->from->modify('+'.($day - 1).' days')->format('Y-m-d');

        $this->send('GET', self::UNBILLED, null, $this->ownerToken);
        self::assertResponseIsSuccessful();
        $czk = [['amount_minor' => 2_453_850, 'currency' => 'CZK', 'minor_units' => 2]];
        self::assertSame([
            'projects' => [
                ['project_id' => $internal->id(), 'project_name' => 'Internal', 'client_id' => $this->customerId, 'client_name' => 'Example Customer a.s.', 'first_worked_on' => $day(2), 'last_worked_on' => $day(2), 'minutes' => 45, 'hours' => '0.75', 'unrated_minutes' => 45, 'amounts' => []],
                ['project_id' => $this->website->id(), 'project_name' => 'Website', 'client_id' => $this->customerId, 'client_name' => 'Example Customer a.s.', 'first_worked_on' => $day(1), 'last_worked_on' => $day(3), 'minutes' => 1_550, 'hours' => '25.83', 'unrated_minutes' => 0, 'amounts' => $czk],
            ],
            'total' => ['minutes' => 1_595, 'hours' => '26.58', 'unrated_minutes' => 45, 'amounts' => $czk],
        ], $this->json()['data']);

        // Of one project, and of the time worked until a day.
        $this->send('GET', self::UNBILLED.'?project_id='.$this->website->id().'&until='.$day(2), null, $this->ownerToken);
        self::assertSame([1_000], $this->column('minutes', 'data', 'projects'));
        $this->send('GET', self::UNBILLED.'?client_id='.$this->customerId, null, $this->ownerToken);
        self::assertSame(['Internal', 'Website'], $this->column('project_name', 'data', 'projects'));
        foreach (['client_id=nope', 'project_id=nope', 'until=2026-13-01'] as $query) {
            $this->send('GET', self::UNBILLED.'?'.$query, null, $this->ownerToken);
            $this->assertProblem(400, 'invalid_parameter', ['parameter' => explode('=', $query)[0]]);
        }

        // MCP answers as REST.
        $this->send('GET', self::UNBILLED, null, $this->ownerToken);
        $rest = $this->json()['data'];
        $listed = $this->mcpTool('foresi_list_unbilled_time', []);
        self::assertFalse($listed['isError'] ?? false, json_encode($listed, \JSON_THROW_ON_ERROR));
        self::assertSame($rest, self::in($listed, 'structuredContent', 'data'));

        // Invoiced time is no longer waiting.
        $this->send('POST', self::INVOICE, $this->body(['project_ids' => [$this->website->id()], 'until' => $day(28)]), $this->ownerToken);
        self::assertResponseIsSuccessful();
        $this->send('GET', self::UNBILLED, null, $this->ownerToken);
        self::assertSame(['Internal'], $this->column('project_name', 'data', 'projects'));
    }

    public function testOnlyAnOwnerWithRatesReadsTheUnbilledTime(): void
    {
        $this->logged($this->website, 60, 1);

        $member = $this->issued([ApiScope::from('time_entries:read'), ApiScope::from('hourly_rates:read')]);
        $this->send('GET', self::UNBILLED, null, $member);
        $this->assertProblem(403, 'owner_only');
        $this->send('GET', self::UNBILLED, null, $this->token(['time_entries:read']));
        $this->assertProblem(403, 'insufficient_scope');
        $this->send('GET', self::UNBILLED, null, $this->token(['time_entries:read', 'hourly_rates:read']));
        self::assertResponseIsSuccessful();
    }

    public function testThePreviewNamesWhatItCovers(): void
    {
        $design = $this->logged($this->website, 90, 1);
        $other = $this->clientProject('Shop');
        $this->rate($other, '500');
        $this->logged($other, 60, 2);
        $third = $this->clientProject('App');
        $this->rate($third, '100');
        $this->logged($third, 60, 3);

        $this->send('POST', self::PREVIEW, $this->body(['grouping' => 'project']), $this->ownerToken);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $preview = $this->json()['data'];
        self::assertIsArray($preview);
        self::assertSame([$this->customerId, $this->from->format('Y-m-d'), $this->from->modify('last day of this month')->format('Y-m-d')], [$preview['customer_id'], $preview['from'], $preview['until']]);
        self::assertEqualsCanonicalizing([$this->website->id(), $other->id(), $third->id()], $preview['project_ids']);
        self::assertSame(['App', 'Shop', 'Website'], $this->sorted($this->column('text', 'data', 'lines')));
        self::assertSame(['h', 'h', 'h'], $this->column('unit', 'data', 'lines'));
        self::assertSame([60, 60, 90], $this->sorted($this->column('minutes', 'data', 'lines')));
        self::assertContains([$design], $this->column('entry_ids', 'data', 'lines'));
        // 1.5 h at 1000, 1 h at 500 and 1 h at 100: every line counts in the total.
        self::assertSame('2100.00', $preview['expected_total']);
    }

    public function testAOneDayPeriodIsAPeriod(): void
    {
        $this->logged($this->website, 60, 1);
        $day = $this->from->format('Y-m-d');

        $this->send('POST', self::PREVIEW, $this->body(['from' => $day, 'until' => $day]), $this->ownerToken);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame('1000.00', $this->at('data', 'expected_total'));
    }

    public function testDatesAreRealDays(): void
    {
        foreach ([['from' => '2026-02-30'], ['until' => '2026-13-01'], ['from' => $this->from->modify('+1 day')->format('Y-m-d'), 'until' => $this->from->format('Y-m-d')]] as $dates) {
            $this->send('POST', self::PREVIEW, $this->body($dates), $this->ownerToken);
            $this->assertProblem(400, 'invalid_parameter', ['reason' => 'date']);
        }
    }

    public function testTheExpectedTotalIsADecimal(): void
    {
        $this->logged($this->website, 60, 1);

        foreach (['x1000.00', ' 1000.00', '1000.001', '1,000.00'] as $total) {
            $this->send('POST', self::INVOICE, $this->body(['expected_total' => $total]), $this->ownerToken);
            $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'expected_total', 'reason' => 'total_invalid']);
        }
        $this->send('POST', self::INVOICE, $this->body(['expected_total' => '1000']), $this->ownerToken);
        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
    }

    public function testOnlyTheOutsideIdsAreNamed(): void
    {
        $entry = $this->logged($this->website, 60, 1);
        $own = $this->project('Internal');
        $unknown = '0192f1a4-0000-7000-8000-000000000000';

        $this->send('POST', self::PREVIEW, $this->body(['project_ids' => [$this->website->id(), $own->id()]]), $this->ownerToken);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'project_ids', 'reason' => 'projects_outside', 'project_ids' => [$own->id()]]);

        $this->send('POST', self::PREVIEW, $this->body(['entry_ids' => [$entry, $unknown]]), $this->ownerToken);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'entry_ids', 'reason' => 'entries_outside', 'entry_ids' => [$unknown]]);
    }

    public function testAnIdSentTwiceCountsOnce(): void
    {
        $entry = $this->logged($this->website, 60, 1);
        $shop = $this->clientProject('Shop');

        $this->send('POST', self::PREVIEW, $this->body(['project_ids' => [$this->website->id(), $this->website->id(), $shop->id()], 'entry_ids' => [$entry, $entry]]), $this->ownerToken);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame([$this->website->id(), $shop->id()], $this->at('data', 'project_ids'));
        self::assertSame('1000.00', $this->at('data', 'expected_total'));
    }

    public function testEveryProjectAndPersonWithoutARateIsNamedOnce(): void
    {
        $this->rate($this->website, null);
        $shop = $this->clientProject('Shop');
        $this->logged($this->website, 60, 1);
        $this->logged($this->website, 30, 2);
        $this->logged($shop, 60, 3);

        $this->send('POST', self::PREVIEW, $this->body(), $this->ownerToken);

        $this->assertProblem(409, 'rate_missing');
        $problem = $this->json();
        $person = $this->membershipOf($this->owner)->id();
        self::assertEqualsCanonicalizing([$this->website->id(), $shop->id()], $problem['project_ids']);
        self::assertSame([$person], $problem['person_ids']);
        self::assertIsArray($problem['missing']);
        self::assertCount(2, $problem['missing']);
        foreach ($problem['missing'] as $pair) {
            self::assertIsString($pair);
            self::assertMatchesRegularExpression('#^(Website|Shop) / \S#', $pair);
        }
    }

    public function testEveryRunningTimerIsLeftOut(): void
    {
        $this->logged($this->website, 60, 1);
        $shop = $this->clientProject('Shop');
        $this->rate($shop, '500');
        // One timer runs per person.
        $first = $this->running($this->website);
        $second = $this->running($shop, $this->user);

        $this->send('POST', self::PREVIEW, $this->body(['until' => $this->from->modify('+3 months')->format('Y-m-d')]), $this->ownerToken);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertEqualsCanonicalizing([$first, $second], $this->column('entry_id', 'data', 'left_out'));
    }

    public function testTheInvoiceTakesTheFieldsSent(): void
    {
        $this->logged($this->website, 60, 1);
        $due = $this->from->modify('+40 days')->format('Y-m-d');

        $this->send('POST', self::INVOICE, $this->body([
            'due_date' => $due,
            'payment_method' => 'cash',
            'order_number' => 'PO-7',
            'description' => 'Website work',
            'text_before' => 'Hello.',
            'text_after' => 'Thank you.',
            'language' => 'en',
        ]), $this->ownerToken);

        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        self::assertSame([$due, 'cash', 'PO-7', 'Website work'], [$this->at('data', 'due_date'), $this->at('data', 'payment_method'), $this->at('data', 'order_number'), $this->at('data', 'description')]);
        $id = $this->at('data', 'id');
        self::assertIsString($id);
        $invoice = $this->invoice($id);
        self::assertSame(['Hello.', 'Thank you.', 'en'], [$invoice->textBefore(), $invoice->textAfter(), $invoice->language()->value]);
    }

    public function testWithoutFieldsTheInvoiceTakesTheDefaults(): void
    {
        $this->logged($this->website, 60, 1);
        $shop = $this->clientProject('Shop');
        $this->rate($shop, '500');
        $this->logged($shop, 60, 2);

        $this->send('POST', self::INVOICE, $this->body(['grouping' => 'project']), $this->ownerToken);

        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        $first = $this->at('data', 'lines', 0, 'description');
        self::assertIsString($first);
        self::assertNotSame('', $first);
        self::assertSame([$first, '', 'bank_transfer'], [$this->at('data', 'description'), $this->at('data', 'order_number'), $this->at('data', 'payment_method')]);
        // The variable symbol follows the number, as on the "Invoice time" dialog.
        $number = $this->at('data', 'number');
        self::assertIsString($number);
        self::assertSame(preg_replace('/\D/', '', $number), $this->at('data', 'variable_symbol'));
    }

    public function testAnUnknownPaymentMethodOrLanguageIsRefused(): void
    {
        $this->logged($this->website, 60, 1);

        $this->send('POST', self::INVOICE, $this->body(['payment_method' => 'barter']), $this->ownerToken);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'payment_method']);
        $this->send('POST', self::INVOICE, $this->body(['language' => 'xx']), $this->ownerToken);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'language']);
        self::assertCount(0, $this->em()->getRepository(Invoice::class)->findAll());
    }

    public function testTheMissingScopeIsNamed(): void
    {
        $this->send('POST', self::INVOICE, $this->body(), $this->token(['time_entries:write']));

        $this->assertProblem(403, 'insufficient_scope', ['scope' => 'invoices:write']);
    }

    public function testTheToolSaysNothingWasInvoicedAndIsForStaffOnly(): void
    {
        $this->logged($this->website, 60, 1);
        $shop = $this->clientProject('Shop');
        $this->rate($shop, '500');
        $this->logged($shop, 60, 2);

        $preview = $this->mcpTool('foresi_preview_time_invoice', $this->body(['grouping' => 'project']));

        $text = self::in($preview, 'content', 0, 'text');
        self::assertIsString($text);
        self::assertStringContainsString("\n\nThe lines and the total the time makes. Nothing was invoiced.\n\n", $text);
        self::assertTrue($this->service(PreviewTimeInvoiceTool::class)->staffOnly());
    }

    public function testOnlyAnOwnerSeesTheRunningTimersOrTheSelection(): void
    {
        $scope = new TimeScope($this->customerId, [$this->website->id()], $this->from, $this->from);
        $invoicing = $this->service(TimeInvoicing::class);
        foreach ([fn (): array => $invoicing->running($scope), fn (): TimeSelection => $invoicing->selection($scope, [], 'h', 'Y-m-d')] as $call) {
            try {
                $this->as($call, $this->user);
                self::fail('A member was let in.');
            } catch (TimeInvoicingRefused $refused) {
                self::assertSame('owner_only', $refused->reason());
            }
        }
    }

    public function testInvoicingRefusesAHeaderItCannotRead(): void
    {
        $draft = new BilledWorkDraft('time', $this->customerId, Currency::of('CZK'), []);
        foreach ([['payment_method_invalid', new BilledWorkHeader(null, null, null, 'barter')], ['language_invalid', new BilledWorkHeader(null, null, null, null, null, null, null, null, null, 'xx')]] as [$reason, $header]) {
            try {
                $this->as(fn (): string => $this->service(InvoiceWrites::class)->createBilledWork($draft, $header, $this->noOrigin()));
                self::fail('The header was taken.');
            } catch (InvoicingRefused $refused) {
                self::assertSame($reason, $refused->reason());
            }
        }
    }

    public function testAGuestIssuesNoInvoiceOfWork(): void
    {
        $guest = $this->fixtures->user('guest@example.com');
        $this->fixtures->join($guest, Role::Guest);

        $this->expectException(InvoicingRefused::class);

        $this->as(fn (): string => $this->service(InvoiceWrites::class)->createBilledWork(
            new BilledWorkDraft('time', $this->customerId, Currency::of('CZK'), []),
            new BilledWorkHeader(),
            $this->noOrigin(),
        ), $guest);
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

    private function noOrigin(): BilledWorkIssueOrigin
    {
        return new BilledWorkIssueOrigin(new class implements BilledWorkOrigin {
            public function recordIn(string $invoiceId, DocumentKind $kind, array $lineIds): void
            {
            }
        });
    }

    private function running(Project $project, ?User $user = null): string
    {
        return $this->as(fn (): string => $this->service(ManageTime::class)->startTimer($project->id(), null, billable: true)->id(), $user);
    }

    private function invoice(string $id): Invoice
    {
        $this->em()->clear();
        $invoice = $this->em()->find(Invoice::class, $id);
        self::assertInstanceOf(Invoice::class, $invoice);

        return $invoice;
    }

    /**
     * @param list<mixed> $values
     *
     * @return list<mixed>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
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
