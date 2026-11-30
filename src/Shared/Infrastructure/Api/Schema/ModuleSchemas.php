<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Api\Schema;

use Nelmio\ApiDocBundle\Describer\DescriberInterface;
use Nelmio\ApiDocBundle\OpenApiPhp\Util;
use OpenApi\Annotations\OpenApi;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The OpenAPI schemas of the installed modules in the document (ADR 0052),
 * each from config/api/schemas.yaml of its module, read by ModuleSchemasPass.
 * It runs before OperationDocs (-450), whose answers refer to them.
 */
#[AutoconfigureTag('nelmio_api_doc.describer.default', ['priority' => -440])]
final readonly class ModuleSchemas implements DescriberInterface
{
    /**
     * @param array<string, array<mixed>> $schemas by name, in the order of the modules
     */
    public function __construct(private array $schemas = [])
    {
    }

    public function describe(OpenApi $api): void
    {
        if ([] === $this->schemas) {
            return;
        }
        Util::merge($api, ['components' => ['schemas' => $this->schemas]], true);
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function schemas(): array
    {
        return $this->schemas;
    }
}
