<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Ui;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Text and background pairs used by the components must reach WCAG AA (4.5:1),
 * with colours read from the tokens in app.css.
 */
final class ContrastTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pairs(): iterable
    {
        yield 'muted on white' => ['muted', 'white'];
        yield 'muted on frame' => ['muted', 'frame'];
        yield 'muted on frame hover' => ['muted', 'frame-hover'];
        yield 'text on frame hover' => ['text', 'frame-hover'];
        yield 'muted on head' => ['muted', 'head'];
        yield 'muted on badge gray' => ['muted', 'badge-gray'];
        yield 'muted on green tint' => ['muted', 'green-tint'];
        yield 'ink on white' => ['ink', 'white'];
        yield 'text on white' => ['text', 'white'];
        yield 'white on green' => ['white', 'green'];
        yield 'white on green hover' => ['white', 'green-hover'];
        yield 'green on green tint' => ['green', 'green-tint'];
        yield 'badge gray' => ['badge-gray-text', 'badge-gray'];
        yield 'badge green' => ['badge-green-text', 'badge-green'];
        yield 'badge amber' => ['badge-amber-text', 'badge-amber'];
        yield 'badge red' => ['badge-red-text', 'badge-red'];
        yield 'badge blue' => ['badge-blue-text', 'badge-blue'];
        yield 'badge purple' => ['badge-purple-text', 'badge-purple'];
        yield 'badge teal' => ['badge-teal-text', 'badge-teal'];
        yield 'badge pink' => ['badge-pink-text', 'badge-pink'];
        yield 'badge red text on white' => ['badge-red-text', 'white'];
        yield 'badge red text on head' => ['badge-red-text', 'head'];
        yield 'code key on head' => ['green', 'head'];
        yield 'code string on head' => ['badge-amber-text', 'head'];
        yield 'code flag on head' => ['badge-green-text', 'head'];
    }

    /**
     * Control states (WCAG 2.2 SC 1.4.11 non-text contrast, 3:1): the error edge, the selected
     * edge and the focus ring. The resting edge is soft on purpose; see testTheControlEdgeIsSoft().
     *
     * @return iterable<string, array{string, string}>
     */
    public static function controlBoundaries(): iterable
    {
        yield 'error line on white' => ['badge-red-text', 'white'];
        yield 'selected line and focus ring on white' => ['green', 'white'];
        yield 'focus ring on frame' => ['green', 'frame'];
    }

    /**
     * The resting edge of a field, button and chip is level.io's soft light border (#cdd5df, about
     * 1.5:1 on white) in Foresi's warm grey. Martin chose it on 2026-11-16 knowing it is below the
     * 3:1 of SC 1.4.11; a field is identified by its label. Pinned so it neither drifts into a
     * near-invisible line nor quietly back to the strong edge.
     */
    public function testTheControlEdgeIsSoft(): void
    {
        $ratio = $this->ratio($this->token('control-line'), $this->token('white'));

        self::assertEqualsWithDelta(1.5, $ratio, 0.1, sprintf('control-line on white is %.2f:1', $ratio));
        self::assertGreaterThan($this->ratio($this->token('container'), $this->token('white')), $ratio, 'The control edge is stronger than the edge of a surface.');
    }

    #[DataProvider('controlBoundaries')]
    public function testControlBoundaryMeetsNonTextContrast(string $line, string $background): void
    {
        $ratio = $this->ratio($this->token($line), $this->token($background));

        self::assertGreaterThanOrEqual(3.0, $ratio, sprintf('%s on %s is %.2f:1', $line, $background, $ratio));
    }

    #[DataProvider('pairs')]
    public function testPairMeetsAa(string $foreground, string $background): void
    {
        $ratio = $this->ratio($this->token($foreground), $this->token($background));

        self::assertGreaterThanOrEqual(4.5, $ratio, sprintf('%s on %s is %.2f:1', $foreground, $background, $ratio));
    }

    public function testTheThemeIsTheOnlySourceOfColours(): void
    {
        $css = file_get_contents(dirname(__DIR__, 2).'/src/Ui/assets/theme/app.css');
        self::assertIsString($css);

        // Every colour is a --color-* theme token; no plain alias repeats a value outside the theme.
        preg_match_all('/^\s*--(?!color-)[a-z-]+:\s*#[0-9a-f]{3,8};/mi', $css, $aliases);
        self::assertSame([], $aliases[0]);
        foreach (['divider', 'container', 'control-line'] as $role) {
            self::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/i', $this->token($role), $role);
        }
    }

    private function token(string $name): string
    {
        $css = file_get_contents(dirname(__DIR__, 2).'/src/Ui/assets/theme/app.css');
        self::assertIsString($css);
        self::assertSame(1, preg_match('/--color-'.preg_quote($name, '/').':\s*(#[0-9a-f]{6});/i', $css, $m), $name);

        return $m[1];
    }

    private function ratio(string $a, string $b): float
    {
        $la = $this->luminance($a);
        $lb = $this->luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    private function luminance(string $hex): float
    {
        $channels = array_map(static function (string $c): float {
            $v = hexdec($c) / 255;

            return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, str_split(ltrim($hex, '#'), 2));

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }
}
