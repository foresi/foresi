<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Infrastructure;

use Foresi\Privacy\Contract\RecordValues;
use Foresi\Tests\Privacy\Fixtures\FixtureFolder;
use Foresi\Tests\Privacy\Fixtures\FixtureLetterState;
use Foresi\Tests\Privacy\Support\PrivacyTestCase;

/**
 * The values of a record for an export: every mapped field in snake_case, an
 * embedded value nested, a reference as its id, and what the audit log leaves
 * out left out unless it is personal data.
 */
final class DoctrineRecordValuesTest extends PrivacyTestCase
{
    public function testTheValuesOfARecordAreItsMappedFieldsInSnakeCase(): void
    {
        $folder = new FixtureFolder('Offers');
        $this->em->persist($folder);
        $letter = $this->letter('Dear Jana.', $this->jana->id(), null, '/var/copies/letter.pdf');
        $letter->folder = $folder;
        $letter->state = FixtureLetterState::Sent;
        $this->em->flush();

        self::assertSame([
            'id' => $letter->id,
            'party_id' => $this->jana->id(),
            'user_id' => null,
            'body' => 'Dear Jana.',
            'sent_on' => '2026-12-01T00:00:00.000000+00:00',
            'state' => 'sent',
            'copy_path' => '/var/copies/letter.pdf',
            'sender' => ['display_name' => 'Jana Example', 'address' => ['street' => '1 Example Street', 'country_code' => 'CZ']],
            'folder_id' => $folder->id,
        ], $this->sorted($this->values()->of($letter)));
    }

    public function testAMissingReferenceIsNull(): void
    {
        $letter = $this->letter('Dear Jana.');

        $values = $this->values()->of($letter);

        self::assertArrayHasKey('folder_id', $values);
        self::assertNull($values['folder_id']);
        self::assertArrayNotHasKey('secret_hash', $values);
        self::assertNull($values['copy_path']);
    }

    private function values(): RecordValues
    {
        return self::getContainer()->get(RecordValues::class);
    }

    /**
     * The fields in the order of the expectation, which is the mapping's.
     *
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function sorted(array $values): array
    {
        $order = ['id', 'party_id', 'user_id', 'body', 'sent_on', 'state', 'copy_path', 'sender', 'folder_id'];
        self::assertEqualsCanonicalizing($order, array_keys($values));

        return array_replace(array_flip($order), $values);
    }
}
