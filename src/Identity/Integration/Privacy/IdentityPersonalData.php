<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Identity\Application\UserPhotos;
use Foresi\Identity\Domain\ApiToken;
use Foresi\Identity\Domain\Invitation;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\OAuth\AuthorizationCode;
use Foresi\Identity\Domain\OAuth\RefreshToken;
use Foresi\Identity\Domain\Passkey;
use Foresi\Identity\Domain\User;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\PersonalDataExport;
use Foresi\Shared\Contract\Privacy\PersonalDataSource;
use Foresi\Shared\Domain\View\SavedView;
use Foresi\Shared\Domain\View\SavedViewUserState;

/**
 * The people's accounts: the user with their photo, their membership, the
 * invitations to them or from them, their API tokens, passkeys and OAuth
 * grants, and the views they keep for themselves. Secrets and their hashes
 * never leave: not the password, the second factor, the recovery codes or the
 * secret of a token or a code.
 */
final readonly class IdentityPersonalData implements PersonalDataSource
{
    public const string USER = 'user';
    public const string MEMBERSHIP = 'membership';
    public const string INVITATION = 'invitation';
    public const string API_TOKEN = 'api_token';
    public const string PASSKEY = 'passkey';
    public const string AUTHORIZATION_CODE = 'oauth_authorization_code';
    public const string REFRESH_TOKEN = 'oauth_refresh_token';
    public const string SAVED_VIEW = 'saved_view';
    public const string SAVED_VIEW_STATE = 'saved_view_user_state';

    /** The entity of each record kind with an id of its own. */
    private const array ENTITIES = [
        self::USER => User::class,
        self::MEMBERSHIP => Membership::class,
        self::INVITATION => Invitation::class,
        self::API_TOKEN => ApiToken::class,
        self::PASSKEY => Passkey::class,
        self::AUTHORIZATION_CODE => AuthorizationCode::class,
        self::REFRESH_TOKEN => RefreshToken::class,
        self::SAVED_VIEW => SavedView::class,
    ];

    /** The id of a person's display of a view: the view's and the user's, as the audit log joins them. */
    private const string STATE_ID = "CONCAT(s.viewId, '-', s.userId)";

    /** The values that are secrets or their hashes, left out of every record. */
    private const array SECRETS = [
        'password_hash',
        'totp_secret_sealed',
        'recovery_code_hashes',
        'pending_email_token_hash',
        'token_hash',
        'code_hash',
        'code_challenge',
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
        private UserPhotos $photos,
    ) {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        $contacts = ['ids' => $subject->partyIds];
        $users = ['ids' => $subject->userIds];
        $addresses = ['addresses' => $subject->emailAddresses];

        return new FoundRecords(
            ...$this->ids(self::MEMBERSHIP, 'SELECT m.id FROM '.Membership::class.' m WHERE IDENTITY(m.party) IN (:ids)', $contacts, FoundBy::Contact),
            ...$this->ids(self::INVITATION, 'SELECT i.id FROM '.Invitation::class.' i WHERE IDENTITY(i.party) IN (:ids)', $contacts, FoundBy::Contact),
            ...$this->ids(self::USER, 'SELECT u.id FROM '.User::class.' u WHERE u.id IN (:ids)', $users, FoundBy::User),
            ...$this->ids(self::MEMBERSHIP, 'SELECT m.id FROM '.Membership::class.' m WHERE IDENTITY(m.user) IN (:ids)', $users, FoundBy::User),
            ...$this->ids(self::INVITATION, 'SELECT i.id FROM '.Invitation::class.' i WHERE i.invitedBy IN (:ids)', $users, FoundBy::User),
            ...$this->ids(self::API_TOKEN, 'SELECT t.id FROM '.ApiToken::class.' t WHERE t.userId IN (:ids)', $users, FoundBy::User),
            ...$this->ids(self::PASSKEY, 'SELECT p.id FROM '.Passkey::class.' p WHERE p.userId IN (:ids)', $users, FoundBy::User),
            ...$this->ids(self::AUTHORIZATION_CODE, 'SELECT c.id FROM '.AuthorizationCode::class.' c WHERE c.userId IN (:ids)', $users, FoundBy::User),
            ...$this->ids(self::REFRESH_TOKEN, 'SELECT r.id FROM '.RefreshToken::class.' r WHERE r.apiTokenId IN (SELECT t.id FROM '.ApiToken::class.' t WHERE t.userId IN (:ids))', $users, FoundBy::User),
            ...$this->ids(self::SAVED_VIEW, 'SELECT v.id FROM '.SavedView::class.' v WHERE v.ownerId IN (:ids)', $users, FoundBy::User),
            ...$this->ids(self::SAVED_VIEW_STATE, 'SELECT '.self::STATE_ID.' FROM '.SavedViewUserState::class.' s WHERE s.userId IN (:ids)', $users, FoundBy::User),
            ...$this->ids(self::USER, 'SELECT u.id FROM '.User::class.' u WHERE LOWER(u.email) IN (:addresses) OR LOWER(u.pendingEmail) IN (:addresses)', $addresses, FoundBy::EmailAddress),
            ...$this->ids(self::INVITATION, 'SELECT i.id FROM '.Invitation::class.' i WHERE LOWER(i.email) IN (:addresses)', $addresses, FoundBy::EmailAddress),
        );
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        foreach (self::ENTITIES as $record => $class) {
            foreach ($this->em->getRepository($class)->findBy(['id' => $this->foundIds($found, $record)]) as $entity) {
                $export->record($record, $entity->id(), $this->withoutSecrets($this->values->of($entity)));
                if ($entity instanceof User) {
                    $this->photo($entity, $export);
                }
            }
        }
        $states = $this->em->createQuery('SELECT s FROM '.SavedViewUserState::class.' s WHERE '.self::STATE_ID.' IN (:ids)')
            ->setParameter('ids', $this->foundIds($found, self::SAVED_VIEW_STATE))
            ->getResult();
        foreach ($states as $state) {
            $export->record(self::SAVED_VIEW_STATE, $state->viewId().'-'.$state->userId(), $this->values->of($state));
        }
    }

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        throw new \LogicException('Erasure of personal data comes in a later release.');
    }

    /**
     * @param array<string, list<string>> $parameters
     *
     * @return list<FoundRecord>
     */
    private function ids(string $record, string $dql, array $parameters, FoundBy $by): array
    {
        $found = [];
        foreach ($this->em->createQuery($dql)->setParameters($parameters)->getSingleColumnResult() as $id) {
            $found[] = new FoundRecord($record, \is_string($id) ? $id : '', $by);
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    private function foundIds(FoundRecords $found, string $record): array
    {
        return array_map(static fn (FoundRecord $one): string => $one->id, $found->of($record));
    }

    private function photo(User $user, PersonalDataExport $export): void
    {
        $path = $this->photos->path($user->id());
        if (null !== $path) {
            $export->file(self::USER, $user->id(), 'photo.jpg', $path);
        }
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function withoutSecrets(array $values): array
    {
        return array_diff_key($values, array_flip(self::SECRETS));
    }
}
