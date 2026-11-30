<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Field;

use Nelmio\ApiDocBundle\Describer\DescriberInterface;
use Nelmio\ApiDocBundle\OpenApiPhp\Util;
use OpenApi\Annotations\OpenApi;
use OpenApi\Generator;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The record kinds that take custom fields in the OpenAPI document (ADR 0045):
 * the enum of FieldDefinition.record and of the record parameter of GET
 * /api/v1/fields, from the records the installed modules declare.
 */
#[AutoconfigureTag('nelmio_api_doc.describer.default', ['priority' => -450])]
final readonly class FieldRecordDocs implements DescriberInterface
{
    public function __construct(private FieldList $fields)
    {
    }

    public function describe(OpenApi $api): void
    {
        $kinds = $this->fields->kinds();
        if ([] === $kinds) {
            return;
        }
        Util::getProperty(Util::getSchema($api, 'FieldDefinition'), 'record')->enum = $kinds;
        $list = Util::getOperation(Util::getPath($api, '/api/v1/fields'), 'get');
        if (Generator::isDefault($list->parameters)) {
            return;
        }
        foreach ($list->parameters as $parameter) {
            if ('record' === $parameter->name && !Generator::isDefault($parameter->schema)) {
                $parameter->schema->enum = $kinds;
            }
        }
    }
}
