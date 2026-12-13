<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Contract;

/**
 * A tag as a record shows it (since module API 3.18): its colour is a tone of
 * Ui:Badge, one of gray, green, amber, red, blue, purple, teal and pink.
 */
final readonly class TagView
{
    public function __construct(public string $id, public string $name, public string $colour)
    {
    }

    /**
     * @return array{id: string, name: string, colour: string} as a record's REST and MCP answers carry it
     */
    public function toArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'colour' => $this->colour];
    }
}
