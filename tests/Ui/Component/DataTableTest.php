<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Ui\Component;

use Foresi\Shared\Application\Format\Avatar;
use Foresi\Tests\Ui\Support\TestPersonPhotos;
use Foresi\Ui\Component\DataTable;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;

final class DataTableTest extends KernelTestCase
{
    use InteractsWithTwigComponents;

    private const array COLUMNS = [
        ['key' => 'name', 'label' => 'Name', 'sortable' => true, 'sort' => 'asc', 'href' => '/contacts?sort=-name'],
        ['key' => 'email', 'label' => 'E-mail', 'sortable' => true, 'href' => '/contacts?sort=email'],
        ['key' => 'balance', 'label' => 'Balance', 'align' => 'right'],
    ];

    /**
     * @return list<array<string, mixed>>
     */
    private function rowsWithActions(): array
    {
        return [[
            'id' => 'a1',
            'href' => '/invoices/a1/edit',
            'plain' => true,
            'secondary' => 'Example Company · 1 Nov',
            'cells' => ['name' => '20260001', 'email' => ['text' => '1 Nov', 'tone' => 'red', 'hint' => 'Overdue'], 'balance' => '1 200'],
            'actions' => [
                ['label' => 'Edit', 'href' => '/invoices/a1/edit', 'method' => 'GET', 'icon' => 'pencil', 'plain' => true],
                ['label' => 'Restore', 'href' => '/invoices/a1/restore', 'method' => 'POST', 'icon' => 'archive-restore', 'fields' => ['return' => 'tab=trash']],
                ['label' => 'Mark', 'href' => '/invoices/a1/mark', 'method' => 'POST', 'confirm' => 'Sure?'],
                ['label' => 'History', 'href' => '/invoices/a1/history', 'method' => 'GET'],
            ],
        ]];
    }

    /**
     * @param list<array<string, mixed>> $actions
     *
     * @return list<array<string, mixed>>
     */
    private function rowsWith(array $actions): array
    {
        return [['id' => 'a1', 'href' => '/invoices/a1/edit', 'cells' => ['name' => '20260001', 'email' => '1 Nov', 'balance' => '1 200'], 'actions' => $actions]];
    }

    public function testRowActionsShowInTheRowMenu(): void
    {
        $html = $this->render(['rows' => $this->rowsWithActions(), 'actionToken' => 'tok']);

        self::assertStringContainsString('data-row-actions', $html);
        self::assertMatchesRegularExpression('~<a href="/invoices/a1/edit" role="menuitem"[^>]*>Edit</a>~', $html);
        self::assertStringContainsString('name="_token" value="tok"', $html);
        self::assertStringContainsString('name="return" value="tab=trash"', $html);
        self::assertStringContainsString('data-turbo-confirm="Sure?"', $html);
        self::assertMatchesRegularExpression('~<a href="/invoices/a1/edit" role="menuitem" tabindex="-1"[^>]* data-turbo="false"~', $html);
        self::assertStringNotContainsString('data-phone-only', $html);
        self::assertStringContainsString('data-dropdown-float-value="true"', $html);
        self::assertSame(4, substr_count($html, 'role="menuitem"'), 'Every action is in the row menu.');
    }

    public function testAConfirmationNamesItsOutcomeAndADialogActionOpensInPlace(): void
    {
        $crawler = new Crawler($this->render(['rows' => $this->rowsWith([
            ['label' => 'Mark', 'href' => '/invoices/a1/mark', 'method' => 'POST', 'confirm' => ['title' => 'Mark 20260001 as delivered?', 'text' => 'It can no longer be deleted.', 'accept' => 'Mark as delivered', 'tone' => 'danger']],
            ['label' => 'Send', 'href' => '/invoices/a1/send', 'method' => 'GET', 'dialog' => true],
            ['label' => 'History', 'href' => '/invoices/a1/history', 'method' => 'GET'],
        ]), 'actionToken' => 'tok']));

        $form = $crawler->filter('form[action="/invoices/a1/mark"]')->first();
        self::assertSame('Mark 20260001 as delivered?', $form->attr('data-turbo-confirm'));
        self::assertSame('It can no longer be deleted.', $form->attr('data-confirm-text'));
        self::assertSame('Mark as delivered', $form->attr('data-confirm-accept'));
        self::assertSame('danger', $form->attr('data-confirm-tone'));
        self::assertNull($form->attr('data-confirm-cancel'));
        // The link is the page without JavaScript; the dialog controller opens it in place.
        $send = $crawler->filter('a[role="menuitem"][href="/invoices/a1/send"]');
        self::assertNotNull($send->attr('data-dialog'));
        self::assertSame('dialog', $send->attr('aria-haspopup'));
        self::assertNull($crawler->filter('a[role="menuitem"][href="/invoices/a1/history"]')->attr('data-dialog'));
    }

    public function testAnIconActionOpensItsDialogInPlaceToo(): void
    {
        $crawler = new Crawler($this->render(['rows' => $this->rowsWith([
            ['label' => 'Send again', 'href' => '/invoices/a1/send', 'method' => 'GET', 'icon' => 'send', 'dialog' => true],
        ])]));

        $item = $crawler->filter('[data-row-actions] [role="menu"] a[role="menuitem"][href="/invoices/a1/send"]');
        self::assertSame('Send again', $item->text());
        self::assertNotNull($item->attr('data-dialog'));
        self::assertSame('dialog', $item->attr('aria-haspopup'));
    }

    public function testAConfirmationWithoutTitleThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->mountTwigComponent('Ui:DataTable', ['columns' => self::COLUMNS, 'rows' => $this->rowsWith([
            ['label' => 'Mark', 'href' => '/invoices/a1/mark', 'method' => 'POST', 'confirm' => ['text' => 'No question.']],
        ])]);
    }

    public function testARowAlertShowsUnderItsColumnAndOnAPhoneUnderTheFirstCell(): void
    {
        $rows = [['id' => 'a1', 'href' => '/contacts/a1', 'cells' => ['name' => 'Example Company', 'email' => 'info@example.com', 'balance' => '1 200'], 'alert' => ['text' => 'Failed: no address.', 'column' => 'email', 'href' => '/contacts/a1/edit', 'action' => 'Edit the contact']]];

        $crawler = new Crawler($this->render(['rows' => $rows]));

        $cells = $crawler->filter('tbody td');
        $alert = $cells->eq(1)->filter('[data-row-alert]');
        self::assertStringContainsString('Failed: no address.', $alert->text());
        self::assertSame('/contacts/a1/edit', $alert->filter('a')->attr('href'));
        self::assertStringContainsString('max-sm:hidden', (string) $alert->attr('class'));
        self::assertSame('info@example.com', $cells->eq(1)->filter('[title], span')->first()->text(), 'the cell keeps its own text');
        $phone = $cells->eq(0)->filter('[data-row-alert-phone]');
        self::assertStringContainsString('Edit the contact', $phone->text());
        self::assertStringContainsString('sm:hidden', (string) $phone->attr('class'));
    }

    public function testARowAlertUnderAnUnknownColumnThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->mountTwigComponent('Ui:DataTable', ['columns' => self::COLUMNS, 'rows' => [['id' => 'a1', 'cells' => ['name' => 'x'], 'alert' => ['text' => 'Failed.', 'column' => 'nowhere']]]]);
    }

    public function testATableWithoutActionsHasNoColumnForThem(): void
    {
        $html = $this->render();

        self::assertStringNotContainsString('data-row-actions', $html);
        self::assertStringNotContainsString('role="menu"', $html);
    }

    public function testAPlainRowLinkLeavesTurboAndAPhoneGetsItsLine(): void
    {
        $html = $this->render(['rows' => $this->rowsWithActions()]);

        self::assertMatchesRegularExpression('~href="/invoices/a1/edit" data-row-link data-turbo="false"~', $html);
        self::assertStringContainsString('data-row-secondary>Example Company · 1 Nov<', $html);
        self::assertStringContainsString('<span class="sr-only"> · Overdue</span>', $html);
    }

    public function testARowOpensItsRecordInASheetADialogOrThePage(): void
    {
        $rows = [
            ['id' => 'a1', 'href' => '/contacts/a1', 'cells' => ['name' => 'Sheet Ltd']],
            ['id' => 'a2', 'href' => '/labels/a2', 'opens' => 'dialog', 'cells' => ['name' => 'Dialog Ltd']],
            ['id' => 'a3', 'href' => '/projects/a3', 'opens' => 'page', 'cells' => ['name' => 'Page Ltd']],
            ['id' => 'a4', 'href' => '/files/a4', 'plain' => true, 'cells' => ['name' => 'Plain Ltd']],
        ];
        $crawler = new Crawler($this->render(['rows' => $rows]));

        $sheet = $crawler->filter('a[data-row-link][href="/contacts/a1"]');
        self::assertCount(1, $sheet->filter('[data-sheet]'));
        self::assertSame('dialog', $sheet->attr('aria-haspopup'));
        self::assertCount(1, $crawler->filter('a[data-row-link][href="/labels/a2"][data-dialog]'));
        $page = $crawler->filter('a[data-row-link][href="/projects/a3"]');
        self::assertNull($page->attr('data-sheet'));
        self::assertNull($page->attr('data-dialog'));
        self::assertNull($page->attr('aria-haspopup'));
        $plain = $crawler->filter('a[data-row-link][href="/files/a4"]');
        self::assertSame('false', $plain->attr('data-turbo'), 'A plain row leaves Turbo, so it opens as a page by default.');
        self::assertNull($plain->attr('data-sheet'));
    }

    public function testALinkOfACellOpensWhereItSays(): void
    {
        $rows = [['id' => 'a1', 'cells' => ['name' => ['links' => [
            ['text' => 'FV1', 'href' => '/invoices/1', 'opens' => 'sheet'],
            ['text' => 'FV2', 'href' => '/invoices/2'],
        ]]]]];
        $crawler = new Crawler($this->render(['rows' => $rows]));

        self::assertCount(1, $crawler->filter('a[data-chip][href="/invoices/1"][data-sheet][aria-haspopup="dialog"]'));
        $page = $crawler->filter('a[data-chip][href="/invoices/2"]');
        self::assertNull($page->attr('data-sheet'));
        self::assertNull($page->attr('data-dialog'));
    }

    public function testARowOpensOnlyAsAKnownOverlay(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->mountTwigComponent('Ui:DataTable', ['columns' => self::COLUMNS, 'rows' => [['id' => 'a1', 'href' => '/x', 'opens' => 'drawer', 'cells' => ['name' => 'x']]]]);
    }

    public function testAPlainRowOpensAsAPage(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->mountTwigComponent('Ui:DataTable', ['columns' => self::COLUMNS, 'rows' => [['id' => 'a1', 'href' => '/x', 'plain' => true, 'opens' => 'sheet', 'cells' => ['name' => 'x']]]]);
    }

    public function testAColumnCanStayOffAPhone(): void
    {
        $columns = [['key' => 'name', 'label' => 'Name'], ['key' => 'email', 'label' => 'E-mail', 'phone' => false]];

        $html = $this->render(['columns' => $columns, 'rows' => $this->rows()]);

        self::assertSame(3, substr_count($html, 'max-sm:hidden'), 'The header and both cells of the column.');
    }

    public function testATruncatingColumnSharesTheRoomLeftAndAlwaysHasATitle(): void
    {
        $columns = [['key' => 'name', 'label' => 'Name', 'truncate' => true], ['key' => 'email', 'label' => 'E-mail', 'truncate' => true], ['key' => 'balance', 'label' => 'Balance', 'align' => 'right']];

        $html = $this->render(['columns' => $columns, 'rows' => $this->rows()]);

        self::assertSame(6, substr_count($html, 'sm:max-w-0 sm:w-1/2'), 'The headers and all cells of both columns.');
        self::assertStringContainsString('title="Second Ltd"', $html, 'A short text can be cut short too.');
        self::assertStringContainsString('title="info@example.com"', $html);
        self::assertStringNotContainsString('title="1 200"', $html, 'Numbers keep their width.');
        self::assertStringNotContainsString('max-w-[32ch]', $html, 'A truncating column is cut by its share, not a fixed cap.');
    }

    public function testAOneTruncatingColumnTakesAllTheRoomLeft(): void
    {
        $columns = [['key' => 'name', 'label' => 'Name', 'truncate' => true], ['key' => 'email', 'label' => 'E-mail']];

        $html = $this->render(['columns' => $columns, 'rows' => $this->rows()]);

        self::assertSame(3, substr_count($html, 'sm:max-w-0 sm:w-full'));
        self::assertStringNotContainsString('title="Second Ltd"', $this->render());
    }

    public function testAWideColumnIsLeftOutOnANarrowerScreen(): void
    {
        $columns = [['key' => 'name', 'label' => 'Name'], ['key' => 'email', 'label' => 'E-mail', 'wide' => true]];

        $html = $this->render(['columns' => $columns, 'rows' => $this->rows()]);

        self::assertSame(3, substr_count($html, 'max-xl:hidden'), 'The header and both cells of the column.');
        self::assertStringNotContainsString('max-xl:hidden', $this->render());
    }

    public function testALinksCellLinksEachOfItsValues(): void
    {
        $columns = [['key' => 'name', 'label' => 'Name'], ['key' => 'paid', 'label' => 'Paid with']];
        $rows = [['id' => 'a1', 'cells' => ['name' => 'Payment', 'paid' => ['links' => [['text' => '20260001', 'href' => '/invoices/1/edit'], ['text' => '20260002', 'href' => '/invoices/2/edit']], 'plain' => true]]]];

        $html = $this->render(['columns' => $columns, 'rows' => $rows]);

        self::assertMatchesRegularExpression('~<a href="/invoices/1/edit" data-turbo="false" data-chip[^>]*><span class="truncate">20260001</span></a><a href="/invoices/2/edit" data-turbo="false" data-chip[^>]*><span class="truncate">20260002</span></a>~', $html);
        self::assertStringNotContainsString('data-row-link', $html, 'The links are the cell, not a link of the row.');
    }

    public function testALinksCellStaysInTurboUnlessItIsPlain(): void
    {
        $rows = [['id' => 'a1', 'cells' => ['paid' => ['links' => [['text' => '20260001', 'href' => '/invoices/1/edit']]]]]];

        $html = $this->render(['columns' => [['key' => 'paid', 'label' => 'Paid with']], 'rows' => $rows]);

        self::assertStringContainsString('href="/invoices/1/edit"', $html);
        self::assertStringNotContainsString('data-turbo="false"', $html);
    }

    public function testALinksCellNeedsAtLeastOneLink(): void
    {
        $this->expectExceptionMessageIsOrContains('A links cell needs a list of links.');

        $this->render(['columns' => [['key' => 'paid', 'label' => 'Paid']], 'rows' => [['cells' => ['paid' => ['links' => []]]]]]);
    }

    public function testALinkOfACellNeedsASafeHref(): void
    {
        $this->expectExceptionMessageIsOrContains('Unsupported URL in href.');

        $this->render(['columns' => [['key' => 'paid', 'label' => 'Paid']], 'rows' => [['cells' => ['paid' => ['links' => [['text' => 'x', 'href' => 'javascript:alert(1)']]]]]]]);
    }

    public function testARowActionGoesByGetOrPost(): void
    {
        $this->expectExceptionMessageIsOrContains('A row action goes by GET or POST.');

        $this->render(['rows' => [['cells' => [], 'actions' => [['label' => 'Go', 'href' => '/x', 'method' => 'DELETE']]]]]);
    }

    public function testARowActionNeedsALabel(): void
    {
        $this->expectException(\Throwable::class);

        $this->render(['rows' => [['cells' => [], 'actions' => [['href' => '/x', 'method' => 'GET']]]]]);
    }

    public function testRowActionsAreAList(): void
    {
        $this->expectExceptionMessageIsOrContains('Row actions must be a list.');

        $this->render(['rows' => [['cells' => [], 'actions' => 'edit']]]);
    }

    /**
     * @return list<array{id: string, href?: string, selected?: bool, cells: array<string, mixed>}>
     */
    private function rows(): array
    {
        return [
            ['id' => 'a1', 'href' => '/contacts/a1', 'cells' => ['name' => 'Example Company', 'email' => 'info@example.com', 'balance' => '1 200']],
            ['id' => 'b2', 'href' => '/contacts/b2', 'cells' => ['name' => 'Second Ltd', 'email' => null, 'balance' => ['text' => 'Overdue', 'tone' => 'red']]],
        ];
    }

    /**
     * @param array<string, mixed>  $props
     * @param array<string, string> $blocks
     */
    private function render(array $props = [], array $blocks = []): string
    {
        return (string) $this->renderTwigComponent('Ui:DataTable', $props + ['columns' => self::COLUMNS, 'rows' => $this->rows(), 'caption' => 'Contacts'], null, $blocks);
    }

    public function testAColumnOfTogglesIsNarrowAndNamedToAScreenReaderAlone(): void
    {
        $star = ['toggle' => ['action' => '/tasks/a1/star', 'token' => 'tok', 'label' => 'Star', 'pressed' => true]];
        $crawler = new Crawler($this->render([
            'columns' => [['key' => 'name', 'label' => 'Name'], ['key' => 'star', 'label' => 'Starred']],
            'rows' => [['id' => 'a1', 'cells' => ['name' => 'Write the brief', 'star' => $star]]],
        ]));

        $header = $crawler->filter('thead th')->eq(1);
        self::assertSame('Starred', trim($header->filter('.sr-only')->text()));
        self::assertStringContainsString('w-10', (string) $header->attr('class'));
        self::assertSame('true', $crawler->filter('tbody td')->eq(1)->filter('button')->attr('aria-pressed'));
        // A column of text keeps its visible heading.
        self::assertCount(0, $crawler->filter('thead th')->eq(0)->filter('.sr-only'));
    }

    public function testEachColumnOfTogglesIsNarrowAndATableWithoutRowsHasNone(): void
    {
        $star = ['toggle' => ['action' => '/tasks/a1/star', 'token' => 'tok', 'label' => 'Star']];
        $columns = [['key' => 'name', 'label' => 'Name'], ['key' => 'star', 'label' => 'Starred'], ['key' => 'pin', 'label' => 'Pinned']];
        $table = $this->mountTwigComponent('Ui:DataTable', ['columns' => $columns, 'rows' => [['id' => 'a1', 'cells' => ['name' => 'Write the brief', 'star' => $star, 'pin' => $star]]]]);
        self::assertInstanceOf(DataTable::class, $table);
        self::assertSame(['star', 'pin'], $table->toggleColumns());

        $empty = $this->mountTwigComponent('Ui:DataTable', ['columns' => $columns, 'rows' => []]);
        self::assertInstanceOf(DataTable::class, $empty);
        self::assertSame([], $empty->toggleColumns());
    }

    public function testAResizedTableWithAColumnOfTogglesLaysOutAtItsWidths(): void
    {
        // The star has no grip, so dragging a column never gives it a width: the table is fixed all the same.
        $star = ['toggle' => ['action' => '/tasks/a1/star', 'token' => 'tok', 'label' => 'Star']];
        $columns = [['key' => 'name', 'label' => 'Name', 'width' => 300], ['key' => 'star', 'label' => 'Star'], ['key' => 'due', 'label' => 'Due', 'width' => 120]];
        $table = $this->mountTwigComponent('Ui:DataTable', ['columns' => $columns, 'rows' => [['id' => 'a1', 'cells' => ['name' => 'Write the brief', 'star' => $star, 'due' => '1 Dec']]], 'resizable' => true]);
        self::assertInstanceOf(DataTable::class, $table);
        self::assertTrue($table->fixed());
        self::assertSame(300 + DataTable::TOGGLE_WIDTH + 120, $table->fixedWidth());

        // A column of text with no width still sizes the table to its content.
        $columns[2] = ['key' => 'due', 'label' => 'Due'];
        $loose = $this->mountTwigComponent('Ui:DataTable', ['columns' => $columns, 'rows' => [['id' => 'a1', 'cells' => ['name' => 'Write the brief', 'star' => $star, 'due' => '1 Dec']]], 'resizable' => true]);
        self::assertInstanceOf(DataTable::class, $loose);
        self::assertFalse($loose->fixed());
    }

    public function testAToggleIsNotPressedUnlessItSaysSoAndSendsItsTextFields(): void
    {
        $toggle = ['action' => '/tasks/a1/star', 'token' => 'tok', 'label' => 'Star', 'fields' => ['before' => 'b2', 0 => 'x', 'count' => 5]];
        $form = new Crawler($this->render([
            'columns' => [['key' => 'star', 'label' => 'Starred']],
            'rows' => [['id' => 'a1', 'cells' => ['star' => ['toggle' => $toggle]]]],
        ]))->filter('form[data-cell-toggle]');

        self::assertSame('false', $form->filter('button')->attr('aria-pressed'));
        self::assertSame(['_token', 'before'], $form->filter('input[type="hidden"]')->each(static fn (Crawler $input): string => (string) $input->attr('name')));
        self::assertSame('b2', $form->filter('input[name="before"]')->attr('value'));
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidToggles(): iterable
    {
        $toggle = ['action' => '/tasks/a1/star', 'token' => 'tok', 'label' => 'Star'];

        yield 'not an array' => [new \ArrayObject($toggle), 'A toggle of a cell needs an action, a token and a label.'];
        yield 'no action' => [['token' => 'tok', 'label' => 'Star'], 'A toggle of a cell needs an action, a token and a label.'];
        yield 'no token' => [['action' => '/tasks/a1/star', 'label' => 'Star'], 'A toggle of a cell needs an action, a token and a label.'];
        yield 'no label' => [['action' => '/tasks/a1/star', 'token' => 'tok'], 'A toggle of a cell needs an action, a token and a label.'];
        yield 'an action not a string' => [['action' => 5] + $toggle, 'A toggle of a cell needs an action, a token and a label.'];
        yield 'a token not a string' => [['token' => 5] + $toggle, 'A toggle of a cell needs an action, a token and a label.'];
        yield 'a label not a string' => [['label' => 5] + $toggle, 'A toggle of a cell needs an action, a token and a label.'];
        yield 'an unsafe action' => [['action' => 'javascript:alert(1)'] + $toggle, 'Unsupported URL in href.'];
        yield 'an icon not a string' => [['icon' => 5] + $toggle, 'A toggle icon must be a string.'];
        yield 'an icon out of the set' => [['icon' => 'not-an-icon'] + $toggle, 'Icon "not-an-icon" is not in the locked icon set.'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidToggles')]
    public function testRefusesAToggleWithoutWhatItNeeds(mixed $toggle, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($message);

        $this->mountTwigComponent('Ui:DataTable', ['columns' => [['key' => 'star', 'label' => 'Starred']], 'rows' => [['id' => 'a1', 'cells' => ['star' => ['toggle' => $toggle]]]]]);
    }

    public function testWithoutWidthsTheTableHasNoColgroup(): void
    {
        self::assertCount(0, new Crawler($this->render())->filter('colgroup'));
    }

    public function testColumnWidthsGoInAColgroupFromTheSmBreakpointUp(): void
    {
        $columns = self::COLUMNS;
        $columns[0]['width'] = 160;
        $columns[1]['phone'] = false;
        $cols = new Crawler($this->render(['columns' => $columns]))->filter('colgroup col');

        self::assertCount(3, $cols);
        self::assertSame('--col-w: 160px', $cols->eq(0)->attr('style'));
        self::assertContains('sm:w-(--col-w)', explode(' ', (string) $cols->eq(0)->attr('class')));
        self::assertNull($cols->eq(1)->attr('style'));
        self::assertContains('max-sm:hidden', explode(' ', (string) $cols->eq(1)->attr('class')));
    }

    public function testAWidthOfOnePxIsAccepted(): void
    {
        $columns = self::COLUMNS;
        $columns[0]['width'] = 1;

        self::assertSame('--col-w: 1px', new Crawler($this->render(['columns' => $columns]))->filter('colgroup col')->eq(0)->attr('style'));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidWidths(): iterable
    {
        yield 'text' => ['160px'];
        yield 'zero' => [0];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidWidths')]
    public function testRefusesAWidthThatIsNotAPositiveNumber(mixed $width): void
    {
        $columns = self::COLUMNS;
        $columns[0]['width'] = $width;

        try {
            $this->render(['columns' => $columns]);
            self::fail('The table accepted a width that is not a positive number.');
        } catch (\Throwable $e) {
            self::assertStringContainsString('A column width is a positive number of px.', $e->getMessage());
        }
    }

    public function testAResizableTableHasAGripOnEachHeaderAndAColForEachColumn(): void
    {
        $columns = self::COLUMNS;
        $columns[1]['minWidth'] = 120;
        $html = new Crawler($this->render(['columns' => $columns, 'resizable' => true]));

        self::assertStringContainsString('column-resize', (string) $html->filter('[data-controller~="row-link"]')->attr('data-controller'));
        $grips = $html->filter('th [role="separator"]');
        self::assertCount(3, $grips);
        self::assertSame('Změnit šířku sloupce E-mail', $grips->eq(1)->attr('aria-label'));
        self::assertSame('vertical', $grips->eq(1)->attr('aria-orientation'));
        self::assertSame('0', $grips->eq(1)->attr('tabindex'));
        self::assertSame('120', $grips->eq(1)->attr('aria-valuemin'));
        self::assertSame('64', $grips->eq(0)->attr('aria-valuemin'));
        self::assertSame('64', $grips->eq(0)->attr('aria-valuenow'), 'a column sized to its text says its minimum until the controller measures it');
        self::assertContains('max-sm:hidden', explode(' ', (string) $grips->eq(0)->attr('class')));
        self::assertCount(3, $html->filter('colgroup col[data-column-resize-target="col"]'));
        $header = $html->filter('thead th')->eq(2);
        self::assertSame('Balance', $html->filter('#'.$header->attr('aria-labelledby'))->text(), 'a header is named by its label, not its grip\'s too');
        self::assertSame('E-mail', $html->filter('#'.$html->filter('thead th')->eq(1)->attr('aria-labelledby'))->text());
        self::assertStringNotContainsString('table-fixed', (string) $html->filter('table')->attr('class'), 'the columns size to their text until each has a width');
    }

    public function testATableNotResizableHasNoGrips(): void
    {
        self::assertCount(0, new Crawler($this->render())->filter('[role="separator"]'));
    }

    public function testAResizableTableScrollsInsideItsCardInsteadOfWideningIt(): void
    {
        $scroller = static fn (Crawler $html): array => explode(' ', (string) $html->filter('table')->ancestors()->first()->attr('class'));

        $resizable = $scroller(new Crawler($this->render(['columns' => self::COLUMNS, 'resizable' => true])));
        self::assertContains('overflow-x-auto', $resizable);
        self::assertContains('[contain:inline-size]', $resizable, 'the widths of its columns never size the card or a group\'s grid track');
        self::assertNotContains('[contain:inline-size]', $scroller(new Crawler($this->render())), 'a table sized to its text keeps sizing what holds it');
    }

    public function testAGripIsAFaintDividerUntilThePointerIsOnIt(): void
    {
        $classes = explode(' ', (string) new Crawler($this->render(['columns' => self::COLUMNS, 'resizable' => true]))->filter('th [role="separator"]')->first()->attr('class'));

        self::assertContains('after:w-px', $classes);
        self::assertContains('after:bg-divider', $classes);
        self::assertContains('hover:after:bg-control-line', $classes);
    }

    public function testOnceEveryColumnHasAWidthTheTableLaysThemOutAtTheirWidths(): void
    {
        $columns = self::COLUMNS;
        $columns[0]['width'] = 200;
        $columns[1]['width'] = 300;
        $columns[2]['width'] = 100;
        $html = new Crawler($this->render(['columns' => $columns, 'resizable' => true, 'rows' => $this->rowsWithActions(), 'actionToken' => 'tok']));
        $table = $html->filter('table');

        self::assertContains('sm:table-fixed', explode(' ', (string) $table->attr('class')));
        self::assertSame('--table-w: 648px', $table->attr('style'), 'the columns and the room of the actions');
        self::assertSame('300', $html->filter('th [role="separator"]')->eq(1)->attr('aria-valuenow'));
        self::assertSame('sm:w-12', $html->filter('colgroup col')->last()->attr('class'), 'the actions column keeps the room of its button, the last column takes what is left');
        self::assertSame('balance', $html->filter('colgroup col[data-stretch]')->attr('data-column'));
    }

    public function testAFixedTableKeepsRoomForTheCheckboxesToo(): void
    {
        $columns = self::COLUMNS;
        $columns[0]['width'] = 200;
        $columns[1]['width'] = 300;
        $columns[2]['width'] = 100;
        $columns[2]['minWidth'] = 0;
        $html = new Crawler($this->render(['columns' => $columns, 'resizable' => true, 'selectable' => true]));

        self::assertSame('--table-w: 648px', $html->filter('table')->attr('style'));
        self::assertSame('64', $html->filter('th [role="separator"]')->eq(2)->attr('aria-valuemin'), 'a minimum of no px is the default');
    }

    public function testATableNotResizableKeepsItsLayoutWhateverTheWidths(): void
    {
        $columns = self::COLUMNS;
        $columns[0]['width'] = 200;
        $columns[1]['width'] = 300;
        $columns[2]['width'] = 100;

        self::assertStringNotContainsString('table-fixed', (string) new Crawler($this->render(['columns' => $columns]))->filter('table')->attr('class'));
    }

    public function testTheLastColumnTakesTheRoomLeftAndNeverLessThanItsWidth(): void
    {
        $columns = self::COLUMNS;
        $columns[0]['width'] = 200;
        $columns[1]['width'] = 300;
        $columns[1]['truncate'] = true;
        $columns[2]['width'] = 100;
        $columns[2]['truncate'] = true;
        $html = new Crawler($this->render(['columns' => $columns, 'resizable' => true]));
        $cols = $html->filter('colgroup col');

        self::assertCount(3, $cols, 'no empty column after the last one');
        self::assertCount(3, $html->filter('tbody tr')->first()->filter('td'));
        self::assertContains('sm:w-(--col-w)', explode(' ', (string) $cols->eq(1)->attr('class')));
        self::assertNull($cols->eq(1)->attr('data-stretch'));
        self::assertSame('', $cols->eq(2)->attr('data-stretch'));
        self::assertSame('--col-w: 100px', $cols->eq(2)->attr('style'), 'its width counts in the table\'s, so the table is never narrower');
        self::assertNotContains('sm:w-(--col-w)', explode(' ', (string) $cols->eq(2)->attr('class')), 'a width on its col would leave the room after it empty');
        self::assertSame('--table-w: 600px', $html->filter('table')->attr('style'));
        $header = explode(' ', (string) $html->filter('thead th')->eq(2)->attr('class'));
        self::assertNotContains('sm:w-1/2', $header, 'a share on its header would size it in a fixed table');
        self::assertContains('sm:max-w-0', $header);
        self::assertContains('sm:w-1/2', explode(' ', (string) $html->filter('thead th')->eq(1)->attr('class')));
        self::assertContains('sm:w-1/2', explode(' ', (string) $html->filter('tbody td')->eq(2)->attr('class')), 'its cells keep their share while the columns size to their text');
    }

    public function testAWideLastColumnLeavesTheRoomToTheLastColumnShownAtEveryWidth(): void
    {
        $columns = self::COLUMNS;
        $columns[2]['wide'] = true;
        $html = new Crawler($this->render(['columns' => $columns, 'resizable' => true]));

        self::assertSame('email', $html->filter('colgroup col[data-stretch]')->attr('data-column'), 'a wide column hides below xl');

        $columns[1]['wide'] = true;
        $columns[0]['wide'] = true;
        $html = new Crawler($this->render(['columns' => $columns, 'resizable' => true]));
        self::assertSame('balance', $html->filter('colgroup col[data-stretch]')->attr('data-column'));
        $columns[2]['width'] = 100;
        $fixedCols = new Crawler($this->render(['columns' => $columns]))->filter('colgroup col');
        self::assertCount(3, $fixedCols);
        self::assertCount(0, $fixedCols->filter('[data-stretch]'), 'a table not resizable keeps the width a view gives its last column');
        self::assertContains('sm:w-(--col-w)', explode(' ', (string) $fixedCols->last()->attr('class')));
    }

    public function testListRowsAre56PxLineRows44AndTheHeader44OnTheTint(): void
    {
        $list = new Crawler($this->render());
        self::assertStringContainsString('h-row-list', (string) $list->filter('tbody td')->first()->attr('class'));
        $header = (string) $list->filter('thead th')->first()->attr('class');
        foreach (['h-row', 'bg-head', 'text-caption', 'font-medium', 'text-muted'] as $expected) {
            self::assertContains($expected, explode(' ', $header));
        }

        $dense = new Crawler($this->render(['rowStyle' => 'lines']));
        self::assertContains('h-row', explode(' ', (string) $dense->filter('tbody td')->first()->attr('class')));
        self::assertNotContains('h-row-list', explode(' ', (string) $dense->filter('tbody td')->first()->attr('class')));
    }

    public function testAnUnknownRowStyleThrows(): void
    {
        $this->expectExceptionMessageIsOrContains('Unknown row style "roomy", expected one of: list, lines.');
        $this->render(['rowStyle' => 'roomy']);
    }

    public function testTheFooterShowsTheCountAndTheTotalBeforeWhatThePageAdds(): void
    {
        $footer = new Crawler($this->render(['count' => '3 contacts', 'total' => 'Total 1 200,50 Kč'], ['footer' => '<nav data-pages>1</nav>']))->filter('[data-table-footer]');

        self::assertSame('3 contacts', $footer->filter('[data-table-count]')->text());
        self::assertSame('Total 1 200,50 Kč', $footer->filter('[data-table-total]')->text());
        self::assertCount(1, $footer->filter('[data-pages]'));
    }

    public function testSemanticTableWithCaptionAndScopedHeaders(): void
    {
        $html = $this->render();

        self::assertStringContainsString('<table', $html);
        self::assertMatchesRegularExpression('#<caption[^>]*sr-only[^>]*>Contacts</caption>#', $html);
        self::assertSame(3, substr_count($html, '<th scope="col"'));
        self::assertStringContainsString('data-controller="row-link"', $html);
    }

    public function testSortableHeaderIsALinkWithAriaSort(): void
    {
        $html = $this->render();

        self::assertStringContainsString('aria-sort="ascending"', $html);
        self::assertStringContainsString('aria-sort="none"', $html);
        self::assertStringContainsString('href="/contacts?sort=-name"', $html);
        self::assertStringContainsString('href="/contacts?sort=email"', $html);
        self::assertSame(2, substr_count($html, 'aria-sort='));
    }

    public function testDescendingSort(): void
    {
        $columns = self::COLUMNS;
        $columns[0]['sort'] = 'desc';

        self::assertStringContainsString('aria-sort="descending"', $this->render(['columns' => $columns]));
    }

    public function testSelectableAddsHeaderAndRowCheckboxesWithLabels(): void
    {
        $html = $this->render(['selectable' => true]);

        self::assertStringContainsString('data-controller="row-link table-selection"', $html);
        self::assertStringContainsString('aria-label="Vybrat všechny řádky"', $html);
        self::assertStringContainsString('aria-label="Vybrat řádek Example Company"', $html);
        self::assertStringContainsString('aria-label="Vybrat řádek Second Ltd"', $html);
        self::assertStringContainsString('data-table-selection-target="all"', $html);
        self::assertSame(2, substr_count($html, 'data-table-selection-target="check"'));
        self::assertStringContainsString('value="a1"', $html);
        self::assertStringContainsString('role="region"', $html);
        self::assertStringContainsString('aria-live="polite"', $html);
        self::assertStringContainsString('scroll-mb-24', $html);
    }

    public function testSelectionNameMakesTheRowCheckboxesSubmitTheirIds(): void
    {
        $html = $this->render(['selectable' => true, 'selectionName' => 'ids[]']);

        self::assertSame(2, substr_count($html, 'name="ids[]"'));
        self::assertMatchesRegularExpression('#<input type="checkbox" name="ids\[\]" value="a1"#', $html);
        self::assertStringNotContainsString('name="ids[]"', $this->render(['selectable' => true]));
    }

    public function testPreselectedRowIsChecked(): void
    {
        $rows = $this->rows();
        $rows[0]['selected'] = true;
        $html = $this->render(['selectable' => true, 'rows' => $rows]);

        self::assertSame(1, substr_count($html, ' checked'));
        self::assertStringContainsString('data-selected="true"', $html);
    }

    public function testNotSelectableHasNoCheckboxes(): void
    {
        self::assertStringNotContainsString('type="checkbox"', $this->render());
    }

    public function testBulkActionsAreRenderedInTheBar(): void
    {
        $html = $this->render(['selectable' => true], ['bulk' => '<button>Delete</button>']);

        self::assertStringContainsString('<button>Delete</button>', $html);
    }

    public function testPrimaryLinkIsFirstColumnOnly(): void
    {
        $html = $this->render();

        self::assertSame(2, substr_count($html, 'data-row-link'));
        self::assertStringContainsString('href="/contacts/a1"', $html);
    }

    public function testRowWithoutHrefHasNoLink(): void
    {
        $rows = $this->rows();
        unset($rows[0]['href'], $rows[1]['href']);

        self::assertStringNotContainsString('data-row-link', $this->render(['rows' => $rows]));
    }

    public function testLongValuesAreTruncatedWithTitle(): void
    {
        $long = str_repeat('Long Company Name ', 4);
        $long = substr(trim($long), 0, 60);
        $rows = $this->rows();
        $rows[0]['cells']['name'] = $long;
        $rows[0]['cells']['email'] = str_repeat('a', 50).'@example.com';
        $html = $this->render(['rows' => $rows]);

        self::assertSame(60, strlen($long));
        self::assertStringContainsString('title="'.$long.'"', $html);
        self::assertStringContainsString('title="'.str_repeat('a', 50).'@example.com"', $html);
        self::assertStringContainsString('truncate', $html);
        self::assertStringNotContainsString('title="Second Ltd"', $html);
    }

    public function testTitleBoundaryIsAtTwentyFourCharacters(): void
    {
        $rows = $this->rows();
        $rows[0]['cells']['name'] = str_repeat('a', 24);
        $rows[1]['cells']['name'] = str_repeat('b', 25);
        $html = $this->render(['rows' => $rows]);

        self::assertStringNotContainsString('title="'.str_repeat('a', 24).'"', $html);
        self::assertStringContainsString('title="'.str_repeat('b', 25).'"', $html);
    }

    public function testCellValuesAreEscaped(): void
    {
        $rows = $this->rows();
        $rows[0]['cells']['name'] = '<script>alert(1)</script>';
        $html = $this->render(['rows' => $rows]);

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testToneCellRendersBadgeAndNumbersAreTabularRightAligned(): void
    {
        $html = $this->render();

        self::assertStringContainsString('bg-badge-red', $html);
        self::assertStringContainsString('Overdue', $html);
        self::assertStringContainsString('text-right', $html);
        self::assertStringContainsString('num', $html);
    }

    public function testAnIconCellShowsItsLabelAndExplainsItInATooltip(): void
    {
        $rows = $this->rows();
        $rows[0]['cells']['name'] = ['text' => 'Read', 'icon' => 'circle-check', 'tone' => 'green', 'hint' => 'The customer opened it'];

        $html = $this->render(['rows' => $rows]);

        self::assertMatchesRegularExpression('#<span class="inline-flex items-center gap-1.5" title="The customer opened it" data-icon-cell="circle-check"><svg[^>]*class="size-4 shrink-0 text-green"[^>]*aria-hidden="true"#', $html);
        self::assertStringContainsString('<span>Read</span>', $html);
    }

    public function testAnIconCellWithoutAHintHasNoTooltip(): void
    {
        $rows = $this->rows();
        $rows[0]['cells']['name'] = ['text' => 'Queued', 'icon' => 'send'];

        $html = $this->render(['rows' => $rows]);

        self::assertMatchesRegularExpression('#<span class="inline-flex items-center gap-1.5" data-icon-cell="send"><svg[^>]*class="size-4 shrink-0 text-muted"#', $html);
    }

    public function testNumericCellsAreRendered(): void
    {
        $rows = $this->rows();
        $rows[0]['cells']['balance'] = 42;

        self::assertStringContainsString('>42<', $this->render(['rows' => $rows]));
    }

    public function testTotalsRow(): void
    {
        $html = $this->render(['totals' => ['balance' => '3 400']]);

        self::assertStringContainsString('<tfoot', $html);
        self::assertStringContainsString('3 400', $html);
        self::assertStringContainsString('Celkem', $html);
    }

    public function testAListOfTotalsIsOneFooterRowEach(): void
    {
        $crawler = new Crawler($this->render(['totals' => [['name' => 'Total one-off', 'balance' => '3 400'], ['name' => 'Total monthly', 'balance' => '900']]]));
        $rows = $crawler->filter('tfoot tr');

        self::assertCount(2, $rows);
        self::assertSame(['Total one-off', '3 400'], [trim($rows->eq(0)->filter('td')->first()->text()), trim($rows->eq(0)->filter('td')->last()->text())]);
        self::assertSame('Total monthly', trim($rows->eq(1)->filter('td')->first()->text()));
        // One divider above the footer, none between its rows.
        self::assertStringContainsString('border-t', (string) $rows->eq(0)->filter('td')->first()->attr('class'));
        self::assertStringNotContainsString('border-t', (string) $rows->eq(1)->filter('td')->first()->attr('class'));
    }

    public function testATotalIsText(): void
    {
        $table = new DataTable();
        $table->columns = [['key' => 'name', 'label' => 'Name'], ['key' => 'balance', 'label' => 'Balance', 'align' => 'right']];
        $table->totals = ['balance' => 0];
        $table->validate();

        self::assertSame([[['align' => 'left', 'text' => '', 'phone' => true, 'wide' => false], ['align' => 'right', 'text' => '0', 'phone' => true, 'wide' => false]]], $table->totalRows());
    }

    public function testZeroTotalIsRendered(): void
    {
        $html = $this->render(['totals' => ['balance' => 0, 'name' => '']]);

        self::assertMatchesRegularExpression('#<td[^>]*>\s*0\s*</td>#', $html);
    }

    public function testEveryRowWithALinkIsClickableAndTintsOnHoverAndFocus(): void
    {
        $crawler = new Crawler($this->render());
        self::assertSame('row-link', $crawler->filter('[data-controller]')->first()->attr('data-controller'));
        self::assertStringContainsString('cursor-pointer', (string) $crawler->filter('tbody tr')->first()->attr('class'));
        $cell = explode(' ', (string) $crawler->filter('tbody td')->first()->attr('class'));
        self::assertContains('group-hover:bg-frame', $cell);
        self::assertContains('group-focus-within:bg-frame', $cell);
        self::assertStringNotContainsString('hover:underline', (string) $crawler->filter('[data-row-link]')->first()->attr('class'), 'The tint shows the row opens, not an underline.');

        $selectable = new Crawler($this->render(['selectable' => true]));
        self::assertSame('row-link table-selection', $selectable->filter('[data-controller]')->first()->attr('data-controller'));
    }

    public function testARowWithoutALinkIsNotClickable(): void
    {
        $html = $this->render(['rows' => [['id' => 'a1', 'cells' => ['name' => 'Payment']]]]);

        self::assertStringNotContainsString('cursor-pointer', $html);
    }

    public function testLinkedRecordsAreChipsOfTheirOwn(): void
    {
        $rows = [['id' => 'a1', 'href' => '/payments/a1', 'cells' => ['name' => 'Payment', 'paid' => ['links' => [['text' => '20260001', 'href' => '/invoices/1/edit']]]]]];
        $crawler = new Crawler($this->render(['columns' => [['key' => 'name', 'label' => 'Name'], ['key' => 'paid', 'label' => 'Paid']], 'rows' => $rows]));
        $chip = $crawler->filter('[data-links] a[data-chip]');

        self::assertCount(1, $chip);
        self::assertSame('/invoices/1/edit', $chip->attr('href'));
        self::assertNull($chip->attr('data-row-link'));
        // At least the 24 px target of WCAG 2.5.8.
        self::assertContains('h-6', explode(' ', (string) $chip->attr('class')));
    }

    public function testRowMenuItemsAreCompact(): void
    {
        $rows = [['id' => 'a1', 'href' => '/a1', 'cells' => ['name' => 'A'], 'actions' => [['label' => 'Edit', 'href' => '/a1/edit']]]];
        $crawler = new Crawler($this->render(['columns' => [['key' => 'name', 'label' => 'Name']], 'rows' => $rows]));

        self::assertContains('min-h-8', explode(' ', (string) $crawler->filter('[role="menuitem"]')->attr('class')));
    }

    public function testNoTotalsNoFooterRow(): void
    {
        self::assertStringNotContainsString('<tfoot', $this->render());
    }

    public function testEmptyRowsRenderTheEmptySlotInsteadOfATable(): void
    {
        $html = $this->render(['rows' => []], ['empty' => '<p>No contacts yet</p>']);

        self::assertStringContainsString('<p>No contacts yet</p>', $html);
        self::assertStringNotContainsString('<table', $html);
    }

    public function testEmptyRowsWithoutSlotRenderDefaultEmptyState(): void
    {
        $html = $this->render(['rows' => []]);

        self::assertStringContainsString('Zatím tu nic není', $html);
        self::assertStringNotContainsString('<table', $html);
    }

    public function testFooterSlot(): void
    {
        $html = $this->render([], ['footer' => '<span>1-2 of 2</span>']);

        self::assertStringContainsString('<span>1-2 of 2</span>', $html);
        self::assertStringContainsString('border-t', $html);
    }

    public function testNoFooterWithoutSlot(): void
    {
        self::assertStringNotContainsString('data-table-footer', $this->render());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalid(): iterable
    {
        yield 'column without key' => [['columns' => [['label' => 'A']]]];
        yield 'column without label' => [['columns' => [['key' => 'a']]]];
        yield 'column with bad align' => [['columns' => [['key' => 'a', 'label' => 'A', 'align' => 'middle']]]];
        yield 'sortable without href' => [['columns' => [['key' => 'a', 'label' => 'A', 'sortable' => true]]]];
        yield 'sortable with unsafe href' => [['columns' => [['key' => 'a', 'label' => 'A', 'sortable' => true, 'href' => 'javascript:alert(1)']]]];
        yield 'bad sort direction' => [['columns' => [['key' => 'a', 'label' => 'A', 'sortable' => true, 'href' => '/x', 'sort' => 'up']]]];
        yield 'row without cells' => [['rows' => [['id' => 'a']]]];
        yield 'row with unsafe href' => [['rows' => [['id' => 'a', 'href' => 'javascript:alert(1)', 'cells' => []]]]];
        yield 'selectable row without id' => [['selectable' => true, 'rows' => [['cells' => ['name' => 'x']]]]];
        yield 'cell with unknown tone' => [['rows' => [['cells' => ['name' => ['text' => 'x', 'tone' => 'violet']]]]]];
        yield 'cell with object value' => [['rows' => [['cells' => ['name' => new \stdClass()]]]]];
        yield 'array cell without text' => [['rows' => [['cells' => ['name' => ['tone' => 'red']]]]]];
        yield 'icon cell without text' => [['rows' => [['cells' => ['name' => ['icon' => 'send']]]]]];
        yield 'icon cell with an icon that is not a name' => [['rows' => [['cells' => ['name' => ['text' => 'x', 'icon' => ['send']]]]]]];
        yield 'icon cell with an unknown icon' => [['rows' => [['cells' => ['name' => ['text' => 'x', 'icon' => 'rocket']]]]]];
        yield 'icon cell with an unknown tone' => [['rows' => [['cells' => ['name' => ['text' => 'x', 'icon' => 'send', 'tone' => 'violet']]]]]];
        yield 'report with a selection' => [['rowHeader' => true, 'selectable' => true]];
        yield 'report whose rows are reordered' => [['rowHeader' => true, 'reorder' => ['url' => '/reorder', 'token' => 'tok', 'label' => 'Move']]];
        yield 'row of an unknown kind' => [['rows' => [['kind' => 'sum', 'cells' => []]]]];
        yield 'row of a kind that is not a string' => [['rows' => [['kind' => 5, 'cells' => []]]]];
        yield 'row group that is not an array' => [['rows' => [['group' => 'a', 'cells' => []]]]];
        yield 'row group without a label' => [['rows' => [['group' => ['key' => 'a'], 'cells' => []]]]];
        yield 'row group with a bad badge' => [['rows' => [['group' => ['key' => 'a', 'label' => 'A', 'badge' => ['label' => 'x', 'tone' => 'violet']], 'cells' => []]]]];
        yield 'figure that is not a text' => [['rows' => [['cells' => ['name' => ['figure' => 5]]]]]];
        yield 'figure with an unsafe href' => [['rows' => [['cells' => ['name' => ['figure' => '5', 'href' => 'javascript:alert(1)']]]]]];
        yield 'figure that opens nowhere known' => [['rows' => [['cells' => ['name' => ['figure' => '5', 'href' => '/x', 'opens' => 'window']]]]]];
        yield 'figure with a bad badge' => [['rows' => [['cells' => ['name' => ['figure' => '5', 'badge' => 'new']]]]]];
        yield 'row alert without a text' => [['rows' => [['cells' => ['name' => 'x'], 'alert' => ['column' => 'name']]]]];
        yield 'row alert with a text that is not a string' => [['rows' => [['cells' => ['name' => 'x'], 'alert' => ['text' => 5, 'column' => 'name']]]]];
        yield 'row alert with an empty text' => [['rows' => [['cells' => ['name' => 'x'], 'alert' => ['text' => '', 'column' => 'name']]]]];
        yield 'row alert with an unsafe href' => [['rows' => [['cells' => ['name' => 'x'], 'alert' => ['text' => 'Failed.', 'column' => 'name', 'href' => 'javascript:alert(1)', 'action' => 'Fix']]]]];
        yield 'row alert with an href that is not a string' => [['rows' => [['cells' => ['name' => 'x'], 'alert' => ['text' => 'Failed.', 'column' => 'name', 'href' => 5, 'action' => 'Fix']]]]];
        yield 'row alert with an action that is not a string' => [['rows' => [['cells' => ['name' => 'x'], 'alert' => ['text' => 'Failed.', 'column' => 'name', 'href' => '/fix', 'action' => 5]]]]];
        yield 'row alert with an empty action' => [['rows' => [['cells' => ['name' => 'x'], 'alert' => ['text' => 'Failed.', 'column' => 'name', 'href' => '/fix', 'action' => '']]]]];
    }

    /**
     * @param array<string, mixed> $props
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid')]
    public function testInvalidInputThrows(array $props): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->mountTwigComponent('Ui:DataTable', $props + ['columns' => self::COLUMNS, 'rows' => [], 'caption' => 'x']);
    }

    public function testAPersonCellShowsTheInitialsOnAColourTheSeedAlwaysPicks(): void
    {
        $rows = [
            ['id' => 'a1', 'href' => '/people/a1', 'cells' => ['name' => ['avatar' => 'user-1', 'text' => 'Jana Nováková Example'], 'email' => 'jana@example.com', 'balance' => '']],
            ['id' => 'b2', 'cells' => ['name' => ['avatar' => 'user-2', 'text' => 'Šimon'], 'email' => null, 'balance' => '']],
        ];

        $crawler = new Crawler($this->render(['rows' => $rows]));

        $first = $crawler->filter('[data-avatar-cell]')->eq(0);
        self::assertSame('JN', trim($first->filter('[aria-hidden="true"]')->text()));
        self::assertStringContainsString(Avatar::tone('user-1'), (string) $first->filter('[aria-hidden="true"]')->attr('class'));
        self::assertSame('/people/a1', $first->filter('a')->attr('href'));
        self::assertSame('Š', trim($crawler->filter('[data-avatar-cell]')->eq(1)->filter('[aria-hidden="true"]')->text()));
        self::assertSame('Šimon', $crawler->filter('[data-avatar-cell]')->eq(1)->filter('span span')->last()->text());
        self::assertSame(Avatar::tone('user-1'), Avatar::tone('user-1'));
        self::assertContains(Avatar::tone('user-2'), Avatar::TONES);
    }

    public function testAPersonCellOfAUserWithAPhotoShowsThePhoto(): void
    {
        $rows = [
            ['id' => 'a1', 'cells' => ['name' => ['avatar' => 'user-1', 'user' => TestPersonPhotos::USER, 'text' => 'Jana Example'], 'email' => null, 'balance' => '']],
            ['id' => 'b2', 'cells' => ['name' => ['avatar' => 'user-2', 'user' => null, 'text' => 'Petr Example'], 'email' => null, 'balance' => '']],
        ];

        $cells = new Crawler($this->render(['rows' => $rows]))->filter('[data-avatar-cell]');

        self::assertSame(TestPersonPhotos::URL, $cells->eq(0)->filter('img[data-avatar-photo]')->attr('src'));
        self::assertCount(0, $cells->eq(1)->filter('img'));
    }

    #[\PHPUnit\Framework\Attributes\DoesNotPerformAssertions]
    public function testAPersonCellNeedsANameAndASeed(): void
    {
        foreach ([['avatar' => 'user-1', 'text' => ''], ['avatar' => 1, 'text' => 'Jana'], ['avatar' => 'user-1', 'text' => 5], ['avatar' => 'user-1'], ['avatar' => 'user-1', 'user' => 5, 'text' => 'Jana']] as $cell) {
            try {
                $this->mountTwigComponent('Ui:DataTable', ['columns' => self::COLUMNS, 'rows' => [['id' => 'a1', 'cells' => ['name' => $cell]]]]);
                self::fail('A person cell without a name or seed was accepted.');
            } catch (\InvalidArgumentException) {
            }
        }
    }

    public function testACellWithAnEditIsChangedInPlaceAndReadsAsItsValue(): void
    {
        $edit = ['action' => '/tasks/t1/status', 'name' => 'status', 'label' => 'Status', 'value' => 's-2', 'token' => 'tok', 'fields' => ['return' => '/projects/p1'], 'options' => [['value' => 's-1', 'label' => 'Open'], ['value' => 's-2', 'label' => 'In progress']]];
        $rows = [
            ['id' => 't1', 'cells' => ['name' => 'Task', 'email' => ['text' => 'In progress', 'tone' => 'amber', 'edit' => $edit], 'balance' => ['edit' => $edit + ['value' => '']]]],
            ['id' => 't2', 'cells' => ['name' => 'Task', 'email' => ['text' => 'Open', 'edit' => $edit], 'balance' => '']],
        ];

        $crawler = new Crawler($this->render(['rows' => $rows]));

        $status = $crawler->filter('#edit-t1-email-button');
        self::assertSame('Status: In progress', preg_replace('/\s+/', ' ', trim($status->text())));
        self::assertStringContainsString('bg-badge-amber', (string) $status->filter('span')->last()->attr('class'));
        self::assertSame('/tasks/t1/status', $crawler->filter('form[data-inline-edit]')->first()->attr('action'));
        // A text alone reads as text; an edit alone as no value.
        self::assertSame('Status: Open', preg_replace('/\s+/', ' ', trim($crawler->filter('#edit-t2-email-button')->text())));
        self::assertSame('Nezadáno', $crawler->filter('#edit-t1-balance-button [data-empty-value]')->text());

        // The trigger's padding and border lie outside the text, so the value starts where its header does.
        $cell = explode(' ', (string) $status->closest('td')?->attr('class'));
        self::assertContains('[&_[data-inline-edit-trigger]]:-mx-[7px]', $cell);
        self::assertContains('[&_[data-person-picker-trigger]]:-mx-[7px]', $cell);
        // What holds the trigger is 14 px narrower than the trigger, so a cap at 100 % would cut its text however wide the column is.
        self::assertContains('[&_[data-inline-edit-trigger]]:max-w-[calc(100%+14px)]', $cell);
        self::assertContains('[&_[data-person-picker-trigger]]:max-w-[calc(100%+14px)]', $cell);
        self::assertNotContains('[&_[data-inline-edit-trigger]]:-mx-[7px]', explode(' ', (string) $crawler->filter('tbody tr')->eq(1)->filter('td')->last()->attr('class')), 'a cell without an edit keeps its place');
    }

    public function testAnEditOfACellMustBeAnArray(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->mountTwigComponent('Ui:DataTable', ['columns' => self::COLUMNS, 'rows' => [['id' => 'a1', 'cells' => ['name' => ['edit' => 'status']]]]]);
    }

    public function testABadgesCellShowsEachBadgeWithItsTone(): void
    {
        $rows = [['id' => 'a1', 'cells' => ['name' => 'Task', 'email' => ['badges' => [['label' => 'Bug', 'tone' => 'red'], ['label' => 'Design']]], 'balance' => '']]];

        $crawler = new Crawler($this->render(['rows' => $rows]));

        $badges = $crawler->filter('[data-badges] > *');
        self::assertSame(['Bug', 'Design'], $badges->each(static fn (Crawler $badge): string => trim($badge->text())));
        self::assertStringContainsString('bg-badge-red', (string) $badges->eq(0)->attr('class'));
        self::assertStringContainsString('bg-badge-gray', (string) $badges->eq(1)->attr('class'));
    }

    public function testAFlaggedCellKeepsItsLinkAndShowsTheBadgeAfterIt(): void
    {
        $rows = [['id' => 'a1', 'href' => '/tasks/a1', 'cells' => ['name' => ['text' => 'Logo', 'flag' => ['label' => 'Private', 'tone' => 'gray', 'icon' => 'lock']], 'email' => ['text' => 'Plain', 'flag' => ['label' => 'Mark', 'tone' => 'amber']], 'balance' => '']]];

        $crawler = new Crawler($this->render(['rows' => $rows]));

        $cells = $crawler->filter('[data-flag-cell]');
        self::assertCount(2, $cells);
        self::assertSame('/tasks/a1', $cells->eq(0)->filter('a[data-row-link]')->attr('href'));
        self::assertSame('Logo', $cells->eq(0)->filter('a')->text());
        self::assertSame('Private', trim($cells->eq(0)->filter('span.rounded-sm')->text()));
        self::assertStringContainsString('bg-badge-gray', (string) $cells->eq(0)->filter('span.rounded-sm')->attr('class'));
        self::assertCount(1, $cells->eq(0)->filter('span.rounded-sm svg'));
        self::assertCount(0, $cells->eq(1)->filter('a'));
        self::assertSame('Plain', $cells->eq(1)->filter('span.truncate')->text());
        self::assertStringContainsString('bg-badge-amber', (string) $cells->eq(1)->filter('span.rounded-sm')->attr('class'));
        self::assertCount(0, $cells->eq(1)->filter('svg'));
    }

    public function testACellShowsTheBadgesOtherModulesAddAfterItsText(): void
    {
        $rows = [['id' => 'a1', 'cells' => ['name' => ['text' => 'Hosting', 'flags' => [['label' => 'Rebills Cloud Host', 'tone' => 'gray'], ['label' => 'Late', 'tone' => 'amber']]]]]];

        $crawler = new Crawler($this->render(['rows' => $rows]));

        $cell = $crawler->filter('[data-flags-cell]');
        self::assertSame('Hosting', $cell->filter('span.truncate')->first()->text());
        self::assertSame(['Rebills Cloud Host', 'Late'], $cell->filter('[data-cell-flag]')->each(static fn (Crawler $badge): string => trim($badge->text())));
        self::assertSame('Rebills Cloud Host', $cell->filter('[data-cell-flag]')->first()->attr('title'));
        self::assertStringContainsString('bg-badge-amber', (string) $cell->filter('[data-cell-flag]')->last()->attr('class'));

        foreach ([['flags' => [['label' => 'x', 'tone' => 'gray']]], ['text' => 'T', 'flags' => []], ['text' => 'T', 'flags' => [['label' => 'x', 'tone' => 'violet']]]] as $wrong) {
            try {
                $this->mountTwigComponent('Ui:DataTable', ['columns' => self::COLUMNS, 'rows' => [['id' => 'a1', 'cells' => ['name' => $wrong]]]]);
                self::fail('A cell with badges after it needs a text and known badges.');
            } catch (\InvalidArgumentException) {
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\DoesNotPerformAssertions]
    public function testAFlaggedCellNeedsATextAndAKnownBadge(): void
    {
        foreach ([['flag' => ['label' => 'x']], ['text' => '', 'flag' => ['label' => 'x']], ['text' => 'T', 'flag' => ['tone' => 'gray']], ['text' => 'T', 'flag' => ['label' => 'x', 'tone' => 'violet']], ['text' => 'T', 'flag' => ['label' => 'x', 'icon' => 'no-such-icon']]] as $cell) {
            try {
                $this->mountTwigComponent('Ui:DataTable', ['columns' => self::COLUMNS, 'rows' => [['id' => 'a1', 'cells' => ['name' => $cell]]]]);
                self::fail('A flagged cell without a text or with an unknown badge was accepted.');
            } catch (\InvalidArgumentException) {
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\DoesNotPerformAssertions]
    public function testABadgesCellNeedsBadgesWithLabelsAndKnownTones(): void
    {
        foreach ([['badges' => []], ['badges' => [['tone' => 'red']]], ['badges' => [['label' => 'Bug', 'tone' => 'violet']]], ['badges' => 'Bug']] as $cell) {
            try {
                $this->mountTwigComponent('Ui:DataTable', ['columns' => self::COLUMNS, 'rows' => [['id' => 'a1', 'cells' => ['name' => $cell]]]]);
                self::fail('A badges cell without valid badges was accepted.');
            } catch (\InvalidArgumentException) {
            }
        }
    }

    public function testAChildRowIsIndentedUnderTheRowBeforeIt(): void
    {
        $rows = [
            ['id' => 'a1', 'href' => '/tasks/a1', 'cells' => ['name' => 'Task', 'email' => '', 'balance' => '']],
            ['id' => 'b2', 'href' => '/tasks/b2', 'child' => true, 'cells' => ['name' => 'Subtask', 'email' => '', 'balance' => '']],
        ];

        $crawler = new Crawler($this->render(['rows' => $rows]));

        self::assertCount(1, $crawler->filter('tbody tr[data-row-child]'));
        $child = $crawler->filter('tbody tr')->eq(1);
        self::assertNotNull($child->attr('data-row-child'));
        self::assertStringContainsString('text-small', (string) $child->attr('class'));
        self::assertStringContainsString('pl-10', (string) $child->filter('td')->eq(0)->attr('class'));
        self::assertStringNotContainsString('pl-10', (string) $crawler->filter('tbody tr')->eq(0)->filter('td')->eq(0)->attr('class'));
    }

    public function testAReportNamesEachRowByItsFirstColumnWhichStaysInPlace(): void
    {
        $rows = [['id' => 'a', 'cells' => ['name' => 'Income', 'email' => '1', 'balance' => '2']]];

        $crawler = new Crawler($this->render(['rows' => $rows, 'rowHeader' => true]));

        self::assertSame('Income', $crawler->filter('tbody tr > th[scope="row"]')->text());
        self::assertCount(2, $crawler->filter('tbody tr > td'));
        self::assertStringContainsString(' sticky left-0 z-10', (string) $crawler->filter('tbody th')->attr('class'));
        self::assertStringContainsString(' bg-white', (string) $crawler->filter('tbody th')->attr('class'), 'What scrolls under it is covered.');
        self::assertStringContainsString(' sticky left-0 z-20', (string) $crawler->filter('thead th')->first()->attr('class'));
        self::assertCount(1, $crawler->filter('thead th.sticky'));
        self::assertCount(1, $crawler->filter('.isolate.overflow-x-auto'), 'Its layers stay inside the scroller.');
        self::assertSame(['name', 'email', 'balance'], $crawler->filter('thead th')->each(static fn (Crawler $head): string => (string) $head->attr('data-key')));

        $list = new Crawler($this->render(['rows' => $rows]));
        self::assertCount(0, $list->filter('tbody th, .sticky, .isolate'));
    }

    public function testTheKindOfARowSaysHowItReads(): void
    {
        $row = static fn (string $kind): array => ['id' => $kind, 'kind' => $kind, 'cells' => ['name' => $kind, 'email' => '1', 'balance' => '2']];

        $crawler = new Crawler($this->render(['rows' => array_map($row, ['detail', 'subtotal', 'total', 'closing']), 'rowHeader' => true]));

        self::assertSame(['detail', 'subtotal', 'total', 'closing'], $crawler->filter('tbody tr')->each(static fn (Crawler $tr): string => (string) $tr->attr('data-row-kind')));
        $head = static fn (string $kind): string => (string) $crawler->filter('tr[data-row-kind="'.$kind.'"] th')->attr('class');
        $cell = static fn (string $kind): string => (string) $crawler->filter('tr[data-row-kind="'.$kind.'"] td')->first()->attr('class');
        self::assertStringContainsString(' pl-8 font-normal text-muted bg-white', $head('detail'));
        self::assertStringNotContainsString('font-semibold', $cell('detail'));
        self::assertStringContainsString(' pl-8 font-semibold text-ink bg-white', $head('subtotal'));
        self::assertStringContainsString(' font-semibold text-ink bg-white', $head('total'));
        self::assertStringNotContainsString('pl-8', $head('total'));
        self::assertStringContainsString(' font-semibold text-ink', $cell('total'));
        self::assertStringContainsString(' bg-head', $head('closing'));
        self::assertStringContainsString(' bg-head', $cell('closing'));
        self::assertStringNotContainsString('bg-white', $head('closing'));
    }

    public function testRowsOfAGroupStandUnderTheRowThatNamesIt(): void
    {
        $row = static fn (string $id, ?string $group): array => ['id' => $id, 'cells' => ['name' => $id, 'email' => '', 'balance' => '']] + (null === $group ? [] : ['group' => ['key' => $group, 'label' => 'Group '.$group] + ('b' === $group ? ['badge' => ['label' => 'Paid', 'tone' => 'green']] : [])]);

        $crawler = new Crawler($this->render(['rows' => [$row('1', null), $row('2', 'a'), $row('3', 'a'), $row('4', 'b'), $row('5', null)], 'rowHeader' => true]));

        self::assertSame([['1'], ['2', '3'], ['4'], ['5']], $crawler->filter('tbody')->each(static fn (Crawler $body): array => $body->filter('tr[data-id]')->each(static fn (Crawler $tr): string => (string) $tr->attr('data-id'))));
        self::assertSame(['a', 'b'], $crawler->filter('tbody[data-row-group]')->each(static fn (Crawler $body): string => (string) $body->attr('data-row-group')));
        $names = $crawler->filter('th[scope="rowgroup"]');
        self::assertSame(['Group a', 'Group b Paid'], $names->each(static fn (Crawler $name): string => trim((string) preg_replace('/\s+/', ' ', $name->text()))));
        self::assertSame('3', $names->first()->attr('colspan'));
        self::assertSame('Paid', trim($names->last()->filter('[data-row-group-badge]')->text()));
        self::assertCount(0, $names->first()->filter('[data-row-group-badge]'));
        // Only the last row of the card has no line of its own.
        self::assertSame([false, false, false, false, true], $crawler->filter('tr[data-id]')->each(static fn (Crawler $tr): bool => str_contains((string) $tr->filter('td')->first()->attr('class'), 'group-last:border-b-0')));
    }

    public function testTheNameOfAGroupSpansTheSelectionAndTheActionsToo(): void
    {
        $row = ['id' => '1', 'group' => ['key' => 'a', 'label' => 'A'], 'cells' => ['name' => 'x', 'email' => '', 'balance' => ''], 'actions' => [['label' => 'Edit', 'href' => '/edit', 'method' => 'GET']]];

        self::assertSame('5', new Crawler($this->render(['rows' => [$row], 'selectable' => true]))->filter('th[scope="rowgroup"]')->attr('colspan'));
        self::assertSame('5', new Crawler($this->render(['rows' => [$row], 'reorder' => ['url' => '/reorder', 'token' => 'tok', 'label' => 'Move']]))->filter('th[scope="rowgroup"]')->attr('colspan'));
    }

    public function testAFigureOpensWhatIsBehindItAndWarnsInWords(): void
    {
        $rows = [['id' => 'a', 'kind' => 'closing', 'cells' => [
            'name' => ['figure' => '1 200', 'href' => '/items', 'label' => '1 200, the items of November', 'badge' => ['label' => 'Missing', 'tone' => 'amber']],
            'email' => ['figure' => '-50', 'alert' => 'Below the minimum'],
            'balance' => ['figure' => '', 'none' => 'Nothing'],
        ]], ['id' => 'b', 'cells' => ['name' => ['figure' => '', 'href' => '/items', 'opens' => 'page'], 'email' => ['figure' => '7', 'alert' => ''], 'balance' => ['figure' => '', 'href' => '/x', 'opens' => 'dialog']]]];

        $crawler = new Crawler($this->render(['rows' => $rows]));

        $link = $crawler->filter('tr[data-id="a"] a');
        self::assertSame(['/items', '', 'dialog', '1 200, the items of November', '1 200'], [$link->attr('href'), $link->attr('data-sheet'), $link->attr('aria-haspopup'), $link->attr('aria-label'), $link->text()]);
        self::assertSame('Missing', trim($crawler->filter('[data-figure-badge]')->text()));
        $alert = $crawler->filter('td[data-cell-alert]');
        self::assertCount(1, $alert);
        self::assertSame('-50 Below the minimum', trim((string) preg_replace('/\s+/', ' ', $alert->text())));
        self::assertStringContainsString(' text-badge-red-text font-semibold bg-badge-red', (string) $alert->attr('class'));
        self::assertStringNotContainsString('bg-head', (string) $alert->attr('class'));
        $none = $crawler->filter('tr[data-id="a"] td')->last();
        self::assertSame('–Nothing', $none->text());
        self::assertSame('Nothing', $none->filter('.sr-only')->text());
        $page = $crawler->filter('tr[data-id="b"] a')->first();
        self::assertSame(['/items', null, null, null, '–'], [$page->attr('href'), $page->attr('data-sheet'), $page->attr('aria-haspopup'), $page->attr('aria-label'), $page->text()]);
        self::assertNotNull($crawler->filter('tr[data-id="b"] a')->last()->attr('data-dialog'));
        self::assertCount(0, $crawler->filter('tr[data-id="b"] .sr-only'));
    }

    public function testAColumnsHeaderHasASecondLine(): void
    {
        $columns = [['key' => 'a', 'label' => 'A'], ['key' => 'b', 'label' => 'November', 'detail' => '2026'], ['key' => 'c', 'label' => 'C', 'detail' => ''], ['key' => 'd', 'label' => 'D', 'detail' => 5]];

        foreach ([false, true] as $resizable) {
            $heads = new Crawler($this->render(['columns' => $columns, 'rows' => [['id' => 'x', 'cells' => []]], 'resizable' => $resizable]))->filter('thead th');
            self::assertStringContainsString('November 2026', (string) preg_replace('/\s+/', ' ', $heads->eq(1)->text()));
            self::assertSame('2026', $heads->eq(1)->filter('span.block')->text());
            self::assertCount(1, $heads->filter('span.block'));
        }
    }

    public function testAnUnreadRowHasADotTheWordForAScreenReaderAndABoldLink(): void
    {
        $rows = [
            ['id' => 'a1', 'href' => '/tasks/a1', 'unread' => true, 'secondary' => 'Website', 'cells' => ['name' => 'New', 'email' => 'x@example.com', 'balance' => '']],
            ['id' => 'b2', 'href' => '/tasks/b2', 'unread' => false, 'cells' => ['name' => 'Seen', 'email' => '', 'balance' => '']],
            ['id' => 'c3', 'href' => '/tasks/c3', 'cells' => ['name' => 'Plain', 'email' => '', 'balance' => '']],
        ];

        $crawler = new Crawler($this->render(['rows' => $rows]));

        $unread = $crawler->filter('tbody tr')->eq(0)->filter('td')->eq(0);
        $mark = $unread->filter('[data-unread]');
        self::assertSame('true', $mark->attr('data-unread'));
        self::assertStringContainsString('[&_a]:font-semibold', (string) $mark->attr('class'));
        self::assertStringContainsString('bg-green', (string) $mark->filter('[aria-hidden="true"]')->attr('class'));
        self::assertSame('Nepřečteno:', trim($mark->filter('.sr-only')->text()));
        self::assertSame('/tasks/a1', $mark->filter('a[data-row-link]')->attr('href'));
        // The line a phone shows under the title stays outside the mark.
        self::assertCount(0, $mark->filter('[data-row-secondary]'));
        self::assertCount(1, $unread->filter('[data-row-secondary]'));
        // Only the first cell carries it.
        self::assertCount(0, $crawler->filter('tbody tr')->eq(0)->filter('td')->eq(1)->filter('[data-unread]'));

        $read = $crawler->filter('tbody tr')->eq(1)->filter('[data-unread]');
        self::assertSame('false', $read->attr('data-unread'));
        self::assertStringContainsString('[&_a]:font-normal', (string) $read->attr('class'));
        self::assertStringNotContainsString('bg-green', (string) $read->filter('[aria-hidden="true"]')->attr('class'));
        self::assertCount(0, $read->filter('.sr-only'));

        self::assertCount(0, $crawler->filter('tbody tr')->eq(2)->filter('[data-unread]'));
    }

    public function testOnlyTrueMarksARowUnread(): void
    {
        $rows = [['id' => 'a1', 'href' => '/tasks/a1', 'unread' => 'yes', 'cells' => ['name' => 'Odd', 'email' => '', 'balance' => '']]];

        $crawler = new Crawler($this->render(['rows' => $rows]));

        self::assertSame('false', $crawler->filter('[data-unread]')->attr('data-unread'));
    }
}
