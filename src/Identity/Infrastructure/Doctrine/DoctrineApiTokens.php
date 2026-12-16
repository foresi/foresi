<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Identity\Application\ApiTokenRecord;
use Foresi\Identity\Application\ApiTokens;
use Foresi\Identity\Domain\ApiScope;
use Foresi\Identity\Domain\ApiToken;

/**
 * The records are read as scalars, without loading the entities.
 */
final readonly class DoctrineApiTokens implements ApiTokens
{
    private const string RECORD = 'SELECT t.id AS id, t.userId AS userId, t.name AS name, t.scopes AS scopes, t.lastFour AS lastFour, t.createdAt AS createdAt, t.expiresAt AS expiresAt, t.lastUsedAt AS lastUsedAt, t.revokedAt AS revokedAt, t.oauthClientId AS oauthClientId FROM '.ApiToken::class.' t';

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function add(ApiToken $token): void
    {
        $this->entityManager->persist($token);
    }

    public function find(string $id): ?ApiToken
    {
        return $this->entityManager->getRepository(ApiToken::class)->findOneBy(['id' => $id]);
    }

    public function ofUser(string $userId): array
    {
        return $this->entityManager->getRepository(ApiToken::class)->findBy(['userId' => $userId, 'oauthClientId' => null], ['id' => 'DESC']);
    }

    public function all(): array
    {
        return $this->entityManager->getRepository(ApiToken::class)->findBy(['oauthClientId' => null], ['id' => 'DESC']);
    }

    public function connections(?string $userId): array
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('t')->from(ApiToken::class, 't')
            ->where('t.oauthClientId IS NOT NULL')
            ->orderBy('t.id', \SortDirection::Descending);
        if (null !== $userId) {
            $query->andWhere('t.userId = :user')->setParameter('user', $userId);
        }
        /** @var list<ApiToken> $tokens */
        $tokens = $query->getQuery()->getResult();

        return $tokens;
    }

    /**
     * An update query, not a change of the entity: it writes no audit entry.
     */
    public function rotate(string $id, string $tokenHash, string $lastFour, \DateTimeImmutable $expiresAt): void
    {
        $this->entityManager
            ->createQuery('UPDATE '.ApiToken::class.' t SET t.tokenHash = :hash, t.lastFour = :lastFour, t.expiresAt = :expires WHERE t.id = :id AND t.oauthClientId IS NOT NULL')
            ->setParameter('hash', $tokenHash)
            ->setParameter('lastFour', $lastFour)
            ->setParameter('expires', $expiresAt, 'datetime_immutable')
            ->setParameter('id', $id)
            ->execute();
    }

    public function byHash(string $tokenHash): ?ApiTokenRecord
    {
        $rows = $this->rows(' WHERE t.tokenHash = :hash', ['hash' => [$tokenHash, null]]);

        return [] === $rows ? null : $this->record($rows[0]);
    }

    public function records(): array
    {
        return array_map($this->record(...), $this->rows(' ORDER BY t.id DESC', []));
    }

    /**
     * An update query, not a change of the entity: it writes no audit entry.
     */
    public function touch(string $id, \DateTimeImmutable $now, \DateTimeImmutable $usedAfter): void
    {
        $this->entityManager
            ->createQuery('UPDATE '.ApiToken::class.' t SET t.lastUsedAt = :now WHERE t.id = :id AND (t.lastUsedAt IS NULL OR t.lastUsedAt <= :after)')
            ->setParameter('now', $now, 'datetime_immutable')
            ->setParameter('id', $id)
            ->setParameter('after', $usedAfter, 'datetime_immutable')
            ->execute();
    }

    public function flush(): void
    {
        $this->entityManager->flush();
    }

    /**
     * @param array<string, array{mixed, ?string}> $parameters value and type by name
     *
     * @return list<array{id: string, userId: string, name: string, scopes: list<string>, lastFour: string, createdAt: string, expiresAt: string, lastUsedAt: ?string, revokedAt: ?string, oauthClientId: ?string}>
     */
    private function rows(string $where, array $parameters): array
    {
        $query = $this->entityManager->createQuery(self::RECORD.$where);
        foreach ($parameters as $name => [$value, $type]) {
            $query->setParameter($name, $value, $type);
        }
        /** @var list<array<string, mixed>> $result */
        $result = $query->getArrayResult();

        /** @var \Closure(array<mixed>): array{id: string, userId: string, name: string, scopes: list<string>, lastFour: string, createdAt: string, expiresAt: string, lastUsedAt: ?string, revokedAt: ?string, oauthClientId: ?string} $record */
        $record = static fn (array $row): array => array_map(self::scalar(...), $row);

        return array_map($record, $result);
    }

    /**
     * @return string|list<string>|null
     */
    private static function scalar(mixed $value): string|array|null
    {
        return match (true) {
            $value instanceof \DateTimeImmutable => $value->format(\DATE_ATOM),
            \is_array($value) => array_values(array_map(static fn (mixed $item): string => \is_string($item) ? $item : '', $value)),
            null === $value => null,
            default => \is_scalar($value) ? (string) $value : '',
        };
    }

    /**
     * @param array{id: string, userId: string, name: string, scopes: list<string>, lastFour: string, createdAt: string, expiresAt: string, lastUsedAt: ?string, revokedAt: ?string, oauthClientId: ?string} $row
     */
    private function record(array $row): ApiTokenRecord
    {
        return new ApiTokenRecord(
            $row['id'],
            $row['userId'],
            $row['name'],
            array_values(array_filter(array_map(ApiScope::tryFrom(...), $row['scopes']))),
            $row['lastFour'],
            new \DateTimeImmutable($row['createdAt']),
            new \DateTimeImmutable($row['expiresAt']),
            null === $row['lastUsedAt'] ? null : new \DateTimeImmutable($row['lastUsedAt']),
            null === $row['revokedAt'] ? null : new \DateTimeImmutable($row['revokedAt']),
            $row['oauthClientId'],
        );
    }
}
