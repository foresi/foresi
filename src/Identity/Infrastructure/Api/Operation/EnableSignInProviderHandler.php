<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Api\Operation;

use Foresi\Identity\Application\Provider\EnableSignInProviderInput;
use Foresi\Identity\Application\Provider\ManageSignInProviders;
use Foresi\Identity\Infrastructure\Api\SignInProviderJson;
use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;

final readonly class EnableSignInProviderHandler implements OperationHandler
{
    public function __construct(private ManageSignInProviders $providers)
    {
    }

    public static function input(): string
    {
        return EnableSignInProviderInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof EnableSignInProviderInput);
        $people = $this->providers->turn($input->providerId, true);
        $provider = $this->providers->get($input->providerId);

        return new OperationOutput(SignInProviderJson::state($provider, $people), SignInProviderJson::sentence($provider, $people));
    }
}
