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
use Foresi\Party\Domain\PartyKind;
use Foresi\Privacy\Contract\Mentions;
use Foresi\Privacy\Contract\PersonalValues;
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
use Foresi\Shared\Contract\Privacy\RecordErasure;

/**
 * The contacts that are the person, with their addresses, e-mail addresses,
 * bank accounts and custom fields, and the links that make a person the
 * contact person of a company. Another contact's e-mail address that is the
 * person's is found on its own, and so is another contact whose private note
 * mentions them. A company the person is a contact person of is not: only the
 * link is about them.
 *
 * Erasure (spec 36.13) keeps the contact that is the person, as invoices and
 * other records point to it, but erases it: its name, identifiers, phones,
 * web, note and custom fields, and archives it, so it leaves the lists and
 * the pickers. Its addresses, e-mail addresses, bank accounts and contact
 * person links are deleted, and so is another contact's e-mail address that
 * is the person's. Another contact whose note mentions the person keeps its
 * note with the mentions replaced. A company is never erased: a request is
 * about a natural person.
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
        private PersonalValues $personal,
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
        /** @var array<string, array<string, object>> $entities by record kind, then by id */
        $entities = [];
        foreach (self::ENTITIES as $record => $class) {
            $ids = array_map(static fn (FoundRecord $one): string => $one->id, $found->of($record));
            foreach ([] === $ids ? [] : $this->em->getRepository($class)->findBy(['id' => $ids]) as $entity) {
                $entities[$record][$entity->id()] = $entity;
            }
        }

        $outcome = [];
        foreach ($found->all() as $record) {
            if (self::CUSTOM_FIELDS === $record->record) {
                $this->eraseCustomFields($record->id, $subject);
                $outcome[] = RecordErasure::erased($record->record, $record->id);
                continue;
            }
            $entity = $entities[$record->record][$record->id] ?? null;
            if (null === $entity) {
                $outcome[] = RecordErasure::deleted($record->record, $record->id);
            } elseif ($entity instanceof Party) {
                $this->isThePerson($entity, $subject) ? $this->eraseContact($entity, $subject, $context->at) : $this->personal->eraseMentions($entity, $subject);
                $outcome[] = RecordErasure::erased($record->record, $record->id);
            } else {
                // An address, an e-mail address, a bank account or a link: they hold the person's data only.
                $this->em->remove($entity);
                $outcome[] = RecordErasure::deleted($record->record, $record->id);
            }
        }

        return new ErasureOutcome(...$outcome);
    }

    /**
     * A contact of the request that is a natural person; a company never is.
     */
    private function isThePerson(Party $party, DataSubject $subject): bool
    {
        return PartyKind::Company !== $party->kind() && \in_array($party->id(), $subject->partyIds, true);
    }

    private function eraseContact(Party $party, DataSubject $subject, \DateTimeImmutable $at): void
    {
        $party->changeIdentifiers(null, null);
        // The note on the person's own contact is about them, whoever wrote it.
        $party->changePrivateNote('');
        $this->personal->erase($party, $subject);
        $party->archive($at);
        // Its parts go whether the request found them or not.
        foreach ([PartyAddress::class, PartyEmail::class, PartyBankAccount::class] as $class) {
            foreach ($this->em->getRepository($class)->findBy(['party' => $party->id()]) as $part) {
                $this->em->remove($part);
            }
        }
        foreach ([...$this->em->getRepository(ContactLink::class)->findBy(['person' => $party->id()]), ...$this->em->getRepository(ContactLink::class)->findBy(['company' => $party->id()])] as $link) {
            $this->em->remove($link);
        }
        $this->eraseCustomFields($party->id(), $subject);
    }

    /**
     * Erases the custom fields of a contact in every extension that adds some
     * (ADR 0045): each declares its personal values with CustomField.
     */
    private function eraseCustomFields(string $contactId, DataSubject $subject): void
    {
        foreach ($this->em->getMetadataFactory()->getAllMetadata() as $metadata) {
            if ($metadata->isMappedSuperclass || $metadata->isEmbeddedClass || !is_a($metadata->getName(), ContactExtension::class, true)) {
                continue;
            }
            $extension = $this->em->find($metadata->getName(), $contactId);
            if (null !== $extension) {
                $this->personal->erase($extension, $subject);
            }
        }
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
