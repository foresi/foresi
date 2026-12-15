<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Party\Contract\Field\ContactExtension;
use Foresi\Party\Domain\ContactLink;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyAddress;
use Foresi\Party\Domain\PartyBankAccount;
use Foresi\Party\Domain\PartyEmail;
use Foresi\Privacy\Contract\Mentions;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Application\Field\CustomFieldPayload;
use Foresi\Shared\Contract\Field\Fields;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\PersonalDataExport;
use Foresi\Shared\Contract\Privacy\PersonalDataSource;

/**
 * The contacts that are the person, with their addresses, e-mail addresses,
 * bank accounts and custom fields, and the links that make a person the
 * contact person of a company. Another contact's e-mail address that is the
 * person's is found on its own, and so is another contact whose private note
 * mentions them. A company the person is a contact person of is not: only the
 * link is about them.
 */
final readonly class PartyPersonalData implements PersonalDataSource
{
    public const string CONTACT = 'contact';
    public const string ADDRESS = 'contact_address';
    public const string EMAIL = 'contact_email';
    public const string BANK_ACCOUNT = 'contact_bank_account';
    public const string LINK = 'contact_person_link';
    public const string CUSTOM_FIELDS = 'contact_custom_fields';

    /** The entity of each record kind but the custom fields. */
    private const array ENTITIES = [
        self::CONTACT => Party::class,
        self::ADDRESS => PartyAddress::class,
        self::EMAIL => PartyEmail::class,
        self::BANK_ACCOUNT => PartyBankAccount::class,
        self::LINK => ContactLink::class,
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
        private Fields $fields,
    ) {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        $found = [];
        $partyIds = $subject->partyIds;
        if ([] !== $partyIds) {
            foreach ($this->ids(Party::class, 'e.id IN (:ids)', ['ids' => $partyIds]) as $id) {
                $found[] = new FoundRecord(self::CONTACT, $id, FoundBy::Contact);
            }
            foreach ([self::ADDRESS, self::EMAIL, self::BANK_ACCOUNT] as $record) {
                foreach ($this->ids(self::ENTITIES[$record], 'IDENTITY(e.party) IN (:ids)', ['ids' => $partyIds]) as $id) {
                    $found[] = new FoundRecord($record, $id, FoundBy::Contact);
                }
            }
            foreach ($this->ids(ContactLink::class, 'IDENTITY(e.person) IN (:ids) OR IDENTITY(e.company) IN (:ids)', ['ids' => $partyIds]) as $id) {
                $found[] = new FoundRecord(self::LINK, $id, FoundBy::Contact);
            }
            foreach ($this->fields->values(ContactExtension::RECORD, $partyIds) as $id => $values) {
                if ([] !== $values) {
                    $found[] = new FoundRecord(self::CUSTOM_FIELDS, $id, FoundBy::Contact);
                }
            }
        }
        if ([] !== $subject->emailAddresses) {
            foreach ($this->ids(PartyEmail::class, 'e.addressKey IN (:addresses)', ['addresses' => $subject->emailAddresses]) as $id) {
                $found[] = new FoundRecord(self::EMAIL, $id, FoundBy::EmailAddress);
            }
        }
        $patterns = Mentions::patterns($subject);
        if ([] !== $patterns) {
            $conditions = [];
            $parameters = [];
            foreach ($patterns as $index => $pattern) {
                $conditions[] = 'LOWER(e.privateNote) LIKE :mention'.$index." ESCAPE '".Mentions::ESCAPE."'";
                $parameters['mention'.$index] = $pattern;
            }
            foreach ($this->ids(Party::class, implode(' OR ', $conditions), $parameters) as $id) {
                $found[] = new FoundRecord(self::CONTACT, $id, FoundBy::Mention);
            }
        }

        return new FoundRecords(...$found);
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        foreach (self::ENTITIES as $record => $class) {
            $ids = array_map(static fn (FoundRecord $one): string => $one->id, $found->of($record));
            if ([] === $ids) {
                continue;
            }
            foreach ($this->em->getRepository($class)->findBy(['id' => $ids], ['id' => 'ASC']) as $entity) {
                $export->record($record, $entity->id(), $this->values->of($entity));
            }
        }
        $contactIds = array_map(static fn (FoundRecord $one): string => $one->id, $found->of(self::CUSTOM_FIELDS));
        if ([] === $contactIds) {
            return;
        }
        $values = $this->fields->values(ContactExtension::RECORD, $contactIds);
        $definitions = $this->fields->definitions(ContactExtension::RECORD);
        foreach ($contactIds as $contactId) {
            $encoded = [];
            foreach ($definitions as $definition) {
                if (\array_key_exists($definition->key, $values[$contactId] ?? [])) {
                    $encoded[$definition->key] = CustomFieldPayload::encoded($definition, $values[$contactId][$definition->key]);
                }
            }
            $export->record(self::CUSTOM_FIELDS, $contactId, $encoded);
        }
    }

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        throw new \LogicException('Erasure of personal data comes in a later release.');
    }

    /**
     * The ids of the rows of an entity that meet a condition on the alias "e".
     *
     * @param class-string         $class
     * @param array<string, mixed> $parameters
     *
     * @return list<string>
     */
    private function ids(string $class, string $condition, array $parameters): array
    {
        /** @var list<string> $ids */
        $ids = $this->em->createQuery('SELECT e.id FROM '.$class.' e WHERE '.$condition.' ORDER BY e.id')
            ->setParameters($parameters)
            ->getSingleColumnResult();

        return $ids;
    }
}
