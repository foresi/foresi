<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Webhooks\Integration\Privacy;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Foresi\Privacy\Contract\Mentions;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\PersonalDataExport;
use Foresi\Shared\Contract\Privacy\PersonalDataSource;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Webhooks\Domain\DisabledReason;
use Foresi\Webhooks\Domain\WebhookEndpoint;
use Foresi\Webhooks\Infrastructure\Dbal\WebhookDeliveryTable as T;

/**
 * The webhooks of a person: the endpoints they own, and the deliveries whose
 * body names them, by the id of their contact or user, their name or their
 * e-mail address. Deliveries are pruned after thirty days, so only the recent
 * ones are found. The signing secrets never leave.
 *
 * Erasure replaces the person's names and e-mail addresses in the bodies of
 * the deliveries at once, rather than wait for the prune; the ids stay, as
 * everywhere else. An endpoint the person owns stays the firm's, turned off
 * as when its owner loses access, with their names taken out of its
 * description.
 */
final readonly class WebhooksPersonalData implements PersonalDataSource
{
    public const string ENDPOINT = 'webhook_endpoint';
    public const string DELIVERY = 'webhook_delivery';

    /** The columns of a delivery in an export; the attempts hold nothing about a person. */
    private const array COLUMNS = [T::ID, T::ENDPOINT_ID, T::EVENT_ID, T::EVENT_TYPE, T::KIND, T::BODY, T::STATUS, T::ATTEMPTS, T::LAST_STATUS_CODE, T::CREATED_AT, T::NEXT_ATTEMPT_AT, T::FINISHED_AT];

    /** Ids per query at most, well below the parameter limits of the databases. */
    private const int CHUNK = 500;

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
    ) {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        $endpoints = $this->em->createQuery('SELECT e.id FROM '.WebhookEndpoint::class.' e WHERE e.ownerId IN (:ids)')
            ->setParameter('ids', $subject->userIds)
            ->getSingleColumnResult();

        return new FoundRecords(
            ...$this->deliveries($this->idPatterns($subject->partyIds), FoundBy::Contact),
            ...$this->deliveries($this->idPatterns($subject->userIds), FoundBy::User),
            ...array_map(static fn (mixed $id): FoundRecord => new FoundRecord(self::ENDPOINT, self::text($id), FoundBy::User), $endpoints),
            ...$this->deliveries([...Mentions::patterns($subject), ...$this->jsonMentions($subject)], FoundBy::Mention),
        );
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        foreach ($this->em->getRepository(WebhookEndpoint::class)->findBy(['id' => $this->ids($found, self::ENDPOINT)]) as $endpoint) {
            $export->record(self::ENDPOINT, $endpoint->id(), $this->values->of($endpoint));
        }
        $db = $this->em->getConnection();
        $rows = $db->fetchAllAssociative(
            \sprintf('SELECT %s FROM %s WHERE %s IN (?)', implode(', ', self::COLUMNS), T::DELIVERY, T::ID),
            [$this->ids($found, self::DELIVERY)],
            [ArrayParameterType::STRING],
        );
        $platform = $db->getDatabasePlatform();
        foreach ($rows as $row) {
            $values = [];
            foreach (self::COLUMNS as $column) {
                $values[$column] = $row[$column];
            }
            foreach ([T::CREATED_AT, T::NEXT_ATTEMPT_AT, T::FINISHED_AT] as $column) {
                $at = Type::getType(Types::DATETIME_IMMUTABLE)->convertToPHPValue($row[$column], $platform);
                $values[$column] = $at instanceof \DateTimeImmutable ? $at->format('Y-m-d\TH:i:s.uP') : null;
            }
            $values[T::BODY] = json_decode(self::text($row[T::BODY]), true);
            $export->record(self::DELIVERY, self::text($row[T::ID]), $values);
        }
    }

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        $erased = [];
        $endpoints = [];
        foreach (array_chunk($this->ids($found, self::ENDPOINT), self::CHUNK) as $chunk) {
            foreach ($this->em->getRepository(WebhookEndpoint::class)->findBy(['id' => $chunk]) as $endpoint) {
                $endpoints[$endpoint->id()] = $endpoint;
            }
        }
        foreach ($this->ids($found, self::ENDPOINT) as $id) {
            $endpoint = $endpoints[$id] ?? null;
            if (!$endpoint instanceof WebhookEndpoint) {
                $erased[] = RecordErasure::deleted(self::ENDPOINT, $id);

                continue;
            }
            // Nobody acts as an erased person any more: as when its owner loses access.
            if ($endpoint->isActive()) {
                $endpoint->disable(DisabledReason::OwnerLostAccess, $context->at);
            }
            $description = Mentions::replace($subject, $endpoint->description());
            if ($description !== $endpoint->description()) {
                $endpoint->change($context->at, description: mb_substr((string) $description, 0, WebhookEndpoint::DESCRIPTION_MAX_LENGTH));
            }
            $erased[] = RecordErasure::erased(self::ENDPOINT, $id);
        }

        $db = $this->em->getConnection();
        $ids = $this->ids($found, self::DELIVERY);
        $stored = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $rows = $db->fetchAllAssociative(\sprintf('SELECT %s, %s FROM %s WHERE %s IN (?)', T::ID, T::BODY, T::DELIVERY, T::ID), [$chunk], [ArrayParameterType::STRING]);
            foreach ($rows as $row) {
                $id = self::text($row[T::ID]);
                $stored[$id] = true;
                $body = json_decode(self::text($row[T::BODY]), true);
                if (null === $body) {
                    continue;
                }
                $replaced = Mentions::replaceIn($subject, $body);
                if ($replaced !== $body) {
                    // Encoded as the fan-out encodes it.
                    $db->executeStatement(\sprintf('UPDATE %s SET %s = ? WHERE %s = ?', T::DELIVERY, T::BODY, T::ID), [json_encode($replaced, \JSON_THROW_ON_ERROR), $id]);
                }
            }
        }
        foreach ($ids as $id) {
            $erased[] = isset($stored[$id]) ? RecordErasure::erased(self::DELIVERY, $id) : RecordErasure::deleted(self::DELIVERY, $id);
        }

        return new ErasureOutcome(...$erased);
    }

    /**
     * An id is a uuid: nothing in it means anything to LIKE.
     *
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private function idPatterns(array $ids): array
    {
        return array_map(static fn (string $id): string => '%'.$id.'%', $ids);
    }

    /**
     * The names and e-mail addresses as JSON writes them, every letter outside
     * ASCII escaped, such as "Nov\u00e1k" for "Novák": a body holds them so.
     *
     * @return list<string>
     */
    private function jsonMentions(DataSubject $subject): array
    {
        $patterns = [];
        foreach ([...$subject->names, ...$subject->emailAddresses] as $term) {
            foreach ([$term, mb_strtolower($term)] as $variant) {
                $json = strtolower(substr(json_encode($variant, \JSON_THROW_ON_ERROR), 1, -1));
                $patterns[] = '%'.strtr($json, [Mentions::ESCAPE => Mentions::ESCAPE.Mentions::ESCAPE, '%' => Mentions::ESCAPE.'%', '_' => Mentions::ESCAPE.'_']).'%';
            }
        }

        return $patterns;
    }

    /**
     * @param list<string> $patterns lowercase and escaped
     *
     * @return list<FoundRecord>
     */
    private function deliveries(array $patterns, FoundBy $by): array
    {
        if ([] === $patterns) {
            return [];
        }
        $conditions = array_map(static fn (): string => \sprintf("LOWER(%s) LIKE ? ESCAPE '%s'", T::BODY, Mentions::ESCAPE), $patterns);
        $found = [];
        foreach ($this->em->getConnection()->fetchFirstColumn(\sprintf('SELECT %s FROM %s WHERE %s', T::ID, T::DELIVERY, implode(' OR ', $conditions)), $patterns) as $id) {
            $found[] = new FoundRecord(self::DELIVERY, self::text($id), $by);
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    private function ids(FoundRecords $found, string $record): array
    {
        return array_map(static fn (FoundRecord $one): string => $one->id, $found->of($record));
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }
}
