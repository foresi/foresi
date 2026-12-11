<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Moneta\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Country\CountryBundle;
use Foresi\Identity\Domain\Role;
use Foresi\Moneta\Application\Api\MonetaAccountInfo;
use Foresi\Moneta\Application\MonetaAccounts;
use Foresi\Moneta\Application\MonetaConnections;
use Foresi\Moneta\Application\MonetaFailure;
use Foresi\Moneta\Domain\MonetaAccount;
use Foresi\Moneta\Domain\MonetaConnection;
use Foresi\Moneta\Infrastructure\Http\HttpMonetaClient;
use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\FirmBankAccount;
use Foresi\Party\Domain\LegalEntity;
use Foresi\Party\Domain\RegistrationNumber;
use Foresi\Party\Domain\VatStatus;
use Foresi\Shared\Domain\Currency;
use Foresi\Tests\Identity\Support\SignedInBrowser;
use Foresi\Tests\Moneta\Support\FakeMonetaClient;
use Foresi\Tests\Party\Support\FirmAccounts;
use Foresi\Tests\Support\Scalars;
use Foresi\Ui\Contract\Dialog\DialogRequest;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\RouterInterface;

/**
 * The MONETA page in Settings › Connections, for the owners: the connections with their accounts, the
 * dialogs that connect and replace a token, the confirmed disconnect and the switch of an account.
 * The token is typed once and is never in a page, a flash message or a form that comes back.
 */
final class MonetaControllerTest extends WebTestCase
{
    private const string TOKEN = 'plain-token-value-0123456789';
    private const string IBAN = 'CZ6508000000192000145399';
    private const string OTHER_IBAN = 'CZ5508000000001234567899';

    private KernelBrowser $client;
    private SignedInBrowser $browser;
    private FakeMonetaClient $bank;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->browser = new SignedInBrowser($this->client, self::getContainer()->get(EntityManagerInterface::class));
        $this->bank = new FakeMonetaClient();
        self::getContainer()->set(HttpMonetaClient::class, $this->bank);
    }

    public function testTheRoutesAreUnderSettingsConnections(): void
    {
        $routes = self::getContainer()->get(RouterInterface::class)->getRouteCollection();

        foreach ([
            'app_moneta' => ['/settings/connections/moneta', ['GET']],
            'app_moneta_connect' => ['/settings/connections/moneta/connect', ['GET', 'POST']],
            'app_moneta_replace' => ['/settings/connections/moneta/{id}/replace', ['GET', 'POST']],
            'app_moneta_disconnect' => ['/settings/connections/moneta/{id}/disconnect', ['POST']],
            'app_moneta_account_sync' => ['/settings/connections/moneta/accounts/{id}/sync', ['POST']],
        ] as $name => [$path, $methods]) {
            $route = $routes->get($name);
            self::assertNotNull($route, $name);
            self::assertSame($path, $route->getPath(), $name);
            self::assertSame($methods, $route->getMethods(), $name);
        }
        self::assertNull($routes->get('moneta_connections'), 'The placeholder route is gone.');
    }

    public function testAMemberGetsForbidden(): void
    {
        $this->signedIn(Role::Member);
        $connection = $this->connection();

        foreach ([
            ['GET', '/settings/connections/moneta'],
            ['GET', '/settings/connections/moneta/connect'],
            ['POST', '/settings/connections/moneta/connect'],
            ['GET', '/settings/connections/moneta/'.$connection->id().'/replace'],
            ['POST', '/settings/connections/moneta/'.$connection->id().'/replace'],
            ['POST', '/settings/connections/moneta/'.$connection->id().'/disconnect'],
            ['POST', '/settings/connections/moneta/accounts/'.$this->account($connection)->id().'/sync'],
        ] as [$method, $url]) {
            $this->client->request($method, $url, ['_token' => 'x']);
            self::assertResponseStatusCodeSame(403, $method.' '.$url);
        }
        self::assertSame([], $this->bank->tokens, 'The bank was not asked.');
    }

    public function testTheSettingsMenuMarksMonetaOnItsPage(): void
    {
        $this->signedIn(Role::Owner);

        $crawler = $this->client->request('GET', '/settings/connections/moneta');

        self::assertSame('page', $crawler->filter('nav a[href="/settings/connections/moneta"]')->first()->attr('aria-current'));
    }

    public function testWithoutAConnectionThePageOffersToConnectInADialog(): void
    {
        $this->signedIn(Role::Owner);

        $crawler = $this->client->request('GET', '/settings/connections/moneta');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('main #moneta-connect[data-dialog][aria-haspopup="dialog"]'), 'The action is in the header.');
        self::assertSelectorTextContains('main', 'No MONETA token yet');
    }

    public function testConnectingShowsTheAccounts(): void
    {
        $this->signedIn(Role::Owner);
        $this->bank->expiry = new \DateTimeImmutable('2027-03-01 10:00:00');
        $this->bank->accounts = [new MonetaAccountInfo('A1', self::IBAN, Currency::of('CZK'), 'Business account', 'Example Firm s.r.o.')];
        $form = $this->dialogForm('/settings/connections/moneta/connect');

        $this->client->request('POST', '/settings/connections/moneta/connect', ['label' => 'Main', 'token' => self::TOKEN] + $form);
        self::assertResponseRedirects('/settings/connections/moneta');
        $crawler = $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Main');
        self::assertSelectorTextContains('main', 'Token valid until 2027-03-01');
        $row = $crawler->filter('main table tbody tr')->first()->text();
        self::assertStringContainsString('CZ65 0800 0000 1920 0014 5399', $row);
        self::assertStringContainsString('CZK', $row);
        self::assertStringContainsString('Business account', $row);
        self::assertCount(1, $this->connections());
        self::assertSame([self::TOKEN], array_values(array_unique($this->bank->tokens)));
    }

    public function testARejectedTokenShowsTheErrorAndKeepsTheLabelButNotTheToken(): void
    {
        $this->signedIn(Role::Owner);
        $this->bank->failure = MonetaFailure::rejected();
        $form = $this->dialogForm('/settings/connections/moneta/connect');

        $crawler = $this->dialogPost('/settings/connections/moneta/connect', ['label' => 'Main', 'token' => self::TOKEN] + $form);

        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $crawler->filter('dialog#dialog-page'));
        self::assertStringContainsString('MONETA did not accept this token', $crawler->filter('#token-error')->text());
        self::assertSame('Main', $crawler->filter('#label')->attr('value'));
        $token = $crawler->filter('#token');
        self::assertSame('password', $token->attr('type'));
        self::assertSame('off', $token->attr('autocomplete'));
        self::assertTrue(null === $token->attr('value') || '' === $token->attr('value'), 'The token is not echoed back.');
        self::assertSame([], $this->connections());
    }

    public function testABankThatIsDownAndAMissingKeyAreSaidInTheDialog(): void
    {
        $this->signedIn(Role::Owner);
        $this->bank->failure = MonetaFailure::unavailable();
        $form = $this->dialogForm('/settings/connections/moneta/connect');

        $crawler = $this->dialogPost('/settings/connections/moneta/connect', ['label' => 'Main', 'token' => self::TOKEN] + $form);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('MONETA could not be reached', $crawler->filter('dialog [data-error-summary]')->text());
        self::assertSame([], $this->connections());
    }

    public function testAnEmptyLabelAndAnEmptyTokenAreAskedFor(): void
    {
        $this->signedIn(Role::Owner);
        $form = $this->dialogForm('/settings/connections/moneta/connect');

        $crawler = $this->dialogPost('/settings/connections/moneta/connect', ['label' => ' ', 'token' => ''] + $form);

        self::assertResponseStatusCodeSame(422);
        self::assertGreaterThan(0, $crawler->filter('#label-error')->count());
        self::assertGreaterThan(0, $crawler->filter('#token-error')->count());
        self::assertSame([], $this->bank->tokens, 'The bank was not asked.');
    }

    public function testAForgedTokenIsRefused(): void
    {
        $this->signedIn(Role::Owner);

        $this->client->request('POST', '/settings/connections/moneta/connect', ['label' => 'Main', 'token' => self::TOKEN, '_token' => 'forged']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->bank->tokens);
    }

    public function testTheTokenIsNeverInTheRenderedPage(): void
    {
        $this->signedIn(Role::Owner);
        $this->bank->expiry = new \DateTimeImmutable('2027-03-01');
        $this->bank->accounts = [new MonetaAccountInfo('A1', self::IBAN, Currency::of('CZK'), null, null)];
        $form = $this->dialogForm('/settings/connections/moneta/connect');

        foreach ([MonetaFailure::rejected(), MonetaFailure::unavailable()] as $failure) {
            $this->bank->failure = $failure;
            $this->dialogPost('/settings/connections/moneta/connect', ['label' => 'Main', 'token' => self::TOKEN] + $form);
            self::assertResponseStatusCodeSame(422);
            self::assertStringNotContainsString(self::TOKEN, (string) $this->client->getResponse()->getContent(), 'The form that comes back.');
        }

        $this->bank->failure = null;
        $this->client->request('POST', '/settings/connections/moneta/connect', ['label' => 'Main', 'token' => self::TOKEN] + $form);
        $this->client->followRedirect();
        self::assertStringNotContainsString(self::TOKEN, (string) $this->client->getResponse()->getContent(), 'The page after connecting, with its flash message.');

        $connection = $this->connections()[0];
        foreach (['/settings/connections/moneta', '/settings/connections/moneta/'.$connection->id().'/replace', '/settings/connections/moneta/connect'] as $url) {
            $this->client->request('GET', $url);
            self::assertStringNotContainsString(self::TOKEN, (string) $this->client->getResponse()->getContent(), $url);
            self::assertStringNotContainsString($connection->sealedToken(), (string) $this->client->getResponse()->getContent(), $url.' (sealed)');
        }
    }

    public function testReplacingATokenKeepsTheConnectionAndShowsTheNewExpiry(): void
    {
        $this->signedIn(Role::Owner);
        $connection = $this->connection();
        $this->bank->expiry = new \DateTimeImmutable('2027-06-30 10:00:00');
        $this->bank->accounts = [new MonetaAccountInfo('A1', self::IBAN, Currency::of('CZK'), 'Business account', 'Example Firm s.r.o.')];
        $url = '/settings/connections/moneta/'.$connection->id().'/replace';
        $form = $this->dialogForm($url);

        $this->client->request('POST', $url, ['token' => 'new-token-value-9876543210'] + $form);
        self::assertResponseRedirects('/settings/connections/moneta');
        $this->client->followRedirect();

        self::assertSelectorTextContains('main', 'Token valid until 2027-06-30');
        self::assertCount(1, $this->connections());
        self::assertStringNotContainsString('new-token-value-9876543210', (string) $this->client->getResponse()->getContent());
    }

    public function testTheExpiryIsTheDayInTheZoneOfTheInstance(): void
    {
        if (!class_exists(CountryBundle::class)) {
            self::markTestSkipped('The zone of a Czech firm is the country module\'s, which is not installed.');
        }
        $this->signedIn(Role::Owner);
        $this->connection(expires: '2027-03-05 23:30:00');

        $this->client->request('GET', '/settings/connections/moneta');

        self::assertSelectorTextContains('main', 'Token valid until 2027-03-06', 'stored in UTC, shown in Europe/Prague of the Czech firm');
    }

    public function testAnUnknownConnectionIsNotFound(): void
    {
        $this->signedIn(Role::Owner);

        $this->client->request('GET', '/settings/connections/moneta/0194a4b0-0000-7000-8000-000000000000/replace');

        self::assertResponseStatusCodeSame(404);
    }

    public function testAnUnmatchedAccountLinksToTheNewFirmAccountDialogWithIbanAndCurrency(): void
    {
        $this->signedIn(Role::Owner);
        $this->account($this->connection(), self::OTHER_IBAN, 'EUR');

        $crawler = $this->client->request('GET', '/settings/connections/moneta');

        $link = $crawler->filter('main table a[data-dialog][aria-haspopup="dialog"]');
        self::assertCount(1, $link);
        self::assertSame('Add to the firm\'s accounts', trim($link->text()));
        self::assertSame('/settings/firm/bank/accounts/new?iban='.self::OTHER_IBAN.'&currency=EUR', $link->attr('href'));
        self::assertCount(0, $crawler->filter('main table [data-cell-toggle]'), 'Nothing to switch before the firm has the account.');
    }

    public function testTheSyncSwitchTurnsOn(): void
    {
        $this->signedIn(Role::Owner);
        $this->firmAccount(self::IBAN);
        $account = $this->account($this->connection());
        $crawler = $this->client->request('GET', '/settings/connections/moneta');
        $switch = $crawler->filter('main table [data-cell-toggle]');
        self::assertCount(1, $switch);
        self::assertSame('false', $switch->filter('button')->attr('aria-pressed'));
        self::assertSame('/settings/connections/moneta/accounts/'.$account->id().'/sync', $switch->attr('action'));

        $this->client->submit($switch->form());
        self::assertResponseRedirects('/settings/connections/moneta');
        $crawler = $this->client->followRedirect();

        self::assertSame('true', $crawler->filter('main table [data-cell-toggle] button')->attr('aria-pressed'));
        $this->browser->em()->clear();
        self::assertTrue(self::getContainer()->get(MonetaAccounts::class)->get($account->id())->isSyncEnabled());

        $this->client->submit($crawler->filter('main table [data-cell-toggle]')->form());
        $crawler = $this->client->followRedirect();

        self::assertSame('false', $crawler->filter('main table [data-cell-toggle] button')->attr('aria-pressed'));
        $this->browser->em()->clear();
        self::assertFalse(self::getContainer()->get(MonetaAccounts::class)->get($account->id())->isSyncEnabled());
    }

    public function testTheSwitchIsDisabledWithTheReasonForAnArchivedFirmAccountAndAnUnseenAccount(): void
    {
        $this->signedIn(Role::Owner);
        $firmAccount = $this->firmAccount(self::IBAN);
        $firmAccount->archive(new \DateTimeImmutable('2026-12-01'));
        $this->browser->em()->flush();
        $connection = $this->connection();
        $this->account($connection);
        $this->account($connection, self::OTHER_IBAN, 'CZK')->markUnseen();
        $this->firmAccount(self::OTHER_IBAN);
        $this->browser->em()->flush();

        $crawler = $this->client->request('GET', '/settings/connections/moneta');

        self::assertCount(0, $crawler->filter('main table [data-cell-toggle]'));
        $hints = $crawler->filter('main table tbody [data-icon-cell]')->each(static fn ($cell): string => (string) $cell->attr('title'));
        self::assertContains('The firm account is archived. Restore it first.', $hints);
        self::assertContains('The token no longer sees this account.', $hints);
        self::assertStringContainsString('Unavailable', $crawler->filter('main table tbody')->text());
    }

    public function testASyncTheBankRefusesIsSaidOnThePage(): void
    {
        $this->signedIn(Role::Owner);
        $account = $this->account($this->connection());
        $token = Scalars::text($this->dialogForm('/settings/connections/moneta/connect')['_token']);

        $this->client->request('POST', '/settings/connections/moneta/accounts/'.$account->id().'/sync', ['_token' => $token, 'sync' => '1']);
        $this->client->followRedirect();

        self::assertSelectorTextContains('main', 'not a bank account of the firm');
        $this->browser->em()->clear();
        self::assertFalse(self::getContainer()->get(MonetaAccounts::class)->get($account->id())->isSyncEnabled());
    }

    public function testTheErrorOfAnAccountIsInItsRowInWords(): void
    {
        $this->signedIn(Role::Owner);
        $this->firmAccount(self::IBAN);
        $this->firmAccount(self::OTHER_IBAN);
        $connection = $this->connection();
        $failing = $this->account($connection);
        $failing->enableSync(new \DateTimeImmutable('2026-12-01'));
        $failing->failed(MonetaFailure::UNAVAILABLE, 'MONETA cannot be reached.', new \DateTimeImmutable('2026-12-07 09:00:00'));
        $refused = $this->account($connection, self::OTHER_IBAN, 'CZK');
        $refused->enableSync(new \DateTimeImmutable('2026-12-01'));
        $refused->failed('refused', 'The statement is for another account.', new \DateTimeImmutable('2026-12-07 09:00:00'));
        $this->browser->em()->flush();

        $crawler = $this->client->request('GET', '/settings/connections/moneta');

        $alerts = $crawler->filter('main table tbody [data-row-alert]')->each(static fn (Crawler $alert): string => trim($alert->text()));
        self::assertContains('MONETA could not be reached. It is tried again within the hour.', $alerts);
        self::assertContains('The statement is for another account.', $alerts, 'an error without its own words shows as stored');
    }

    public function testAnAccountSwitchedOnWhoseFirmAccountIsArchivedSaysWhyNothingIsDownloaded(): void
    {
        $this->signedIn(Role::Owner);
        $firmAccount = $this->firmAccount(self::IBAN);
        $account = $this->account($this->connection());
        $account->enableSync(new \DateTimeImmutable('2026-12-01'));
        $firmAccount->archive(new \DateTimeImmutable('2026-12-05'));
        $this->browser->em()->flush();

        $crawler = $this->client->request('GET', '/settings/connections/moneta');

        self::assertSame('The firm account is archived, so no movements are downloaded. Restore it, or stop downloading.', trim($crawler->filter('main table tbody [data-row-alert]')->text()));
        self::assertCount(1, $crawler->filter('main table [data-cell-toggle]'), 'it can still be switched off');
    }

    public function testTheErrorOfAConnectionIsOnItsCardInWords(): void
    {
        $this->signedIn(Role::Owner);
        $connection = $this->connection();
        $connection->reject(MonetaFailure::REJECTED, 'MONETA refused the access token.', new \DateTimeImmutable('2026-12-07 09:00:00'));
        $this->browser->em()->flush();

        $crawler = $this->client->request('GET', '/settings/connections/moneta');

        self::assertSame('MONETA did not accept the token. Enter a new one.', trim($crawler->filter('[data-moneta-connection] [data-moneta-error]')->text()));
    }

    public function testAnExpiredConnectionSaysSoOnItsCard(): void
    {
        $this->signedIn(Role::Owner);
        $connection = $this->connection();
        $connection->expire(new \DateTimeImmutable('2026-12-07 09:00:00'));
        $this->browser->em()->flush();

        $crawler = $this->client->request('GET', '/settings/connections/moneta');

        self::assertSame('The token has expired. Enter a new one.', trim($crawler->filter('[data-moneta-connection] [data-moneta-error]')->text()));
    }

    public function testDisconnectAsksForConfirmation(): void
    {
        $this->signedIn(Role::Owner);
        $connection = $this->connection();
        $crawler = $this->client->request('GET', '/settings/connections/moneta');

        $form = $crawler->filter('main form[action="/settings/connections/moneta/'.$connection->id().'/disconnect"]');
        self::assertCount(1, $form);
        self::assertSame('confirm-submit', $form->attr('data-controller'));
        self::assertStringContainsString('Main', Scalars::text($form->attr('data-confirm-title')));
        self::assertNotSame('', Scalars::text($form->attr('data-confirm-text')));
        self::assertSame('danger', $form->attr('data-confirm-tone'));

        $this->client->submit($form->form());
        self::assertResponseRedirects('/settings/connections/moneta');
        $this->client->followRedirect();

        self::assertSame([], $this->connections());
        self::assertSelectorTextContains('main', 'Disconnected');
    }

    public function testTheHeaderOfAConnectionHasTheActions(): void
    {
        $this->signedIn(Role::Owner);
        $connection = $this->connection();

        $crawler = $this->client->request('GET', '/settings/connections/moneta');

        $replace = $crawler->filter('main a[href="/settings/connections/moneta/'.$connection->id().'/replace"]');
        self::assertCount(1, $replace);
        self::assertNotNull($replace->attr('data-dialog'));
        self::assertSelectorTextContains('main', 'Token valid until');
    }

    private function signedIn(Role $role): void
    {
        $this->browser->seed('en', $role);
        $this->browser->signIn();
        $em = $this->browser->em();
        $em->persist(new LegalEntity('Example Firm s.r.o.', new RegistrationNumber('CZ', '12345695'), null, new Address('Example Street 1', 'Example City', '100 00', 'CZ'), VatStatus::NotRegistered, ''));
        $em->flush();
    }

    private function firmAccount(string $iban): FirmBankAccount
    {
        $account = FirmAccounts::add($this->browser->em(), $iban);
        $this->browser->em()->flush();

        return $account;
    }

    private function connection(string $expires = '2027-03-01'): MonetaConnection
    {
        $connection = new MonetaConnection('Main', 'sealed-token', new \DateTimeImmutable($expires, new \DateTimeZone('UTC')), 'user-1', new \DateTimeImmutable('2026-12-01'));
        self::getContainer()->get(MonetaConnections::class)->add($connection);
        $this->browser->em()->flush();

        return $connection;
    }

    private function account(MonetaConnection $connection, string $iban = self::IBAN, string $currency = 'CZK'): MonetaAccount
    {
        $account = new MonetaAccount($connection, 'A-'.$iban, $iban, Currency::of($currency), 'Business account', 'Example Firm s.r.o.');
        self::getContainer()->get(MonetaAccounts::class)->add($account);
        $this->browser->em()->flush();

        return $account;
    }

    /**
     * @return list<MonetaConnection>
     */
    private function connections(): array
    {
        $this->browser->em()->clear();

        return self::getContainer()->get(MonetaConnections::class)->all();
    }

    /**
     * @return array<string, mixed> the hidden fields of the dialog's form
     */
    private function dialogForm(string $url): array
    {
        $crawler = $this->client->request('GET', $url, server: ['HTTP_'.str_replace('-', '_', strtoupper(DialogRequest::HEADER)) => '1']);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('dialog#dialog-page'));
        $values = [];
        foreach ($crawler->filter('#moneta-form')->form()->getPhpValues() as $name => $value) {
            if (\is_string($name) && !\in_array($name, ['label', 'token'], true)) {
                $values[$name] = $value;
            }
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function dialogPost(string $url, array $values): Crawler
    {
        return $this->client->request('POST', $url, $values, server: ['HTTP_'.str_replace('-', '_', strtoupper(DialogRequest::HEADER)) => '1', 'HTTP_ACCEPT' => 'application/json, text/html']);
    }
}
