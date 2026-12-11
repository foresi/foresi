<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Banking\Infrastructure;

use Foresi\Banking\Contract\MovementDirection;
use Foresi\Banking\Contract\MovementTrust;
use Foresi\Identity\Domain\Role;
use Foresi\Tests\Banking\Support\BankScreenTestCase;
use Foresi\Tests\Support\Scalars;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Marking a movement from its row as a private deposit or withdrawal or as a
 * transfer between accounts, Undo in the flash, and taking the mark back from
 * the row (spec "Owner money and own transfers"). Every write is read back from
 * the database.
 */
final class BankMovementMarkTest extends BankScreenTestCase
{
    public function testAnIncomingMovementIsMarkedAPrivateDepositAndUndoTakesItBack(): void
    {
        $this->signedIn();
        $movement = $this->movement('50000.00', null, trust: MovementTrust::Verified);
        $menu = $this->menu($this->page('/bank'), $movement);
        self::assertContains('Mark as a private deposit', $menu);
        self::assertContains('Mark as a transfer between accounts', $menu);
        self::assertNotContains('Remove the mark', $menu);

        $this->client->submit($this->markForm($this->page('/bank?view=unmatched'), $movement, 'owner_money'));

        self::assertResponseRedirects('/bank?view=unmatched');
        self::assertSame(['owner_money', null], $this->stateOf($movement));
        $crawler = $this->page('/bank?view=unmatched');
        self::assertStringContainsString('Marked as a private deposit.', $crawler->filter('[data-undo]')->text());
        self::assertSame('/bank/movements/'.$movement.'/unmark', $crawler->filter('[data-undo] form')->attr('action'));
        self::assertCount(0, $crawler->filter('main [data-row-actions]'), 'It waits for nobody: the unmatched view drops it.');
        $all = $this->page('/bank');
        self::assertStringContainsString('Private deposit', $all->filter('main tbody tr')->text());
        $menu = $this->menu($all, $movement);
        self::assertSame(['Remove the mark'], array_values(array_filter($menu, static fn (string $label): bool => str_starts_with($label, 'Mark') || str_starts_with($label, 'Remove') || str_starts_with($label, 'Pair'))));

        // The flash shows once; its form still undoes after other pages.
        $this->client->submit($crawler->filter('[data-undo] form')->form());

        self::assertSame(['unmatched', 'no_symbol'], $this->stateOf($movement));
        self::assertStringContainsString('The mark is removed.', $this->page('/bank')->filter('main')->text());
    }

    public function testAnOutgoingMovementIsAPrivateWithdrawalOrATransferAndUnmarkedFromItsRow(): void
    {
        $this->signedIn();
        $movement = $this->movement('34501.43', null, MovementDirection::Outgoing, MovementTrust::Verified);
        $before = $this->stateOf($movement);
        self::assertContains('Mark as a private withdrawal', $this->menu($this->page('/bank'), $movement));

        $this->client->submit($this->markForm($this->page('/bank'), $movement, 'own_transfer'));
        self::assertSame(['own_transfer', null], $this->stateOf($movement));
        self::assertStringContainsString('Marked as a transfer between accounts.', $this->page('/bank')->filter('[data-undo]')->text());

        $this->client->submit($this->page('/bank')->filter('main [data-row-actions] form[action="/bank/movements/'.$movement.'/unmark"]')->form());
        self::assertSame($before, $this->stateOf($movement), 'Back to where it stood when it came in.');
    }

    public function testAMarkedMovementIsNotMarkedAgainAndOneWithoutAMarkIsNotUnmarked(): void
    {
        $this->signedIn();
        $movement = $this->movement('100.00', null);
        $token = Scalars::text($this->page('/bank')->filter('main [data-row-actions] form input[name="_token"]')->first()->attr('value'));

        $this->client->request('POST', '/bank/movements/'.$movement.'/unmark', ['_token' => $token]);
        self::assertResponseRedirects('/bank');
        self::assertStringContainsString('The payment is not marked, or not any more.', $this->page('/bank')->filter('main')->text());

        $this->client->request('POST', '/bank/movements/'.$movement.'/mark', ['_token' => $token, 'mark' => 'owner_money']);
        $this->client->request('POST', '/bank/movements/'.$movement.'/mark', ['_token' => $token, 'mark' => 'own_transfer']);
        self::assertResponseRedirects('/bank');
        self::assertSame(['owner_money', null], $this->stateOf($movement));
        self::assertStringContainsString('This payment cannot be marked', $this->page('/bank')->filter('main')->text());

        $this->client->request('POST', '/bank/movements/'.$movement.'/mark', ['_token' => $token, 'mark' => 'paired']);
        self::assertResponseStatusCodeSame(400);
        $this->client->request('POST', '/bank/movements/'.$movement.'/mark', ['_token' => 'wrong', 'mark' => 'owner_money']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/bank/movements/0198f3a4-0000-7000-8000-000000000001/unmark', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAGuestMarksNothing(): void
    {
        $this->signedIn(Role::Guest);
        $movement = $this->movement('100.00');

        foreach (['/mark', '/unmark'] as $path) {
            $this->client->request('POST', '/bank/movements/'.$movement.$path, ['_token' => 'any', 'mark' => 'owner_money']);
            self::assertResponseStatusCodeSame(403, $path);
        }
        self::assertSame('unmatched', $this->stateOf($movement)[0]);
    }

    /**
     * @return array{string, string|null}
     */
    private function stateOf(string $movement): array
    {
        $row = $this->movementRow($movement);

        return [Scalars::text($row['state']), null === $row['unmatched_reason'] ? null : Scalars::text($row['unmatched_reason'])];
    }

    /**
     * @return list<string> the labels of the row's menu
     */
    private function menu(Crawler $crawler, string $movement): array
    {
        $row = $crawler->filter('main tbody tr')->reduce(static fn (Crawler $tr): bool => 0 < $tr->filter('[href*="'.$movement.'"], form[action*="'.$movement.'"]')->count());
        self::assertCount(1, $row);

        return array_values(array_map(static fn (string $label): string => trim($label), $row->filter('[data-row-actions] [role="menuitem"], [data-row-actions] button, [data-row-actions] a')->each(static fn (Crawler $item): string => $item->text())));
    }

    private function markForm(Crawler $crawler, string $movement, string $mark): \Symfony\Component\DomCrawler\Form
    {
        $forms = $crawler->filter('main [data-row-actions] form[action="/bank/movements/'.$movement.'/mark"]')->reduce(static fn (Crawler $form): bool => $mark === $form->filter('input[name="mark"]')->attr('value'));
        self::assertCount(1, $forms);

        return $forms->form();
    }
}
