<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Module;

use Foresi\Shared\Domain\Module\ModuleId;

/**
 * The code one module keeps for another it depends on optionally, such as
 * Foresi\Invoicing\Integration\CashFlow\ for Invoicing and Cash flow. It is
 * loaded only when that other module is installed (ADR 0033).
 *
 * The screens a module adds to another's, such as Margin's panel on Invoicing's
 * invoice, need both that module and Ui: they live in Integration/<Other>/Ui/, an
 * integration of its own whose $with is Ui, loaded only when both are installed.
 */
final readonly class ModuleIntegration
{
    public function __construct(
        public ModuleId $module,
        public ModuleId $uses,
        public string $namespace,
        public string $directory,
        public bool $loaded,
        public ?ModuleId $with = null,
    ) {
    }
}
