<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Support;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\SkippedWithMessageException;

/**
 * Validates a UBL 2.1 invoice or credit note against the OASIS schema, fetched by
 * "composer ubl:schema".
 */
final class UblSchema
{
    private const string SCHEMAS = __DIR__.'/../../var/ubl-schema/xsd/maindoc/';

    public static function assertValid(string $xml): void
    {
        $errors = self::errors($xml);
        Assert::assertSame([], $errors, "The file does not match the UBL 2.1 schema:\n".implode("\n", $errors));
    }

    /**
     * @return list<string>
     */
    public static function errors(string $xml): array
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $document = new \DOMDocument();
            if (!$document->loadXML($xml, \LIBXML_NONET)) {
                return [...self::collected(), 'The file is not well formed.'];
            }
            $schema = self::SCHEMAS.'UBL-'.($document->documentElement->localName ?? '').'-2.1.xsd';
            if (!is_file($schema)) {
                if ('1' === getenv('REQUIRE_UBL_SCHEMA')) {
                    Assert::fail('The UBL schema is required (REQUIRE_UBL_SCHEMA=1) but missing. Run composer ubl:schema.');
                }

                throw new SkippedWithMessageException('The UBL schema is missing; run composer ubl:schema to run this check.');
            }

            return $document->schemaValidate($schema) ? [] : [...self::collected(), 'The file does not validate.'];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * @return list<string>
     */
    private static function collected(): array
    {
        return array_map(static fn (\LibXMLError $error): string => \sprintf('line %d: %s', $error->line, trim($error->message)), libxml_get_errors());
    }
}
