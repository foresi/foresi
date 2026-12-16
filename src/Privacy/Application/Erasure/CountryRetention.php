<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Erasure;

use Foresi\Party\Application\InstanceFirm;
use Foresi\Party\Domain\LegalEntity;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Shared\Contract\Privacy\RetainedDocument;
use Foresi\Shared\Contract\Privacy\Retention;
use Foresi\Shared\Contract\Privacy\RetentionRules;

/**
 * The retention of the firm's country: the period of the installed country
 * module whose country is that of the firm's address. Without one, a record
 * is kept with no end, on a basis that names no law, until a country module
 * gives its period.
 */
final readonly class CountryRetention implements Retention
{
    /** The basis of a record kept where no country module gives the period. */
    public const string UNKNOWN_BASIS = 'Legal duty to keep accounting and tax records';

    /**
     * @param iterable<RetentionRules> $rules
     */
    public function __construct(private iterable $rules, private InstanceFirm $firm)
    {
    }

    public function retained(string $record, string $id, RetainedDocument $document, ?\DateTimeImmutable $dated): RecordErasure
    {
        $period = $this->rules()?->period($document);
        if (!$period instanceof \Foresi\Shared\Contract\Privacy\RetentionPeriod) {
            return RecordErasure::retained($record, $id, self::UNKNOWN_BASIS, null);
        }

        return RecordErasure::retained($record, $id, $period->legalBasis, $dated instanceof \DateTimeImmutable ? $period->until($dated) : null);
    }

    private function rules(): ?RetentionRules
    {
        $firm = $this->firm->find();
        if (!$firm instanceof LegalEntity) {
            return null;
        }
        foreach ($this->rules as $rules) {
            if ($firm->address()->countryCode === $rules->country()) {
                return $rules;
            }
        }

        return null;
    }
}
