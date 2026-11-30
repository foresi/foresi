<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Api;

use Foresi\Shared\Contract\Language\Languages;
use Nelmio\ApiDocBundle\Describer\DescriberInterface;
use Nelmio\ApiDocBundle\OpenApiPhp\Util;
use OpenApi\Annotations\OpenApi;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The languages of a profile in the OpenAPI document: those this instance offers.
 */
#[AutoconfigureTag('nelmio_api_doc.describer.default', ['priority' => -450])]
final readonly class ProfileLanguageDocs implements DescriberInterface
{
    public function __construct(private Languages $languages)
    {
    }

    public function describe(OpenApi $api): void
    {
        Util::getProperty(Util::getSchema($api, 'Profile'), 'language')->enum = array_column($this->languages->all(), 'code');
    }
}
