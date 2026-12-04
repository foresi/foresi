<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Integration\Ui\Form;

use Foresi\Party\Application\FirmImageType;
use Foresi\Party\Application\FirmRules;
use Foresi\Party\Application\LegalEntityInput;
use Foresi\Party\Domain\VatStatus;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

/**
 * Reads the firm form and checks it with FirmRules before anything is written,
 * like the contact form: an expected mistake is a form error, never an
 * exception out of a write.
 */
final readonly class LegalEntitySubmissionReader
{
    private const int MAX_IMAGE_BYTES = 1_048_576;

    /** The message of each reason of FirmRules on the form. */
    private const array MESSAGES = [
        FirmRules::REQUIRED => 'party.error.required',
        FirmRules::TOO_LONG => 'party.error.too_long',
        FirmRules::COUNTRY => 'party.error.country',
        FirmRules::REGISTRATION_NUMBER => 'party.error.registration_number',
        FirmRules::VAT_ID => 'party.error.vat_id',
        FirmRules::VAT_ID_REQUIRED => 'firm.error.vat_id_required',
        FirmRules::VAT_STATUS => 'firm.error.vat_status',
        FirmRules::DATE => 'firm.error.vat_valid_from',
    ];

    public function __construct(private FirmRules $rules)
    {
    }

    /**
     * @param VatStatus|null $kept the firm's status of today, when it is edited: its VAT
     *                             statuses change on their own tab, so none is read from the form
     */
    public function read(Request $request, ?VatStatus $kept = null): LegalEntitySubmission
    {
        $post = $request->request;
        $values = [
            'name' => trim($post->getString('name')),
            'registrationCountry' => $this->country($post->getString('registrationCountry')),
            'registrationNumber' => trim($post->getString('registrationNumber')),
            'vatStatus' => $kept instanceof VatStatus ? $kept->value : $post->getString('vatStatus'),
            'vatValidFrom' => $kept instanceof VatStatus ? '' : trim($post->getString('vatValidFrom')),
            'vatId' => trim($post->getString('vatId')),
            'street' => trim($post->getString('street')),
            'city' => trim($post->getString('city')),
            'postalCode' => trim($post->getString('postalCode')),
            'countryCode' => $this->country($post->getString('countryCode')),
            'registerEntry' => trim($post->getString('registerEntry')),
            'removeLogo' => $post->has('removeLogo') ? '1' : '',
            'removeStamp' => $post->has('removeStamp') ? '1' : '',
        ];

        $check = $this->rules->check([
            'name' => $values['name'],
            'registrationCountry' => $values['registrationCountry'],
            'registrationNumber' => $values['registrationNumber'],
            'vatStatus' => $values['vatStatus'],
            'vatPeriodLength' => '',
            'vatValidFrom' => $values['vatValidFrom'],
            'vatId' => $values['vatId'],
            'street' => $values['street'],
            'city' => $values['city'],
            'postalCode' => $values['postalCode'],
            'countryCode' => $values['countryCode'],
            'registerEntry' => $values['registerEntry'],
        ]);
        $errors = [];
        foreach ($check->problems as $field => $reason) {
            // The form has no field of its own for the country of the registration number.
            $errors['registrationCountry' === $field ? 'registrationNumber' : $field] = [self::MESSAGES[$reason] ?? 'party.error.required'];
        }
        $logo = $this->image($request, 'logo', $errors);
        $stamp = $this->image($request, 'stamp', $errors);

        if ([] !== $errors || !$check->input instanceof LegalEntityInput) {
            return new LegalEntitySubmission($values, $errors, null);
        }

        return new LegalEntitySubmission($values, [], $check->input, $logo, $stamp);
    }

    /**
     * The bytes of an uploaded image. Its name and declared type say nothing: only
     * the content decides, decoded in full. Read here so a wrong file is a form error like any other.
     *
     * @param array<string, array{0: string, 1?: array<string, string>}> $errors
     */
    private function image(Request $request, string $field, array &$errors): ?string
    {
        $file = $request->files->get($field);
        if (!$file instanceof UploadedFile) {
            return null;
        }
        if (!$file->isValid()) {
            $errors[$field] = [\UPLOAD_ERR_INI_SIZE === $file->getError() || \UPLOAD_ERR_FORM_SIZE === $file->getError() ? 'firm.error.image_size' : 'firm.error.image_upload'];

            return null;
        }
        if ($file->getSize() > self::MAX_IMAGE_BYTES) {
            $errors[$field] = ['firm.error.image_size'];

            return null;
        }

        $bytes = file_get_contents($file->getPathname());
        $problem = false === $bytes ? FirmImageType::TYPE : FirmImageType::problem($bytes);
        if (false === $bytes || null !== $problem) {
            $errors[$field] = ['firm.error.image_'.$problem];

            return null;
        }

        return $bytes;
    }

    private function country(string $code): string
    {
        $code = strtoupper(trim($code));

        return '' === $code ? 'CZ' : $code;
    }
}
