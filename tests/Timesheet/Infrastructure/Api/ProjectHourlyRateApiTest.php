<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Timesheet\Infrastructure\Api;

use Foresi\Audit\Domain\ActorKind;
use Foresi\Audit\Domain\AuditEntry;
use Foresi\Identity\Application\ManageApiTokens;
use Foresi\Identity\Domain\ApiScope;
use Foresi\Identity\Domain\Role;
use Foresi\Party\Domain\Party;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Timesheet\Application\ProjectTimeSettings;
use Foresi\Timesheet\Domain\ProjectTimeSetting;
use Foresi\Tests\Work\Infrastructure\Api\WorkApiTestCase;
use Foresi\Work\Application\ManageProjects;
use Foresi\Work\Domain\Project;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The project's own hourly rate read and set over REST and MCP by an owner
 * with hourly_rates, as the Time card of the project's settings does it:
 * projects:write does not reach it, and a member or a guest never sees it.
 */
final class ProjectHourlyRateApiTest extends WorkApiTestCase
{
    private Project $website;
    private string $ownerToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->website = $this->project();
        $this->ownerToken = $this->token([ApiScope::from('hourly_rates:write')]);
        // The MCP calls of the test case go with the writer's token.
        $this->writer = $this->ownerToken;
    }

    public function testTheOwnerSetsReadsAndClearsTheRate(): void
    {
        $this->get($this->path(), secret: $this->ownerToken);
        self::assertResponseIsSuccessful();
        self::assertSame(['project_id' => $this->website->id(), 'hourly_rate' => null], $this->json()['data']);

        $this->send('PUT', $this->path(), ['amount' => ' 1500.5 ', 'currency' => 'CZK'], $this->ownerToken);

        self::assertResponseIsSuccessful();
        $rate = ['project_id' => $this->website->id(), 'hourly_rate' => ['amount_minor' => 150050, 'currency' => 'CZK', 'minor_units' => 2]];
        self::assertSame($rate, $this->json()['data']);
        $this->get($this->path(), secret: $this->ownerToken);
        self::assertSame($rate, $this->json()['data']);
        self::assertEquals(Money::of('1500.50', Currency::of('CZK')), $this->settings()->hourlyRate($this->reloaded()));

        $this->send('PUT', $this->path(), ['amount' => null], $this->ownerToken);

        self::assertResponseIsSuccessful();
        self::assertNull($this->at('data', 'hourly_rate'));
        self::assertNull($this->settings()->hourlyRate($this->reloaded()));
    }

    public function testZeroIsARateAndAnotherCurrencyIsAccepted(): void
    {
        $this->send('PUT', $this->path(), ['amount' => '0', 'currency' => 'EUR'], $this->ownerToken);

        self::assertResponseIsSuccessful();
        self::assertSame(['amount_minor' => 0, 'currency' => 'EUR', 'minor_units' => 2], $this->at('data', 'hourly_rate'));
    }

    public function testMcpAnswersAsRest(): void
    {
        $set = $this->mcpTool('foresi_set_project_hourly_rate', ['project_id' => $this->website->id(), 'amount' => '1200', 'currency' => 'CZK', 'idempotency_key' => 'rate-1']);
        self::assertFalse($set['isError'] ?? false, json_encode($set, \JSON_THROW_ON_ERROR));
        $read = $this->mcpTool('foresi_get_project_hourly_rate', ['project_id' => $this->website->id()]);

        $this->get($this->path(), secret: $this->ownerToken);
        self::assertSame($this->json()['data'], self::in($set, 'structuredContent', 'data'));
        self::assertSame($this->json()['data'], self::in($read, 'structuredContent', 'data'));
        self::assertSame(['amount_minor' => 120000, 'currency' => 'CZK', 'minor_units' => 2], $this->at('data', 'hourly_rate'));
    }

    public function testTheChangeIsAuditedAsTheToken(): void
    {
        $this->send('PUT', $this->path(), ['amount' => '900', 'currency' => 'CZK'], $this->ownerToken);
        self::assertResponseIsSuccessful();

        $entries = $this->em()->getRepository(AuditEntry::class)->findBy(['entityClass' => ProjectTimeSetting::class]);
        self::assertNotEmpty($entries);
        self::assertSame([ActorKind::ApiToken, $this->owner->id()], [$entries[0]->actorKind(), $entries[0]->userId()]);
    }

    public function testARetryWithTheSameKeyActsOnce(): void
    {
        $this->put(['amount' => '1000', 'currency' => 'CZK'], 'rate-key');
        self::assertResponseIsSuccessful();
        $first = $this->json()['data'];
        $this->as(fn () => $this->settings()->setHourlyRate($this->website->id(), Money::of('700', Currency::of('CZK'))));

        $this->put(['amount' => '1000', 'currency' => 'CZK'], 'rate-key');

        self::assertResponseIsSuccessful();
        self::assertSame('true', $this->client->getResponse()->headers->get('Idempotent-Replayed'));
        self::assertSame($first, $this->json()['data']);
        self::assertEquals(Money::of('700', Currency::of('CZK')), $this->settings()->hourlyRate($this->reloaded()));
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $problem
     */
    #[DataProvider('invalidRates')]
    public function testASetNamesTheFieldItRefuses(array $body, array $problem): void
    {
        $this->send('PUT', $this->path(), $body, $this->ownerToken);

        $this->assertProblem(400, 'invalid_parameter', $problem);
        self::assertNull($this->settings()->hourlyRate($this->reloaded()));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, string>}>
     */
    public static function invalidRates(): iterable
    {
        yield 'negative' => [['amount' => '-1', 'currency' => 'CZK'], ['parameter' => 'amount', 'reason' => 'amount_invalid']];
        yield 'three decimals' => [['amount' => '10.555', 'currency' => 'CZK'], ['parameter' => 'amount', 'reason' => 'amount_invalid']];
        yield 'not a number' => [['amount' => 'a lot', 'currency' => 'CZK'], ['parameter' => 'amount', 'reason' => 'amount_invalid']];
        yield 'an unknown currency' => [['amount' => '1000', 'currency' => 'XYZ'], ['parameter' => 'currency', 'reason' => 'currency_unknown']];
        yield 'no currency' => [['amount' => '1000'], ['parameter' => 'currency', 'reason' => 'currency_unknown']];
        yield 'no amount' => [['currency' => 'CZK'], ['parameter' => 'amount']];
    }

    public function testAnArchivedProjectKeepsItsRate(): void
    {
        $this->as(fn () => $this->service(ManageProjects::class)->archive($this->website->id()));

        $this->send('PUT', $this->path(), ['amount' => '1000', 'currency' => 'CZK'], $this->ownerToken);

        $this->assertProblem(409, 'archived');
        $this->get($this->path(), secret: $this->ownerToken);
        self::assertResponseIsSuccessful();
    }

    public function testAnUnknownProjectIsNotFound(): void
    {
        $this->get('/api/v1/projects/0192f1a4-0000-7000-8000-000000000000/hourly-rate', secret: $this->ownerToken);
        $this->assertProblem(404, 'not_found');
        $this->send('PUT', '/api/v1/projects/0192f1a4-0000-7000-8000-000000000000/hourly-rate', ['amount' => '1', 'currency' => 'CZK'], $this->ownerToken);
        $this->assertProblem(404, 'not_found');
    }

    public function testAMemberNeitherReadsNorSetsIt(): void
    {
        $this->as(fn () => $this->settings()->setHourlyRate($this->website->id(), Money::of('1000', Currency::of('CZK'))));
        $member = $this->issued([ApiScope::from('hourly_rates:write'), ApiScope::from('projects:write')]);

        $this->get($this->path(), secret: $member);
        $this->assertProblem(403, 'owner_only');
        // Refused before its values are read, so it learns nothing of the rules.
        $this->send('PUT', $this->path(), ['amount' => '-1', 'currency' => 'XYZ'], $member);
        $this->assertProblem(403, 'owner_only');

        // The project itself never carries a rate.
        $this->get('/api/v1/projects/'.$this->website->id(), secret: $member);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('hourly', (string) $this->client->getResponse()->getContent());
        self::assertEquals(Money::of('1000', Currency::of('CZK')), $this->settings()->hourlyRate($this->reloaded()));
    }

    public function testAGuestIsRefused(): void
    {
        $guest = $this->issued([ApiScope::from('hourly_rates:write')]);
        $membership = $this->membershipOf($this->user);
        $membership->changeRole(Role::Guest, $this->em()->find(Party::class, $this->customerId));
        $this->em()->flush();

        $this->get($this->path(), secret: $guest);
        self::assertContains($this->client->getResponse()->getStatusCode(), [401, 403, 404]);
        $this->send('PUT', $this->path(), ['amount' => '1', 'currency' => 'CZK'], $guest);
        self::assertContains($this->client->getResponse()->getStatusCode(), [401, 403, 404]);
        self::assertNull($this->settings()->hourlyRate($this->reloaded()));
    }

    public function testATokenWithoutTheScopeIsRefused(): void
    {
        // The project's own scope does not reach its price.
        $projects = $this->token([ApiScope::from('projects:write')]);
        $this->get($this->path(), secret: $projects);
        $this->assertProblem(403, 'insufficient_scope');
        $this->send('PUT', $this->path(), ['amount' => '1', 'currency' => 'CZK'], $projects);
        $this->assertProblem(403, 'insufficient_scope');

        $reader = $this->token([ApiScope::from('hourly_rates:read')]);
        $this->get($this->path(), secret: $reader);
        self::assertResponseIsSuccessful();
        $this->send('PUT', $this->path(), ['amount' => '1', 'currency' => 'CZK'], $reader);
        $this->assertProblem(403, 'insufficient_scope');

        self::assertNull($this->settings()->hourlyRate($this->reloaded()));
    }

    public function testTheToolsAreListedOnlyWithTheScope(): void
    {
        $tools = self::in($this->mcpRequest('tools/list'), 'result', 'tools');
        self::assertIsArray($tools);
        $names = array_map(static fn (mixed $tool): mixed => self::in($tool, 'name'), $tools);
        self::assertContains('foresi_get_project_hourly_rate', $names);
        self::assertContains('foresi_set_project_hourly_rate', $names);
    }

    private function path(): string
    {
        return '/api/v1/projects/'.$this->website->id().'/hourly-rate';
    }

    /**
     * @param list<ApiScope> $scopes
     */
    private function token(array $scopes): string
    {
        return $this->flushed(fn (): string => self::getContainer()->get(ManageApiTokens::class)->issueAsOperator($this->owner->id(), 'Rates', $scopes)->secret);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function put(array $body, string $key): void
    {
        $this->client->request('PUT', $this->path(), server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->ownerToken,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_IDEMPOTENCY_KEY' => $key,
        ], content: json_encode($body, \JSON_THROW_ON_ERROR));
    }

    private function settings(): ProjectTimeSettings
    {
        return $this->service(ProjectTimeSettings::class);
    }

    private function reloaded(): Project
    {
        $this->em()->clear();
        $project = $this->em()->find(Project::class, $this->website->id());
        self::assertInstanceOf(Project::class, $project);

        return $project;
    }
}
