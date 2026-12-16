<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Identity\Application\UserPhotos;
use Foresi\Identity\Domain\ApiToken;
use Foresi\Identity\Domain\ExternalIdentity;
use Foresi\Identity\Domain\Invitation;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\OAuth\AuthorizationCode;
use Foresi\Identity\Domain\OAuth\RefreshToken;
use Foresi\Identity\Domain\Passkey;
use Foresi\Identity\Domain\User;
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
use Foresi\Shared\Domain\View\SavedView;
use Foresi\Shared\Domain\View\SavedViewUserState;
use Foresi\Shared\Domain\View\Visibility;

/**
 * The people's accounts: the user with their photo, their membership, the
 * invitations to them or from them, their API tokens, passkeys, accounts at
 * sign-in providers and OAuth grants, and the views they keep for themselves.
 * Secrets and their hashes never leave: not the password, the second factor,
 * the recovery codes or the secret of a token or a code.
 *
 * Erasure (spec 36.13 D7) keeps the user, as the firm's work names it, but
 * erases it (User::erase()): nobody can sign in to it any more, its tokens are
 * revoked, its grants, passkeys and provider accounts deleted, its membership
 * deactivated and its photo deleted once the erasure is stored. The screens
 * name it a former user. An invitation to the person is erased and revoked;
 * one they sent stays with the firm.
 */
final readonly class IdentityPersonalData implements PersonalDataSource
{
    public const string USER = 'user';
    public const string MEMBERSHIP = 'membership';
    public const string INVITATION = 'invitation';
    public const string API_TOKEN = 'api_token';
    public const string PASSKEY = 'passkey';
    public const string EXTERNAL_IDENTITY = 'external_identity';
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
        self::EXTERNAL_IDENTITY => ExternalIdentity::class,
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
        private PersonalValues $personal,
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
            ...$this->ids(self::EXTERNAL_IDENTITY, 'SELECT x.id FROM '.ExternalIdentity::class.' x WHERE x.userId IN (:ids)', $users, FoundBy::User),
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
        /** @var array<string, array<string, object>> $entities by record kind, then by id */
        $entities = [];
        foreach (self::ENTITIES as $record => $class) {
            foreach ($this->em->getRepository($class)->findBy(['id' => $this->foundIds($found, $record)]) as $entity) {
                $entities[$record][$entity->id()] = $entity;
            }
        }
        /** @var list<SavedViewUserState> $states */
        $states = $this->em->createQuery('SELECT s FROM '.SavedViewUserState::class.' s WHERE '.self::STATE_ID.' IN (:ids)')
            ->setParameter('ids', $this->foundIds($found, self::SAVED_VIEW_STATE))
            ->getResult();
        foreach ($states as $state) {
            $entities[self::SAVED_VIEW_STATE][$state->viewId().'-'.$state->userId()] = $state;
        }

        // The accounts first: what hangs on them is revoked or deleted whether it was found or not.
        $erased = [];
        foreach ($entities[self::USER] ?? [] as $user) {
            if (!$user instanceof User) {
                continue;
            }
            if (\in_array($user->id(), $subject->userIds, true) || $subject->hasEmailAddress($user->email())) {
                $this->eraseUser($user, $context);
                $erased[$user->id()] = true;
            } else {
                // Found by the address it asked to move to: the account is someone else's, the request is not.
                $user->cancelEmailChange();
            }
        }

        $outcome = [];
        foreach ($found->all() as $record) {
            $entity = $entities[$record->record][$record->id] ?? null;
            $outcome[] = null === $entity
                ? RecordErasure::deleted($record->record, $record->id)
                : $this->eraseRecord($record, $entity, $subject, $erased, $context->at);
        }

        return new ErasureOutcome(...$outcome);
    }

    /**
     * @param array<string, true> $erased the users erased by this erasure, by id
     */
    private function eraseRecord(FoundRecord $record, object $entity, DataSubject $subject, array $erased, \DateTimeImmutable $at): RecordErasure
    {
        switch (true) {
            case $entity instanceof User:
                return RecordErasure::erased($record->record, $record->id);
            case $entity instanceof Membership:
                // The membership of an erased user was deactivated with it. A membership found by
                // the contact alone belongs to a user the request does not name: it keeps working.
                if (isset($erased[$entity->userId()])) {
                    $entity->deactivate($at);
                }

                return RecordErasure::erased($record->record, $record->id);
            case $entity instanceof Invitation:
                if ($this->invites($entity, $subject)) {
                    $this->personal->erase($entity, $subject);
                    $entity->revoke($at);
                } else {
                    // The person invited someone else: the invitation stays with the firm.
                    $this->personal->eraseMentions($entity, $subject);
                }

                return RecordErasure::erased($record->record, $record->id);
            case $entity instanceof ApiToken:
                $entity->revoke(null, $at);
                $this->personal->erase($entity, $subject);

                return RecordErasure::erased($record->record, $record->id);
            case $entity instanceof SavedView:
                if (Visibility::Shared === $entity->visibility()) {
                    // A view the person shared serves the whole firm: it stays.
                    $this->personal->eraseMentions($entity, $subject);

                    return RecordErasure::erased($record->record, $record->id);
                }
                foreach ($this->em->getRepository(SavedViewUserState::class)->findBy(['viewId' => $entity->id()]) as $state) {
                    $this->em->remove($state);
                }
                $this->em->remove($entity);

                return RecordErasure::deleted($record->record, $record->id);
            default:
                // A passkey, a provider account, an OAuth grant or a display of a view: the person's alone.
                $this->em->remove($entity);

                return RecordErasure::deleted($record->record, $record->id);
        }
    }

    /**
     * Erases the account and ends everything that signs it in: whatever the
     * request found, nothing of it may still open Foresi.
     */
    private function eraseUser(User $user, ErasureContext $context): void
    {
        $id = $user->id();
        $at = $context->at;
        $user->erase($at);
        foreach ($this->em->getRepository(Membership::class)->findBy(['user' => $id]) as $membership) {
            $membership->deactivate($at);
        }
        /** @var list<ApiToken> $tokens */
        $tokens = $this->em->getRepository(ApiToken::class)->findBy(['userId' => $id]);
        foreach ($tokens as $token) {
            $token->revoke(null, $at);
        }
        $tokenIds = array_map(static fn (ApiToken $token): string => $token->id(), $tokens);
        $grants = [
            ...$this->em->getRepository(Passkey::class)->findBy(['userId' => $id]),
            ...$this->em->getRepository(ExternalIdentity::class)->findBy(['userId' => $id]),
            ...$this->em->getRepository(AuthorizationCode::class)->findBy(['userId' => $id]),
            ...([] === $tokenIds ? [] : $this->em->getRepository(RefreshToken::class)->findBy(['apiTokenId' => $tokenIds])),
        ];
        foreach ($grants as $grant) {
            $this->em->remove($grant);
        }
        // The file goes only once the erasure is stored: a plan, or a failed erasure, keeps it.
        $context->afterwards(fn () => $this->photos->remove($id));
    }

    /**
     * Whether the invitation is to the person: to their contact or to one of their addresses.
     */
    private function invites(Invitation $invitation, DataSubject $subject): bool
    {
        $party = $invitation->party();

        return $party instanceof \Foresi\Party\Contract\PartyRef && \in_array($party->id(), $subject->partyIds, true)
            || $subject->hasEmailAddress($invitation->email());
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
