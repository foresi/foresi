<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Integration\Ui\Column;

use Foresi\Identity\Application\View\PasskeyLists;
use Foresi\Identity\Domain\Passkey;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the person's passkeys: the name, with a passkey whose counter
 * went back flagged; whether it is synced to the person's other devices or kept
 * on one; when it was added and when it last signed them in.
 */
final readonly class PasskeyColumns implements DataSource
{
    public const string LIST = PasskeyLists::KEY;

    public function __construct(private InstanceClock $clock, private TranslatorInterface $translator)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $label = static fn (string $key): string => 'passkeys.column.'.$key;
        $kind = fn (Passkey $passkey): string => $this->translator->trans($passkey->isSynced() ? 'passkeys.kind.synced' : 'passkeys.kind.device');
        $added = fn (Passkey $passkey): string => $this->format($passkey->createdAt());
        $used = fn (Passkey $passkey): string => $passkey->lastUsedAt() instanceof \DateTimeImmutable ? $this->format($passkey->lastUsedAt()) : $this->translator->trans('passkeys.never');

        return [
            new Attribute('name', $label('name'), AttributeType::Text, static fn (Passkey $passkey): string => $passkey->name(), defaultVisible: true, defaultPosition: 10, cell: fn (Passkey $passkey): array|string => $passkey->signCountRegressedAt() instanceof \DateTimeImmutable
                ? ['text' => $passkey->name(), 'flag' => ['label' => $this->translator->trans('passkeys.state.regressed'), 'tone' => 'amber']]
                : $passkey->name(), locked: true, truncate: true),
            new Attribute('kind', $label('kind'), AttributeType::Text, $kind, defaultVisible: true, defaultPosition: 20, cell: $kind, phone: false),
            new Attribute('added', $label('added'), AttributeType::Text, $added, defaultVisible: true, defaultPosition: 30, cell: $added, phone: false),
            new Attribute('last_used', $label('last_used'), AttributeType::Text, $used, defaultVisible: true, defaultPosition: 40, cell: $used, aliases: ['lastUsed']),
        ];
    }

    private function format(\DateTimeImmutable $at): string
    {
        return $at->setTimezone($this->clock->timezone())->format($this->translator->trans('format.datetime'));
    }
}
