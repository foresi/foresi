<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Contract;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Party\Domain\Address;
use Foresi\Shared\Contract\Privacy\PersonalData;
use Foresi\Shared\Contract\Privacy\PersonalDataKind;

/**
 * A frozen copy of a customer or an issuer on a document. It holds plain values:
 * editing the contact or the firm later changes nothing here. The logo and the
 * stamp name stored images, which are never deleted, see FirmImages.
 */
#[ORM\Embeddable]
final readonly class DocumentParty
{
    public const int MAX_NAME = 255;
    public const int MAX_REGISTRATION_NUMBER = 64;
    public const int MAX_VAT_ID = 14;
    public const int MAX_REGISTER_ENTRY = 255;
    public const int MAX_EMAIL = 254;
    public const int MAX_PHONE = 64;
    public const int MAX_WEB = 255;
    public const int MAX_STREET = 255;
    public const int MAX_CITY = 128;
    public const int MAX_POSTAL_CODE = 32;
    public const int MAX_IMAGE_NAME = 72;

    public function __construct(
        #[ORM\Column(type: 'string', length: self::MAX_NAME)]
        #[PersonalData]
        public string $name,
        #[ORM\Column(name: 'registration_number', type: 'string', length: self::MAX_REGISTRATION_NUMBER, nullable: true)]
        #[PersonalData]
        public ?string $registrationNumber,
        #[ORM\Column(name: 'vat_id', type: 'string', length: self::MAX_VAT_ID, nullable: true)]
        #[PersonalData]
        public ?string $vatId,
        #[ORM\Embedded(class: Address::class, columnPrefix: 'address_')]
        public Address $address,
        #[ORM\Column(name: 'register_entry', type: 'string', length: self::MAX_REGISTER_ENTRY)]
        #[PersonalData]
        public string $registerEntry,
        #[ORM\Column(type: 'string', length: self::MAX_EMAIL, nullable: true)]
        #[PersonalData]
        public ?string $email,
        #[ORM\Column(type: 'string', length: self::MAX_PHONE)]
        #[PersonalData]
        public string $phone,
        #[ORM\Column(type: 'string', length: self::MAX_WEB)]
        #[PersonalData]
        public string $web,
        #[ORM\Column(type: 'string', length: self::MAX_IMAGE_NAME, nullable: true)]
        #[PersonalData(PersonalDataKind::File)]
        public ?string $logo,
        #[ORM\Column(type: 'string', length: self::MAX_IMAGE_NAME, nullable: true)]
        #[PersonalData(PersonalDataKind::File)]
        public ?string $stamp,
    ) {
    }
}
