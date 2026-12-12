<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\CashFlow\Infrastructure;

use Foresi\CashFlow\Application\CreatePlannedItemInput;
use Foresi\CashFlow\Application\PlannedItemWrites;
use Foresi\CashFlow\Application\Scenarios;
use Foresi\CashFlow\Domain\Scenario;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\User;
use Foresi\Identity\Infrastructure\Security\SecurityUser;
use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\LegalEntity;
use Foresi\Party\Domain\RegistrationNumber;
use Foresi\Party\Domain\VatStatus;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Foresi\Tests\Party\Support\FirmAccounts;
use Foresi\Ui\Contract\Dialog\DialogRequest;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The Scenarios dialog of the Cash flow page: each change comes back to the
 * dialog with its message and marks it to load the page again once it closes.
 */
final class ScenarioControllerTest extends WebTestCase
{
    private const string DIALOG = 'HTTP_X_FORESI_DIALOG';

    private KernelBrowser $client;
    private SignedInBrowser $browser;
    private User $user;

    protected function setUp(): void
    {
        Clock::set(new MockClock('2026-11-19 10:00:00', 'UTC'));
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->browser = new SignedInBrowser($this->client, self::getContainer()->get('doctrine.orm.entity_manager'));
        self::assertSame(self::DIALOG, 'HTTP_'.str_replace('-', '_', strtoupper(DialogRequest::HEADER)));
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testTheCashFlowMenuOpensTheScenariosWithTheMainPlanAndItsItems(): void
    {
        $this->signedIn();
        $this->plan('Office rent');
        $this->plan('Internet');

        $page = $this->client->request('GET', '/cash-flow');
        self::assertSame('/cash-flow/scenarios', $page->filter('[data-cash-flow-scenarios]')->attr('href'));

        $crawler = $this->open();

        $row = $crawler->filter('[data-scenario]');
        self::assertCount(1, $row);
        self::assertSame('Main plan', $row->filter('[data-scenario-name]')->text());
        self::assertCount(1, $row->filter('[data-scenario-main]'));
        self::assertSame('2 planned items', $row->filter('[data-scenario-items]')->text());
        // The main one is not deleted, made main again nor moved.
        self::assertCount(0, $row->filter('[data-scenario-delete], [data-scenario-make-main], [data-scenario-move]'));
        self::assertSame('0', $crawler->filter('dialog#dialog-page')->attr('data-dialog-reload'));
    }

    public function testAScenarioIsAddedEmptyOrWithTheItemsOfAnother(): void
    {
        $this->signedIn();
        $this->plan('Office rent');
        $main = $this->scenarios()->main();

        $empty = $this->post('/cash-flow/scenarios', ['name' => '  Lean month ', 'copyFrom' => '']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('The scenario Lean month is added.', $empty->filter('[data-scenario-messages]')->text());
        self::assertSame('1', $empty->filter('dialog#dialog-page')->attr('data-dialog-reload'));
        self::assertSame('no planned items', $empty->filter('[data-scenario]')->eq(1)->filter('[data-scenario-items]')->text());

        $copy = $this->post('/cash-flow/scenarios', ['name' => 'Must pay', 'copyFrom' => $main->id()]);
        self::assertSame(['Main plan', 'Lean month', 'Must pay'], $copy->filter('[data-scenario-name]')->each(static fn (Crawler $name): string => $name->text()));
        self::assertSame('1 planned item', $copy->filter('[data-scenario]')->eq(2)->filter('[data-scenario-items]')->text());
        // Copy from offers every scenario, and the row's Copy names the copy after it.
        self::assertSame(['', $main->id()], \array_slice($copy->filter('#scenario-new-copy option')->each(static fn (Crawler $option): string => (string) $option->attr('value')), 0, 2));
        self::assertSame('Must pay – copy', $copy->filter('[data-scenario]')->eq(2)->filter('[data-scenario-copy]')->closest('form')?->filter('input[name="name"]')->attr('value'));
    }

    public function testANewScenarioNeedsAFreeName(): void
    {
        $this->signedIn();
        $this->scenario('Must pay');

        $none = $this->post('/cash-flow/scenarios', ['name' => '  ', 'copyFrom' => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Enter a name for the scenario.', $none->filter('[data-scenario-new]')->text());

        $taken = $this->post('/cash-flow/scenarios', ['name' => 'MUST PAY', 'copyFrom' => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Another scenario has this name.', $taken->filter('[data-scenario-new]')->text());
        self::assertSame('MUST PAY', $taken->filter('#scenario-new-name')->attr('value'));

        $unknown = $this->post('/cash-flow/scenarios', ['name' => 'Lean', 'copyFrom' => '0190a3c4-0000-7000-8000-000000000000']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('This scenario no longer exists.', $unknown->filter('[data-scenario-new]')->text());
        self::assertCount(2, $this->scenarios()->all());
    }

    public function testAScenarioIsRenamedAndTheUnnamedMainPlanKeepsItsName(): void
    {
        $this->signedIn();
        $main = $this->scenarios()->main();
        $life = $this->scenario('Life');

        $kept = $this->post('/cash-flow/scenarios/'.$main->id().'/rename', ['name' => ' ']);
        self::assertCount(0, $kept->filter('[data-scenario-messages]'));
        self::assertNull($this->scenarios()->main()->name());

        $renamed = $this->post('/cash-flow/scenarios/'.$life->id().'/rename', ['name' => 'Everyday life']);
        self::assertStringContainsString('The scenario is renamed to Everyday life.', $renamed->filter('[data-scenario-messages]')->text());
        self::assertSame('Everyday life', $renamed->filter('[data-scenario-name]')->eq(1)->text());

        $taken = $this->post('/cash-flow/scenarios/'.$main->id().'/rename', ['name' => 'everyday LIFE']);
        self::assertStringContainsString('Another scenario has this name.', $taken->filter('[data-scenario-messages]')->text());
        self::assertSame('0', $taken->filter('dialog#dialog-page')->attr('data-dialog-reload'));
    }

    public function testScenariosMoveAndAnotherBecomesMain(): void
    {
        $this->signedIn();
        $main = $this->scenarios()->main();
        $lean = $this->scenario('Lean');
        $this->scenario('Hire');

        $top = $this->post('/cash-flow/scenarios/'.$main->id().'/move', ['direction' => 'up']);
        self::assertCount(0, $top->filter('[data-scenario-messages]'), 'The first one goes no higher.');

        $up = $this->post('/cash-flow/scenarios/'.$lean->id().'/move', ['direction' => 'up']);
        self::assertStringContainsString('The scenario Lean is moved.', $up->filter('[data-scenario-messages]')->text());
        self::assertSame(['Lean', 'Main plan', 'Hire'], $up->filter('[data-scenario-name]')->each(static fn (Crawler $name): string => $name->text()));
        self::assertCount(0, $up->filter('[data-scenario]')->eq(0)->filter('[data-scenario-move="up"]'));
        self::assertCount(1, $up->filter('[data-scenario]')->eq(0)->filter('[data-scenario-move="down"]'));
        self::assertCount(0, $up->filter('[data-scenario]')->eq(2)->filter('[data-scenario-move="down"]'));

        $down = $this->post('/cash-flow/scenarios/'.$lean->id().'/move', ['direction' => 'down']);
        self::assertSame(['Main plan', 'Lean', 'Hire'], $down->filter('[data-scenario-name]')->each(static fn (Crawler $name): string => $name->text()));
        $bottom = $this->post('/cash-flow/scenarios/'.$lean->id().'/move', ['direction' => 'down']);
        $last = $this->post('/cash-flow/scenarios/'.$lean->id().'/move', ['direction' => 'down']);
        self::assertSame(['Main plan', 'Hire', 'Lean'], $bottom->filter('[data-scenario-name]')->each(static fn (Crawler $name): string => $name->text()));
        self::assertCount(0, $last->filter('[data-scenario-messages]'), 'The last one goes no lower.');

        $made = $this->post('/cash-flow/scenarios/'.$lean->id().'/main', []);
        self::assertStringContainsString('The main scenario is now Lean.', $made->filter('[data-scenario-messages]')->text());
        self::assertCount(1, $made->filter('[data-scenario]')->eq(2)->filter('[data-scenario-main]'));
        self::assertSame($lean->id(), $this->scenarios()->main()->id());
    }

    public function testAScenarioIsDeletedButNotTheMainOne(): void
    {
        $this->signedIn();
        $main = $this->scenarios()->main();
        $lean = $this->scenario('Lean');

        $refused = $this->post('/cash-flow/scenarios/'.$main->id().'/delete', []);
        self::assertStringContainsString('The main scenario cannot be deleted.', $refused->filter('[data-scenario-messages]')->text());

        $deleted = $this->post('/cash-flow/scenarios/'.$lean->id().'/delete', []);
        self::assertStringContainsString('The scenario Lean is deleted.', $deleted->filter('[data-scenario-messages]')->text());
        self::assertCount(1, $deleted->filter('[data-scenario]'));

        $this->post('/cash-flow/scenarios/'.$lean->id().'/delete', []);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAPageGoesBackToTheScenariosAndAGuestIsRefused(): void
    {
        $this->signedIn();
        $lean = $this->scenario('Lean');
        $token = $this->open()->filter('[data-scenario-new] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/cash-flow/scenarios/'.$lean->id().'/rename', ['_token' => $token, 'name' => 'Leaner']);
        self::assertResponseRedirects('/cash-flow/scenarios', 303);
        $page = $this->client->followRedirect();
        self::assertStringContainsString('The scenario is renamed to Leaner.', $page->text());
        self::assertCount(0, $page->filter('dialog#dialog-page'));

        $this->client->request('POST', '/cash-flow/scenarios/'.$lean->id().'/delete', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAGuestManagesNoScenarios(): void
    {
        $this->browser->seed(role: Role::Guest);
        $this->browser->signIn();

        $this->client->request('GET', '/cash-flow/scenarios');

        self::assertResponseStatusCodeSame(403);
    }

    private function open(): Crawler
    {
        $crawler = $this->client->request('GET', '/cash-flow/scenarios', server: [self::DIALOG => '1']);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /**
     * @param array<string, string> $values
     */
    private function post(string $url, array $values): Crawler
    {
        $token = $this->open()->filter('[data-scenario-new] input[name="_token"]')->attr('value');

        return $this->client->request('POST', $url, ['_token' => (string) $token] + $values, server: [self::DIALOG => '1']);
    }

    private function signedIn(): void
    {
        $this->user = $this->browser->seed();
        $this->browser->signIn();
        $em = $this->browser->em();
        $em->persist(new LegalEntity('Example Firm s.r.o.', new RegistrationNumber('CZ', '12345695'), null, new Address('Example Street 1', 'Example City', '100 00', 'CZ'), VatStatus::NotRegistered, ''));
        FirmAccounts::add($em, 'CZ6508000000192000145399');
        $em->flush();
    }

    private function scenarios(): Scenarios
    {
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken(new SecurityUser($this->user->id(), $this->user->email(), 'hash'), 'main', ['ROLE_USER']));

        return self::getContainer()->get(Scenarios::class);
    }

    private function scenario(string $name): Scenario
    {
        return $this->scenarios()->create(new \Foresi\CashFlow\Application\CreateScenarioInput($name));
    }

    private function plan(string $name): void
    {
        $this->scenarios();
        self::getContainer()->get(PlannedItemWrites::class)->create(new CreatePlannedItemInput('out', $name, 'rent', '1000.00', '2026-12-15'));
    }
}
