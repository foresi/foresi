<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Integration\Ui\Security;

use Foresi\Identity\Application\Provider\AuthorizationAttempt;
use Foresi\Identity\Integration\Ui\Controller\ProviderSignInController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The one address every provider sends people back to (ADR 0060), on the
 * instance's own address DEFAULT_URI, never on the request's Host header: the
 * owner registers it at the provider, which accepts no other. It also keeps the
 * attempt in the session between the trip out and the way back, once.
 */
final readonly class ProviderCallback
{
    public const string ATTEMPT_KEY = 'identity.provider_attempt';

    public function __construct(
        private UrlGeneratorInterface $urls,
        #[Autowire(env: 'DEFAULT_URI')]
        private string $defaultUri,
    ) {
    }

    public function uri(): string
    {
        return rtrim($this->defaultUri, '/').$this->urls->generate(ProviderSignInController::CALLBACK_ROUTE);
    }

    public function keep(SessionInterface $session, AuthorizationAttempt $attempt): void
    {
        $session->set(self::ATTEMPT_KEY, $attempt->toArray());
    }

    /**
     * The attempt of the session, if any, without taking it.
     */
    public function peek(Request $request): ?AuthorizationAttempt
    {
        return $request->hasSession() ? AuthorizationAttempt::fromArray($request->getSession()->get(self::ATTEMPT_KEY)) : null;
    }

    /**
     * The attempt of the session, taken: whatever the answer, it is not used twice.
     */
    public function take(Request $request): ?AuthorizationAttempt
    {
        $attempt = $this->peek($request);
        if ($request->hasSession()) {
            $request->getSession()->remove(self::ATTEMPT_KEY);
        }

        return $attempt;
    }

    /**
     * The parameters the provider sent the person back with, the strings only.
     *
     * @return array<string, string>
     */
    public function response(Request $request): array
    {
        return array_filter($request->query->all(), static fn (mixed $value): bool => \is_string($value));
    }
}
