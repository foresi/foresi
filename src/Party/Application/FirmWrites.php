<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Application;

use Foresi\Party\Domain\LegalEntity;
use Foresi\Party\Domain\VatId;
use Foresi\Shared\Application\ActorRole;
use Foresi\Shared\Application\ConflictRetry;
use Foresi\Shared\Application\TransactionalWork;
use Foresi\Shared\Contract\Operation\Omitted;

/**
 * Sets up and changes the one firm of the instance (ADR 0039), for its owner
 * only, alike from the firm settings page and the API. The rules of the values
 * are FirmRules; the page reads its form into them, the API sends its fields.
 *
 * Two setups at once make one firm: InstanceFirm::create waits for the other
 * and then finds its firm, and the loser is refused with firm_exists. A change
 * holds the firm's row, so two changes follow each other.
 */
final readonly class FirmWrites
{
    public function __construct(
        private InstanceFirm $firm,
        private FirmRules $rules,
        private VatStatusWrites $vatStatuses,
        private TransactionalWork $transaction,
        private ConflictRetry $retry,
        private ActorRole $role,
    ) {
    }

    /**
     * The first-run setup from the API.
     *
     * @throws FirmRefused
     */
    public function create(CreateFirmInput $input): LegalEntity
    {
        $this->denyUnlessOwner();
        // The schema already refused a code of more than two characters and a status or length
        // outside its values, so these are not trimmed.
        $check = $this->rules->check([
            'name' => trim($input->name),
            'registrationCountry' => strtoupper($input->registrationCountry),
            'registrationNumber' => trim($input->registrationNumber),
            'vatStatus' => $input->vatStatus,
            'vatPeriodLength' => $input->vatPeriodLength ?? '',
            'vatValidFrom' => trim($input->vatValidFrom ?? ''),
            'vatId' => trim($input->vatId ?? ''),
            'street' => trim($input->street),
            'city' => trim($input->city),
            'postalCode' => trim($input->postalCode),
            'countryCode' => strtoupper($input->countryCode),
            'registerEntry' => trim($input->registerEntry),
        ]);

        return $this->setUp($check->input ?? throw $check->refusal());
    }

    /**
     * The first-run setup, with the names of the stored logo and stamp from the page.
     *
     * @throws FirmRefused owner_only, or firm_exists when the instance has its firm
     */
    public function setUp(LegalEntityInput $input, ?string $logo = null, ?string $stamp = null): LegalEntity
    {
        $this->denyUnlessOwner();

        try {
            return $this->retry->run(fn (): LegalEntity => $this->transaction->run(function () use ($input, $logo, $stamp): LegalEntity {
                $firm = new LegalEntity($input->name, $input->registrationNumber, $input->vatId, $input->address, $input->vatStatus, $input->registerEntry);
                $firm->changeLogo($logo);
                $firm->changeStamp($stamp);
                $this->firm->create($firm);
                $this->vatStatuses->start($firm, $input->vatValidFrom, $input->vatPeriodLength);

                return $firm;
            }));
        } catch (FirmAlreadyExists) {
            throw FirmRefused::exists();
        }
    }

    /**
     * A change from the API: a field left out keeps its value.
     *
     * @throws FirmRefused
     */
    public function update(UpdateFirmInput $input): LegalEntity
    {
        $this->denyUnlessOwner();

        return $this->transaction->run(function () use ($input): LegalEntity {
            $firm = $this->locked();
            $address = $firm->address();
            $vatId = $firm->vatId();
            $check = $this->rules->check([
                'name' => $this->given($input->name, $firm->name()),
                'registrationCountry' => strtoupper($this->given($input->registrationCountry, $firm->registrationNumber()->countryCode)),
                'registrationNumber' => $this->given($input->registrationNumber, $firm->registrationNumber()->value),
                'vatStatus' => $firm->vatStatus()->value,
                'vatPeriodLength' => '',
                'vatValidFrom' => '',
                // Without a VAT ID now, the status of today decides below.
                'vatId' => $this->given($input->vatId, $vatId instanceof VatId ? $vatId->toString() : ''),
                'street' => $this->given($input->street, $address->street),
                'city' => $this->given($input->city, $address->city),
                'postalCode' => $this->given($input->postalCode, $address->postalCode),
                'countryCode' => strtoupper($this->given($input->countryCode, $address->countryCode)),
                'registerEntry' => $this->given($input->registerEntry, $firm->registerEntry()),
            ]);
            if (FirmRules::VAT_ID_REQUIRED === ($check->problems['vatId'] ?? null)) {
                throw $this->vatIdMissing();
            }
            $this->apply($firm, $check->input ?? throw $check->refusal());

            return $firm;
        });
    }

    /**
     * A change from the firm settings page, with the names of the logo and the
     * stamp it keeps (null: none). The VAT status stays the one of today.
     *
     * @throws FirmRefused
     */
    public function change(LegalEntityInput $input, ?string $logo, ?string $stamp): LegalEntity
    {
        $this->denyUnlessOwner();

        return $this->transaction->run(function () use ($input, $logo, $stamp): LegalEntity {
            $firm = $this->locked();
            if (!$input->vatId instanceof VatId && $firm->vatStatus()->requiresVatId()) {
                throw $this->vatIdMissing();
            }
            $this->apply($firm, $input);
            $firm->changeLogo($logo);
            $firm->changeStamp($stamp);

            return $firm;
        });
    }

    private function apply(LegalEntity $firm, LegalEntityInput $input): void
    {
        $firm->update($input->name, $input->registrationNumber, $input->vatId, $input->address, $firm->vatStatus(), $input->registerEntry);
    }

    private function locked(): LegalEntity
    {
        try {
            return $this->firm->lock();
        } catch (NoFirmYet) {
            throw FirmRefused::notSetUp();
        }
    }

    /**
     * The value sent, trimmed; the stored one when left out, nothing when cleared.
     */
    private function given(string|Omitted|null $sent, string $stored): string
    {
        return match (true) {
            null === $sent => '',
            $sent instanceof Omitted => $stored,
            default => trim($sent),
        };
    }

    private function vatIdMissing(): FirmRefused
    {
        return FirmRefused::conflict('vat_id_missing', 'The VAT status of today needs a VAT ID, so the firm keeps one: add a status that needs none with POST /api/v1/firm/vat-statuses first.');
    }

    private function denyUnlessOwner(): void
    {
        if (!$this->role->isOwner()) {
            throw FirmRefused::ownerOnly();
        }
    }
}
