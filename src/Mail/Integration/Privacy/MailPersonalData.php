<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Mail\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Mail\Contract\RetainedMessages;
use Foresi\Mail\Domain\InboundAddress;
use Foresi\Mail\Domain\MailMessage;
use Foresi\Privacy\Contract\Mentions;
use Foresi\Privacy\Contract\PersonalValues;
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
use Foresi\Shared\Contract\Privacy\RetainedDocument;
use Foresi\Shared\Contract\Privacy\Retention;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The mail Foresi received about a person: a message they sent or whose
 * subject names them, with its raw file, and the inbound addresses that
 * belong to them.
 *
 * Erasure keeps unchanged a message a record the law requires to keep holds
 * (RetainedMessages), such as the mail a bank statement came in, for the
 * period of the firm's country from the day it came. It removes a message the
 * person sent, with its raw file once the erasure is stored, and replaces the
 * person's name in the subject of a message that only mentions them. Their
 * own addresses are revoked, and their name taken out of the label.
 *
 * When the period of a kept message ends, it is removed with its raw file as
 * a message the person sent is: their names and addresses are erased by
 * then, so a subject that only mentions them could no longer be told apart.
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
        private PersonalValues $personalValues,
        private Retention $retention,
        #[Autowire(param: 'app.inbound_mail_dir')]
        private string $directory,
        /** @var iterable<RetainedMessages> */
        #[AutowireIterator(RetainedMessages::TAG)]
        private iterable $retainedMessages = [],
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
        $erased = [];
        $addresses = $this->byId($this->load(InboundAddress::class, $found->of(self::ADDRESS)));
        foreach ($found->of(self::ADDRESS) as $record) {
            $address = $addresses[$record->id] ?? null;
            if (!$address instanceof InboundAddress) {
                $erased[] = RecordErasure::deleted(self::ADDRESS, $record->id);

                continue;
            }
            // The address takes in mail for the person no more, as their other credentials (D7).
            $address->revoke($context->at);
            $label = mb_substr((string) Mentions::replace($subject, $address->label()), 0, InboundAddress::MAX_LABEL);
            if ($label !== $address->label()) {
                $address->rename($label);
            }
            $erased[] = RecordErasure::erased(self::ADDRESS, $address->id());
        }

        $messages = $this->byId($this->load(MailMessage::class, $found->of(self::MESSAGE)));
        // Kept until now, its period ended: no record holds it for the person any more.
        $retained = $context->retentionEnded ? [] : $this->retained(array_keys($messages));
        foreach ($found->of(self::MESSAGE) as $record) {
            $message = $messages[$record->id] ?? null;
            if (!$message instanceof MailMessage) {
                $erased[] = RecordErasure::deleted(self::MESSAGE, $record->id);

                continue;
            }
            if (isset($retained[$message->id()])) {
                $erased[] = $this->retention->retained(self::MESSAGE, $message->id(), RetainedDocument::SourceMessage, $message->receivedAt());

                continue;
            }
            if (FoundBy::Mention === $record->by) {
                // A message of someone else that names the person: its subject only; its raw file is the sender's.
                $this->personalValues->eraseMentions($message, $subject);
                $erased[] = RecordErasure::erased(self::MESSAGE, $message->id());

                continue;
            }
            $this->em->remove($message);
            $path = $this->rawPath($message);
            if (null !== $path) {
                $context->afterwards(static function () use ($path): void {
                    if (is_file($path)) {
                        unlink($path);
                    }
                });
            }
            $erased[] = RecordErasure::deleted(self::MESSAGE, $message->id());
        }

        return new ErasureOutcome(...$erased);
    }

    /**
     * The messages a record the law requires to keep holds, by id.
     *
     * @param list<string> $ids
     *
     * @return array<string, string>
     */
    private function retained(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $retained = [];
        foreach ($this->retainedMessages as $consumer) {
            foreach ($consumer->retained($ids) as $id) {
                $retained[$id] = $id;
            }
        }

        return $retained;
    }

    /**
     * The path of the raw file of the message, when its key names the message's own file.
     */
    private function rawPath(MailMessage $message): ?string
    {
        if (1 !== preg_match(self::RAW_KEY, $message->rawKey()) || !str_ends_with($message->rawKey(), $message->id().'.eml')) {
            return null;
        }

        return $this->directory.'/'.$message->rawKey();
    }

    /**
     * @template T of InboundAddress|MailMessage
     *
     * @param list<T> $entities
     *
     * @return array<string, T>
     */
    private function byId(array $entities): array
    {
        $byId = [];
        foreach ($entities as $entity) {
            $byId[$entity->id()] = $entity;
        }

        return $byId;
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
