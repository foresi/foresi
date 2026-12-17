<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Application;

/**
 * A tag of the firm as a task shows it: its colour is a tone of Ui:Badge.
 */
final readonly class TaskTag
{
    public function __construct(public string $id, public string $name, public string $colour)
    {
    }

    /**
     * @return array{id: string, name: string, colour: string} as the REST API and MCP give it
     */
    public function toArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'colour' => $this->colour];
    }

    /**
     * @return array{label: string, tone: string} as Ui:Badge takes it
     */
    public function badge(): array
    {
        return ['label' => $this->name, 'tone' => $this->colour];
    }
}
