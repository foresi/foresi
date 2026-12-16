<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Deals\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Deals\Contract\Field\DealExtension;
use Foresi\Deals\Domain\BillingPlanEntry;
use Foresi\Deals\Domain\Deal;
use Foresi\Deals\Domain\DealContact;
use Foresi\Privacy\Contract\Mentions;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Field\Fields;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\PersonalDataExport;
use Foresi\Shared\Contract\Privacy\PersonalDataSource;
use Foresi\Shared\Domain\Money;

/**
 * The deals about a person: the person is the client or a contact person of
 * the deal, their user owns it, or its title, description or lost note
 * mentions them. With each deal come its billing plan entries and its custom
 * fields; an entry whose text mentions the person is found on its own.
 */
final readonly class DealsPersonalData implements PersonalDataSource
{
    public const string DEAL = 'deal';
    public const string BILLING_ENTRY = 'deal_billing_entry';
    public const string CUSTOM_FIELDS = 'deal_custom_fields';

    private const int BATCH = 500;

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
        private Fields $fields,
    ) {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        $conditions = [];
        if ([] !== $subject->partyIds) {
            $conditions[FoundBy::Contact->value] = ['(d.clientPartyId IN (:parties) OR d.id IN (SELECT c.dealId FROM '.DealContact::class.' c WHERE c.personId IN (:parties)))', ['parties' => $subject->partyIds]];
        }
        if ([] !== $subject->userIds) {
            $conditions[FoundBy::User->value] = ['d.ownerUserId IN (:users)', ['users' => $subject->userIds]];
        }
        $patterns = Mentions::patterns($subject);
        if ([] !== $patterns) {
            $conditions[FoundBy::Mention->value] = $this->mentions('d', ['title', 'description', 'lostNote'], $patterns);
        }

        $found = [];
        foreach ($conditions as $by => [$condition, $parameters]) {
            $deals = $this->ids('SELECT d.id FROM '.Deal::class.' d WHERE '.$condition, $parameters);
            foreach ($deals as $id) {
                $found[] = new FoundRecord(self::DEAL, $id, FoundBy::from($by));
            }
            foreach ($this->ids('SELECT e.id FROM '.BillingPlanEntry::class.' e WHERE e.dealId IN (SELECT d.id FROM '.Deal::class.' d WHERE '.$condition.')', $parameters) as $id) {
                $found[] = new FoundRecord(self::BILLING_ENTRY, $id, FoundBy::from($by));
            }
            foreach (array_chunk($deals, self::BATCH) as $batch) {
                foreach (array_keys(array_filter($this->fields->values(DealExtension::RECORD, $batch))) as $id) {
                    $found[] = new FoundRecord(self::CUSTOM_FIELDS, $id, FoundBy::from($by));
                }
            }
        }
        if ([] !== $patterns) {
            [$condition, $parameters] = $this->mentions('e', ['text'], $patterns);
            foreach ($this->ids('SELECT e.id FROM '.BillingPlanEntry::class.' e WHERE '.$condition, $parameters) as $id) {
                $found[] = new FoundRecord(self::BILLING_ENTRY, $id, FoundBy::Mention);
            }
        }

        return new FoundRecords(...$found);
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        foreach (array_chunk($this->idsOf($found, self::DEAL), self::BATCH) as $batch) {
            $people = [];
            /** @var list<DealContact> $contacts */
            $contacts = $this->em->createQuery('SELECT c FROM '.DealContact::class.' c WHERE c.dealId IN (:ids) ORDER BY c.position ASC')
                ->setParameter('ids', $batch)
                ->getResult();
            foreach ($contacts as $contact) {
                $people[$contact->dealId()][] = $contact->personId();
            }
            foreach ($this->em->getRepository(Deal::class)->findBy(['id' => $batch]) as $deal) {
                $export->record(self::DEAL, $deal->id(), [...$this->values->of($deal), 'contact_person_ids' => $people[$deal->id()] ?? []]);
            }
        }
        foreach (array_chunk($this->idsOf($found, self::BILLING_ENTRY), self::BATCH) as $batch) {
            foreach ($this->em->getRepository(BillingPlanEntry::class)->findBy(['id' => $batch]) as $entry) {
                $export->record(self::BILLING_ENTRY, $entry->id(), $this->values->of($entry));
            }
        }
        foreach (array_chunk($this->idsOf($found, self::CUSTOM_FIELDS), self::BATCH) as $batch) {
            foreach (array_filter($this->fields->values(DealExtension::RECORD, $batch)) as $id => $values) {
                $export->record(self::CUSTOM_FIELDS, $id, array_map($this->exported(...), $values));
            }
        }
    }

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        throw new \LogicException('Erasure of personal data comes in a later release.');
    }

    /**
     * A custom field's value as the export writes it: a date as ISO 8601 and
     * an amount as its minor units and currency.
     */
    private function exported(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \DateTimeInterface => $value->format(\DateTimeInterface::ATOM),
            $value instanceof Money => ['amount_minor' => $value->minor(), 'currency' => $value->currency()->code()],
            default => $value,
        };
    }

    /**
     * @return list<string>
     */
    private function idsOf(FoundRecords $found, string $record): array
    {
        return array_map(static fn (FoundRecord $one): string => $one->id, $found->of($record));
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return list<string>
     */
    private function ids(string $dql, array $parameters): array
    {
        $query = $this->em->createQuery($dql);
        foreach ($parameters as $name => $value) {
            $query->setParameter($name, $value);
        }

        $ids = [];
        foreach ($query->getSingleColumnResult() as $id) {
            $ids[] = $this->id($id);
        }

        return $ids;
    }

    private function id(mixed $id): string
    {
        return \is_string($id) ? $id : throw new \UnexpectedValueException('An id is a string.');
    }

    /**
     * The condition that one of the fields mentions one of the patterns.
     *
     * @param list<string> $fields
     * @param list<string> $patterns
     *
     * @return array{string, array<string, string>}
     */
    private function mentions(string $alias, array $fields, array $patterns): array
    {
        $conditions = [];
        $parameters = [];
        foreach ($patterns as $index => $pattern) {
            $parameters['mention'.$index] = $pattern;
            foreach ($fields as $field) {
                $conditions[] = "LOWER({$alias}.{$field}) LIKE :mention{$index} ESCAPE '".Mentions::ESCAPE."'";
            }
        }

        return ['('.implode(' OR ', $conditions).')', $parameters];
    }
}
