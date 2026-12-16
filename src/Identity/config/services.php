<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

use Foresi\Audit\Application\AuditActor;
use Foresi\Audit\Application\TokenAuditActor;
use Foresi\Identity\Application\ManageApiTokens;
use Foresi\Identity\Application\ManagePeople;
use Foresi\Identity\Application\PasswordPolicy;
use Foresi\Identity\Application\StaffCheck;
use Foresi\Identity\Application\UserPhotos;
use Foresi\Identity\Contract\Owners;
use Foresi\Identity\Contract\StaffCheck as StaffCheckContract;
use Foresi\Identity\Infrastructure\Console\McpStdioSignIn;
use Foresi\Identity\Infrastructure\Doctrine\DoctrineOwners;
use Foresi\Identity\Infrastructure\Idempotency\DbalIdempotencyKeys;
use Foresi\Identity\Infrastructure\Photo\FilesystemUserPhotos;
use Foresi\Identity\Infrastructure\Security\ApiTokenHandler;
use Foresi\Identity\Infrastructure\Security\ApiTokenLogin;
use Foresi\Identity\Infrastructure\Security\MembershipActorRole;
use Foresi\Identity\Infrastructure\Security\SecurityAuditActor;
use Foresi\Identity\Infrastructure\Security\TokenApiClient;
use Foresi\Identity\Infrastructure\Security\TokenScopeGuard;
use Foresi\Shared\Application\ActorRole;
use Foresi\Shared\Application\Api\ApiClient;
use Foresi\Shared\Application\Api\IdempotencyKeys;
use Foresi\Shared\Application\Api\ScopeGuard;
use Foresi\Shared\Infrastructure\Mcp\ToolCaller;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;

/*
 * The services of the Identity module, loaded by Foresi\Identity\IdentityBundle.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    // Integration code is registered by the kernel, only when its module is installed (ADR 0033).
    $services->load('Foresi\\Identity\\', '../')
        ->exclude(['../config/', '../Integration/', '../migrations/', '../IdentityBundle.php']);

    // Identity serves the ports of the shared kernel and of Audit: who acts, in which role, through which token.
    // Other modules ask through Foresi\Identity\Contract\StaffCheck (ADR 0044).
    $services->alias(StaffCheckContract::class, StaffCheck::class);
    $services->alias(Owners::class, DoctrineOwners::class);
    $services->alias(AuditActor::class, SecurityAuditActor::class);
    $services->alias(TokenAuditActor::class, SecurityAuditActor::class);
    $services->alias(ActorRole::class, MembershipActorRole::class);
    $services->alias(ApiClient::class, TokenApiClient::class);
    $services->alias(IdempotencyKeys::class, DbalIdempotencyKeys::class);
    $services->alias(ScopeGuard::class, TokenScopeGuard::class);
    $services->alias(ToolCaller::class, McpStdioSignIn::class);

    // The people's own photos, outside the web root, on the storage the instance keeps.
    $container->parameters()->set('app.user_photo_dir', '%kernel.share_dir%/user-photos');
    // Two-factor sign-in is required; an installation whose environment predates the setting keeps it so.
    $container->parameters()->set('env(APP_REQUIRE_2FA)', 'true');
    // Every person must use two-factor sign-in unless APP_REQUIRE_2FA is off; then a password may be the only factor.
    $services->set(PasswordPolicy::class)->arg('$twoFactorRequired', '%env(bool:APP_REQUIRE_2FA)%');

    // A sign-in provider's address is never on the installation's own network (ADR 0060); an operator whose
    // provider is, such as a Keycloak beside Foresi, sets this to true.
    $container->parameters()->set('app.sign_in_providers.allow_private_hosts', false);

    $services->set(FilesystemUserPhotos::class)->arg('$root', param('app.user_photo_dir'));
    $services->alias(UserPhotos::class, FilesystemUserPhotos::class);

    // The mcp firewall also accepts the access tokens of OAuth clients (ADR 0036); the api firewall does not.
    $services->set('foresi.mcp_token_handler', ApiTokenHandler::class)->arg('$acceptsOAuth', true);

    if ('test' === $container->env()) {
        // Only the screens use them, so without Ui the container drops them; the tests use them directly.
        foreach ([ManagePeople::class] as $service) {
            $services->set($service)->public();
        }
        // The MCP server on stdio will sign in with it; until then only the tests do.
        $services->set(ApiTokenLogin::class)->public();
        // Inside the test cache, one directory per ParaTest process, never the real share directory.
        $container->parameters()->set('app.user_photo_dir', '%kernel.cache_dir%/user-photos%env(default::TEST_TOKEN)%');
    }
    if ('e2e' === $container->env()) {
        // Public handles for tests/e2e/seed.php.
        $services->alias('e2e.password_hashers', PasswordHasherFactoryInterface::class)->public();
        $services->alias('e2e.token_storage', 'security.token_storage')->public();
        // The inbox spec's agent proposes suggestions with a token of the owner.
        $services->alias('e2e.manage_api_tokens', ManageApiTokens::class)->public();
    }
};
