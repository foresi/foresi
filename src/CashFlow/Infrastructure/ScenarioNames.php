<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Infrastructure;

use Foresi\CashFlow\Domain\Scenario;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The name a scenario shows under: the one someone gave it, or for the
 * scenario the migration made and nobody renamed, the main plan in the
 * person's language.
 */
final readonly class ScenarioNames
{
    public function __construct(private TranslatorInterface $translator)
    {
    }

    /** The translation key of the main plan's name, for a list that translates its labels itself. */
    public const string DEFAULT_NAME = 'cash_flow.scenario.default_name';

    public function of(Scenario $scenario): string
    {
        return $scenario->name() ?? $this->translator->trans(self::DEFAULT_NAME);
    }
}
