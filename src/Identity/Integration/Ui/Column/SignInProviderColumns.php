<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Integration\Ui\Column;

use Foresi\Identity\Application\Provider\ManageExternalIdentities;
use Foresi\Identity\Application\View\SignInProviderLists;
use Foresi\Identity\Domain\ExternalIdentity;
use Foresi\Identity\Domain\SignInProvider;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the sign-in providers (name, kind, issuer, on or off) and of
 * a person's linked accounts (provider, the account's e-mail when it was
 * linked, when it was linked and last used).
 */
final readonly class SignInProviderColumns implements DataSource
{
    public const string LIST = SignInProviderLists::KEY;
    public const string LINKED_LIST = SignInProviderLists::LINKED_KEY;

    public function __construct(
        private InstanceClock $clock,
        private TranslatorInterface $translator,
        private ManageExternalIdentities $identities,
    ) {
    }

    public function attributes(string $list): iterable
    {
        return match ($list) {
            self::LIST => $this->providers(),
            self::LINKED_LIST => $this->linked(),
            default => [],
        };
    }

    /**
     * @return list<Attribute>
     */
    private function providers(): array
    {
        $label = static fn (string $key): string => 'providers.column.'.$key;
        $kind = fn (SignInProvider $provider): string => $this->translator->trans('providers.kind.'.$provider->kind()->value);
        $state = fn (SignInProvider $provider): string => $this->translator->trans($provider->isEnabled() ? 'providers.state.on' : 'providers.state.off');

        return [
            new Attribute('name', $label('name'), AttributeType::Text, static fn (SignInProvider $provider): string => $provider->name(), defaultVisible: true, defaultPosition: 10, cell: fn (SignInProvider $provider): array|string => $provider->isEnabled()
                ? $provider->name()
                : ['text' => $provider->name(), 'flag' => ['label' => $this->translator->trans('providers.state.off'), 'tone' => 'gray']], locked: true, truncate: true),
            new Attribute('kind', $label('kind'), AttributeType::Text, $kind, defaultVisible: true, defaultPosition: 20, cell: $kind, phone: false),
            new Attribute('issuer', $label('issuer'), AttributeType::Text, static fn (SignInProvider $provider): string => $provider->issuer(), defaultVisible: true, defaultPosition: 30, cell: static fn (SignInProvider $provider): string => $provider->issuer(), phone: false, truncate: true),
            new Attribute('enabled', $label('enabled'), AttributeType::Text, $state, defaultVisible: false, defaultPosition: 40, cell: $state),
        ];
    }

    /**
     * @return list<Attribute>
     */
    private function linked(): array
    {
        $label = static fn (string $key): string => 'linked_accounts.column.'.$key;
        $provider = fn (ExternalIdentity $identity): string => $this->identities->providerName($identity);
        $account = fn (ExternalIdentity $identity): string => $identity->emailAtLink() ?? $this->translator->trans('linked_accounts.no_email');
        $linked = fn (ExternalIdentity $identity): string => $this->format($identity->linkedAt());
        $used = fn (ExternalIdentity $identity): string => $identity->lastUsedAt() instanceof \DateTimeImmutable ? $this->format($identity->lastUsedAt()) : $this->translator->trans('linked_accounts.never');

        return [
            new Attribute('provider', $label('provider'), AttributeType::Text, $provider, defaultVisible: true, defaultPosition: 10, cell: $provider, locked: true, truncate: true),
            new Attribute('account', $label('account'), AttributeType::Text, $account, defaultVisible: true, defaultPosition: 20, cell: $account, truncate: true),
            new Attribute('linked', $label('linked'), AttributeType::Text, $linked, defaultVisible: true, defaultPosition: 30, cell: $linked, phone: false),
            new Attribute('last_used', $label('last_used'), AttributeType::Text, $used, defaultVisible: true, defaultPosition: 40, cell: $used, aliases: ['lastUsed']),
        ];
    }

    private function format(\DateTimeImmutable $at): string
    {
        return $at->setTimezone($this->clock->timezone())->format($this->translator->trans('format.datetime'));
    }
}
