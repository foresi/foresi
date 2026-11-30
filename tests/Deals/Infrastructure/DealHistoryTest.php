<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Deals\Infrastructure;

use Doctrine\DBAL\Schema\Schema;
use Foresi\Audit\Domain\ActorKind;
use Foresi\Audit\Domain\AuditAction;
use Foresi\Audit\Domain\AuditEntry;
use Foresi\Deals\Application\Api\LoseDealInput;
use Foresi\Deals\Application\Api\ReopenDealInput;
use Foresi\Deals\Application\Api\RestoreDealInput;
use Foresi\Deals\Application\Api\TrashDealInput;
use Foresi\Deals\Application\Api\UpdateDealInput;
use Foresi\Deals\Application\Api\WinDealInput;
use Foresi\Deals\Application\DealWrites;
use Foresi\Deals\Contract\Field\DealExtension;
use Foresi\Deals\Domain\Deal;
use Foresi\Deals\Migrations\Version20261130200000;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\User;
use Foresi\Tests\Deals\Support\SalesScreenTestCase;
use Foresi\Tests\Identity\Support\IdentityFixtures;
use Foresi\Tests\Shared\Fixtures\Field\FixtureNoteFields;
use Foresi\Tests\Shared\Fixtures\Field\LentFields;
use Psr\Log\NullLogger;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The History tab of a deal: its built-in fields by their labels, its custom
 * fields (ADR 0045) by the labels of their definitions, and what happened to it
 * as a whole. Only the staff open it; a deal in the trash keeps it alone.
 */
final class DealHistoryTest extends SalesScreenTestCase
{
    private const array FRAME = ['HTTP_TURBO_FRAME' => 'deal-section-history'];

    public function testTheTabIsTheLastOneAndLoadsTheHistoryInItsFrame(): void
    {
        $page = '/deals/'.$this->newDeal('Roof audit')->id();

        $crawler = $this->client->request('GET', $page.'?tab=history');

        self::assertResponseIsSuccessful();
        self::assertSame('History', trim($crawler->filter('[data-deal-tabs] nav a')->last()->text()));
        self::assertSame($page.'/history', $crawler->filter('[data-deal-section="history"] turbo-frame#deal-section-history')->attr('src'));

        $crawler = $this->client->request('GET', $page.'/history', server: self::FRAME);
        self::assertResponseIsSuccessful();
        self::assertSame(['Example Company: Created the deal'], $this->texts($crawler->filter('turbo-frame#deal-section-history')));
        self::assertStringNotContainsString('<html', (string) $this->client->getResponse()->getContent());

        // Without a frame, or with one no tab has, it is a page that leads back to the deal.
        foreach ([[], ['HTTP_TURBO_FRAME' => '1 "x"']] as $server) {
            $crawler = $this->client->request('GET', $page.'/history', server: $server);
            self::assertCount(1, $crawler->filter('main [data-deal-history]'));
            self::assertCount(1, $crawler->filter('main header nav a[href="'.$page.'"]'));
            self::assertCount(0, $crawler->filter('main turbo-frame[id^="deal-section"]'));
        }
    }

    public function testBuiltInAndCustomFieldsAreToldByTheirLabelsInTheLanguageOfThePerson(): void
    {
        LentFields::lend(self::getContainer(), DealExtension::RECORD);
        $deal = $this->newDeal('Roof audit')->id();
        $stored = $this->deal($deal);
        $stored->describe('Roof inspection', 'Two roofs.', new \DateTimeImmutable());
        $stored->changeClient($this->petra->id(), new \DateTimeImmutable());
        $this->em()->flush();
        $this->custom($deal, ['size' => [null, 'large'], 'code' => ['A', 'B']]);

        self::assertSame([
            'Example Company: Changed test.field.size, test.field.code',
            'Example Company: Changed Title, Notes, Client',
            'Example Company: Created the deal',
        ], $this->texts($this->history($deal)));

        $this->em()->find(User::class, $this->user->id())?->changeLocale('cs');
        $this->em()->flush();
        self::assertSame([
            'Example Company: Změna: test.field.size, test.field.code',
            'Example Company: Změna: Název, Poznámky, Klient',
            'Example Company: Obchod vytvořen',
        ], $this->texts($this->history($deal)));
    }

    public function testOneSaveOfBuiltInAndCustomFieldsIsOneStep(): void
    {
        $deal = $this->newDeal('Roof audit')->id();
        LentFields::lend(self::getContainer(), DealExtension::RECORD);
        $at = new \DateTimeImmutable('2030-01-01 10:00:00');
        $this->em()->persist(new AuditEntry(Deal::class, $deal, AuditAction::Updated, ['ownerUserId' => ['a', 'b'], 'stageId' => ['a', 'b'], 'updatedAt' => ['a', 'b']], $this->user->id(), ActorKind::User, $at));
        // The application's own change, in the second after.
        $this->em()->persist(new AuditEntry(Deal::class, $deal, AuditAction::Updated, ['title' => ['a', 'b']], null, ActorKind::User, $at->modify('+1 second')));
        $this->custom($deal, ['seats' => [1, 2]]);

        self::assertSame(['System: Changed Title', 'Example Company: Changed Owner, Stage, test.field.seats', 'Example Company: Created the deal'], $this->texts($this->history($deal)));
    }

    public function testWhatHappenedBeforeTheModuleTookItsNameIsTold(): void
    {
        require_once \dirname(__DIR__, 3).'/src/Deals/migrations/Version20261130200000.php';
        $deal = $this->newDeal('Roof audit')->id();
        $this->em()->persist(new AuditEntry('Foresi\Sales\Domain\Deal', $deal, AuditAction::Updated, ['title' => ['a', 'b']], $this->user->id(), ActorKind::User, new \DateTimeImmutable('2030-01-01 10:00:00')));
        $this->em()->flush();
        self::assertSame(['Example Company: Created the deal'], $this->texts($this->history($deal)));

        new Version20261130200000($this->em()->getConnection(), new NullLogger())->postUp(new Schema());
        $this->em()->clear();

        self::assertSame(['Example Company: Changed Title', 'Example Company: Created the deal'], $this->texts($this->history($deal)));
    }

    public function testWhatHappenedToTheDealIsTold(): void
    {
        $deal = $this->newDeal('Roof audit')->id();
        $this->actAsOwner();
        $writes = self::getContainer()->get(DealWrites::class);
        $writes->win(new WinDealInput($deal));
        $writes->reopen(new ReopenDealInput($deal));
        $writes->lose(new LoseDealInput($deal, null, 'Too expensive'));
        $writes->trash(new TrashDealInput($deal));
        $writes->restore(new RestoreDealInput($deal));
        // A save that changed nothing of the deal but when it was touched is no step.
        $writes->update(new UpdateDealInput($deal));

        $crawler = $this->history($deal);

        self::assertSame([
            'Example Company: Restored the deal from the trash',
            'Example Company: Moved the deal to the trash',
            'Example Company: Lost the deal',
            'Example Company: Reopened the deal',
            'Example Company: Won the deal',
            'Example Company: Created the deal',
        ], $this->texts($crawler));
    }

    public function testADealInTheTrashKeepsItsHistoryTabAlone(): void
    {
        $deal = $this->newDeal('Roof audit')->id();
        $this->actAsOwner();
        self::getContainer()->get(DealWrites::class)->trash(new TrashDealInput($deal));

        foreach (['', '?tab=activities', '?tab=history'] as $tab) {
            $crawler = $this->client->request('GET', '/deals/'.$deal.$tab);
            self::assertResponseIsSuccessful();
            self::assertSame(['History'], $crawler->filter('[data-deal-tabs] nav a')->each(static fn (Crawler $link): string => trim($link->text())), $tab);
            self::assertSame(['history'], $crawler->filter('[data-deal-section]')->each(static fn (Crawler $section): string => (string) $section->attr('data-deal-section')), $tab);
        }
        self::assertSame('Example Company: Moved the deal to the trash', $this->texts($this->history($deal))[0]);
    }

    public function testAnUnknownDealIsNotFoundAndAGuestIsRefused(): void
    {
        $deal = $this->newDeal('Roof audit')->id();
        $this->client->request('GET', '/deals/0192f1a4-0000-7000-8000-00000000dead/history');
        self::assertResponseStatusCodeSame(404);

        $guest = new User('guest@example.com', password_hash(IdentityFixtures::PASSWORD, \PASSWORD_BCRYPT, ['cost' => 4]), 'Guest Example');
        $this->em()->persist($guest);
        $this->em()->flush();
        $this->browser->fixtures->join($guest, Role::Guest);
        $this->client->getCookieJar()->clear();
        $this->client->submit($this->client->request('GET', '/login')->filter('form button[type="submit"]')->form(['_username' => 'guest@example.com', '_password' => IdentityFixtures::PASSWORD]));

        foreach ([[], self::FRAME] as $server) {
            $this->client->request('GET', '/deals/'.$deal.'/history', server: $server);
            self::assertResponseStatusCodeSame(403);
        }
    }

    private function history(string $deal): Crawler
    {
        $crawler = $this->client->request('GET', '/deals/'.$deal.'/history');
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /**
     * @return list<string>
     */
    private function texts(Crawler $crawler): array
    {
        return $crawler->filter('[data-deal-history] li > span')->each(static fn (Crawler $text): string => trim($text->text()));
    }

    /**
     * A change of custom fields, as the extension of a module records it: the lent
     * ones are kept under their own test-only record.
     *
     * @param array<string, array<mixed>> $changes
     */
    private function custom(string $deal, array $changes): void
    {
        $this->em()->persist(new AuditEntry(FixtureNoteFields::class, $deal, AuditAction::Updated, $changes, $this->user->id(), ActorKind::User, new \DateTimeImmutable('2030-01-01 10:00:00'), null, Deal::class, $deal));
        $this->em()->flush();
    }

    private function deal(string $id): Deal
    {
        return $this->em()->find(Deal::class, $id) ?? throw new \LogicException('Deal.');
    }
}
