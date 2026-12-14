<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Country\Domain;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Party\Contract\Field\ContactExtension;
use Foresi\Shared\Contract\Field\CustomField;
use Foresi\Shared\Contract\Field\FieldKind;
use Foresi\Shared\Contract\Privacy\PersonalData;

/**
 * The Peppol electronic address of a contact as two custom fields of it (ADR 0045):
 * its id is the contact's, and its row exists while the contact has a value. Written
 * and read through Foresi\Shared\Contract\Field\Fields; for the file only, so no
 * document template prints them.
 */
#[ORM\Entity]
#[ORM\Table(name: 'country_contact_peppol_address')]
class ContactPeppolAddress implements ContactExtension
{
    /** The keys of the fields. */
    public const string SCHEME = 'country_peppol_scheme';
    public const string ID = 'country_peppol_id';

    /** The longest value of a participant identifier (Peppol Policy for use of identifiers 4.4.0, POLICY 1). */
    public const int MAX_ID = 130;

    /** country_peppol_scheme */
    #[ORM\Column(name: 'peppol_scheme', type: 'string', length: 4, nullable: true)]
    #[CustomField(FieldKind::Select, 'country.peppol.field.scheme', options: PeppolScheme::OPTIONS, template: false)]
    private ?string $peppolScheme = null;

    /** country_peppol_id */
    #[ORM\Column(name: 'peppol_id', type: 'string', length: self::MAX_ID, nullable: true)]
    #[CustomField(FieldKind::Text, 'country.peppol.field.id', template: false)]
    #[PersonalData]
    private ?string $peppolId = null;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'guid')]
        private readonly string $id,
    ) {
    }

    public function contactId(): string
    {
        return $this->id;
    }
}
