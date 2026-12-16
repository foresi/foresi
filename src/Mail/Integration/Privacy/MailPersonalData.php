<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Mail\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Mail\Domain\InboundAddress;
use Foresi\Mail\Domain\MailMessage;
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
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The mail Foresi received about a person: a message they sent or whose
 * subject names them, with its raw file, and the inbound addresses that
 * belong to them.
 */
final readonly class MailPersonalData implements PersonalDataSource
{
    public const string MESSAGE = 'mail_message';
    public const string ADDRESS = 'mail_inbound_address';

    private const int BATCH = 500;
    private const string RAW_KEY = '/^(?:[0-9a-f-]{36}\/)?[0-9a-f-]{36}\.eml$/D';

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
        #[Autowire(param: 'app.inbound_mail_dir')]
        private string $directory,
    ) {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        $found = [];
        if ([] !== $subject->userIds) {
            foreach ($this->ids('SELECT a.id FROM '.InboundAddress::class.' a WHERE a.ownerUserId IN (:users)', ['users' => $subject->userIds]) as $id) {
                $found[] = new FoundRecord(self::ADDRESS, $id, FoundBy::User);
            }
        }
        if ([] !== $subject->emailAddresses) {
            foreach ($this->ids('SELECT m.id FROM '.MailMessage::class.' m WHERE LOWER(m.fromAddress) IN (:emails)', ['emails' => $subject->emailAddresses]) as $id) {
                $found[] = new FoundRecord(self::MESSAGE, $id, FoundBy::EmailAddress);
            }
        }
        $patterns = Mentions::patterns($subject);
        if ([] !== $patterns) {
            [$condition, $parameters] = $this->mentions('m', ['subject'], $patterns);
            foreach ($this->ids('SELECT m.id FROM '.MailMessage::class.' m WHERE '.$condition, $parameters) as $id) {
                $found[] = new FoundRecord(self::MESSAGE, $id, FoundBy::Mention);
            }
        }

        return new FoundRecords(...$found);
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        foreach ($this->load(InboundAddress::class, $found->of(self::ADDRESS)) as $address) {
            $export->record(self::ADDRESS, $address->id(), $this->values->of($address));
        }
        foreach ($this->load(MailMessage::class, $found->of(self::MESSAGE)) as $message) {
            $export->record(self::MESSAGE, $message->id(), $this->values->of($message));
            $path = $this->directory.'/'.$message->rawKey();
            if (1 === preg_match(self::RAW_KEY, $message->rawKey()) && is_file($path)) {
                $export->file(self::MESSAGE, $message->id(), $message->id().'.eml', $path);
            }
        }
    }

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        throw new \LogicException('Erasure of personal data comes in a later release.');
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

    /**
     * @template T of object
     *
     * @param class-string<T>   $class
     * @param list<FoundRecord> $found
     *
     * @return list<T>
     */
    private function load(string $class, array $found): array
    {
        $entities = [];
        foreach (array_chunk(array_map(static fn (FoundRecord $record): string => $record->id, $found), self::BATCH) as $batch) {
            $entities = [...$entities, ...$this->em->getRepository($class)->findBy(['id' => $batch])];
        }

        return $entities;
    }
}
