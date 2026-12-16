<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\Field;

use Foresi\Shared\Contract\Privacy\NotPersonalData;
use Foresi\Shared\Contract\Privacy\PersonalData;
use Foresi\Shared\Contract\Privacy\PersonalDataKind;
use Foresi\Shared\Domain\Currency;

/**
 * One custom field of a record kind, as a field source declares it (ADR 0045): its
 * key, which never changes and holds no dot, the record it belongs to, its kind, the
 * translation key of its label, its options and its flags (CustomField), the id
 * of the module that adds it, and the ISO 4217 code of a money field's currency.
 */
final readonly class FieldDefinition
{
    /** A key: the module's id and the property's name in snake case. */
    public const string KEY = '/^[a-z][a-z0-9_]*$/';

    /**
     * @param string                $record  the record kind, such as ContactExtension::RECORD
     * @param array<string, string> $options the translation key of each option's label, by its key
     */
    public function __construct(
        public string $key,
        public string $record,
        public FieldKind $kind,
        public string $label,
        public array $options,
        public string $module,
        public bool $filterable = false,
        public bool $sortable = false,
        public bool $required = false,
        public bool $guests = false,
        public bool $api = true,
        public bool $template = true,
        public bool $import = true,
        public bool $searchable = false,
        public ?string $currency = null,
        public PersonalData|NotPersonalData|null $privacy = null,
    ) {
        if (1 !== preg_match(self::KEY, $key)) {
            throw new \InvalidArgumentException(\sprintf('A field key is snake case without a dot, such as "acme_fleet_industry", not "%s".', $key));
        }
        if ((FieldKind::Money === $kind) !== (null !== $currency)) {
            throw new \InvalidArgumentException(\sprintf('The field "%s": a money field names its currency, and only it does.', $key));
        }
    }

    /**
     * Whether the field's values are personal data, and of what kind: as its
     * property declares with PersonalData or NotPersonalData ($privacy), else
     * as its kind says (FieldKind::personalData()).
     *
     * @since module API 4.1
     */
    public function personalData(): ?PersonalDataKind
    {
        return match (true) {
            $this->privacy instanceof PersonalData => $this->privacy->kind,
            $this->privacy instanceof NotPersonalData => null,
            default => $this->kind->personalData(),
        };
    }

    /**
     * The currency of a money field, null for the other kinds.
     */
    public function currency(): ?Currency
    {
        return null === $this->currency ? null : Currency::of($this->currency);
    }

    /**
     * The currency of a money field, which every money field names.
     *
     * @throws \LogicException for a field of another kind
     */
    public function moneyCurrency(): Currency
    {
        return $this->currency() ?? throw new \LogicException(\sprintf('The field "%s" is no money field.', $this->key));
    }
}
