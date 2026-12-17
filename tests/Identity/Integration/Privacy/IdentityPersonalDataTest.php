<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Identity\Application\People;
use Foresi\Identity\Application\Person;
use Foresi\Identity\Application\UserRepository;
use Foresi\Identity\Domain\ApiScope;
use Foresi\Identity\Domain\ApiToken;
use Foresi\Identity\Domain\ExternalIdentity;
use Foresi\Identity\Domain\Invitation;
use Foresi\Identity\Domain\InvitationState;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\OAuth\AuthorizationCode;
use Foresi\Identity\Domain\OAuth\OAuthClient;
use Foresi\Identity\Domain\OAuth\OAuthClientKind;
use Foresi\Identity\Domain\OAuth\RefreshToken;
use Foresi\Identity\Domain\Passkey;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\User;
use Foresi\Identity\Infrastructure\Photo\FilesystemUserPhotos;
use Foresi\Identity\Infrastructure\Security\UserProvider;
use Foresi\Identity\Integration\Privacy\IdentityPersonalData;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyKind;
use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Shared\Domain\View\Placement;
use Foresi\Shared\Domain\View\SavedView;
use Foresi\Shared\Domain\View\SavedViewUserState;
use Foresi\Shared\Domain\View\Visibility;
use Foresi\Tests\Identity\Support\IdentityFixtures;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The people's accounts answer a request about a person (ADR 0058): what
 * Identity keeps about them, never a secret, and their photo.
 */
final class IdentityPersonalDataTest extends KernelTestCase
{
    private const string HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    private EntityManagerInterface $em;
    private IdentityFixtures $fixtures;
    private IdentityPersonalData $source;
    private MockClock $clock;
    private string $photoDir;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->fixtures = new IdentityFixtures($this->em);
        $this->fixtures->rebuildSchema();
        $this->clock = new MockClock('2026-12-10 09:00:00', 'UTC');
        $this->photoDir = sys_get_temp_dir().'/foresi-identity-privacy-'.bin2hex(random_bytes(6));
        $this->source = new IdentityPersonalData($this->em, $container->get(RecordValues::class), new FilesystemUserPhotos($this->photoDir), $container->get(PersonalValues::class));
    }

    protected function tearDown(): void
    {
        $files = glob($this->photoDir.'/*');
        foreach (false === $files ? [] : $files as $file) {
            unlink($file);
        }
        if (is_dir($this->photoDir)) {
            rmdir($this->photoDir);
        }
        parent::tearDown();
    }

    public function testFindsTheUserAndWhatTheyHoldByTheirId(): void
    {
        $jana = $this->fixtures->user('jana@example.com');
        $other = $this->fixtures->user('other@example.com');
        $this->fixtures->join($jana, Role::Member);
        $this->fixtures->join($other);
        $token = $this->token($jana);
        $this->token($other);
        $passkey = $this->passkey($jana);
        $this->passkey($other, 'other-credential');
        $code = $this->code($jana);
        $this->code($other);
        $refresh = new RefreshToken($this->uniqueHash(), $token->id(), $this->clock->now());
        $this->em->persist($refresh);
        $view = SavedView::made('contacts', $jana->id(), 'My clients', Visibility::Private, ['match' => 'all', 'conditions' => []], [], null, true, Placement::Primary, 0, $this->clock->now());
        $this->em->persist($view);
        $this->em->persist(SavedView::made('contacts', $other->id(), 'Theirs', Visibility::Private, ['match' => 'all', 'conditions' => []], [], null, true, Placement::Primary, 1, $this->clock->now()));
        $shared = SavedView::made('contacts', $other->id(), 'Shared', Visibility::Shared, ['match' => 'all', 'conditions' => []], [], null, true, Placement::Primary, 2, $this->clock->now());
        $this->em->persist($shared);
        $this->em->persist(new SavedViewUserState($view->id(), $jana->id(), ['columns' => ['name']], $this->clock->now()));
        $this->em->persist(new SavedViewUserState($shared->id(), $jana->id(), ['columns' => ['name']], $this->clock->now()));
        $this->em->persist(new SavedViewUserState($view->id(), $other->id(), ['columns' => ['name']], $this->clock->now()));
        $invitation = $this->invitation('newcomer@example.com', $jana->id());
        $this->invitation('someone@example.com', $other->id());
        $this->em->flush();

        $found = $this->source->find(new DataSubject([], [$jana->id()]));

        self::assertEqualsCanonicalizing([
            new FoundRecord('user', $jana->id(), FoundBy::User),
            new FoundRecord('membership', $this->membershipOf($jana), FoundBy::User),
            new FoundRecord('invitation', $invitation->id(), FoundBy::User),
            new FoundRecord('api_token', $token->id(), FoundBy::User),
            new FoundRecord('passkey', $passkey->id(), FoundBy::User),
            new FoundRecord('oauth_authorization_code', $code->id(), FoundBy::User),
            new FoundRecord('oauth_refresh_token', $refresh->id(), FoundBy::User),
            new FoundRecord('saved_view', $view->id(), FoundBy::User),
            new FoundRecord('saved_view_user_state', $view->id().'-'.$jana->id(), FoundBy::User),
            new FoundRecord('saved_view_user_state', $shared->id().'-'.$jana->id(), FoundBy::User),
        ], $found->all());
    }

    public function testFindsByTheContactTheMembershipAndTheInvitationName(): void
    {
        $guest = $this->fixtures->user('guest@example.com');
        $party = new Party(PartyKind::Person, 'Alex Example', null, null, '');
        $other = new Party(PartyKind::Person, 'Sam Sample', null, null, '');
        $this->em->persist($party);
        $this->em->persist($other);
        $membership = new Membership($guest, Role::Guest, $party);
        $this->em->persist($membership);
        $invitation = $this->invitation('alex@example.com', $guest->id(), $party);
        $this->invitation('sam@example.com', $guest->id(), $other);
        $this->em->flush();

        $found = $this->source->find(new DataSubject([$party->id()], []));

        self::assertEqualsCanonicalizing([
            new FoundRecord('membership', $membership->id(), FoundBy::Contact),
            new FoundRecord('invitation', $invitation->id(), FoundBy::Contact),
        ], $found->all());
    }

    public function testFindsTheUserAndTheInvitationByTheEmailAddressWhateverItsCase(): void
    {
        $jana = $this->fixtures->user('Jana.Example@example.com');
        $moving = $this->fixtures->user('old@example.com');
        $moving->requestEmailChange('jana.new@example.com', self::HASH, $this->clock->now()->modify('+1 day'));
        $this->fixtures->user('other@example.com');
        $inviter = $this->fixtures->user('inviter@example.com');
        $invitation = $this->invitation('JANA.EXAMPLE@example.com', $inviter->id());
        $this->invitation('someone@example.com', $inviter->id());
        $this->em->flush();

        $found = $this->source->find(new DataSubject([], ['019a0000-0000-7000-8000-000000000999'], ['jana.example@EXAMPLE.com', 'jana.new@example.com']));

        self::assertEqualsCanonicalizing([
            new FoundRecord('user', $jana->id(), FoundBy::EmailAddress),
            new FoundRecord('user', $moving->id(), FoundBy::EmailAddress),
            new FoundRecord('invitation', $invitation->id(), FoundBy::EmailAddress),
        ], $found->all());
    }

    public function testTheIdComesBeforeTheEmailAddress(): void
    {
        $jana = $this->fixtures->user('jana@example.com');

        $found = $this->source->find(new DataSubject([], [$jana->id()], ['jana@example.com']));

        self::assertEquals([new FoundRecord('user', $jana->id(), FoundBy::User)], $found->all());
    }

    public function testFindsNothingOfOtherPeople(): void
    {
        $other = $this->fixtures->user('other@example.com');
        $this->fixtures->join($other);
        $this->token($other);

        $found = $this->source->find(new DataSubject(['019a0000-0000-7000-8000-000000000998'], ['019a0000-0000-7000-8000-000000000999'], ['nobody@example.com'], ['Nobody Example']));

        self::assertTrue($found->isEmpty());
    }

    public function testExportsTheValuesWithoutSecretsAndThePhoto(): void
    {
        $jana = $this->fixtures->user('jana@example.com');
        $jana->enrolTwoFactor('sealed-totp-secret', [self::HASH]);
        $jana->requestEmailChange('jana.new@example.com', self::HASH, $this->clock->now()->modify('+1 day'));
        $this->fixtures->join($jana, Role::Member);
        $token = $this->token($jana);
        $passkey = $this->passkey($jana);
        $code = $this->code($jana);
        $refresh = new RefreshToken($this->uniqueHash(), $token->id(), $this->clock->now());
        $this->em->persist($refresh);
        $view = SavedView::made('contacts', $jana->id(), 'My clients', Visibility::Private, ['match' => 'all', 'conditions' => []], [], null, true, Placement::Primary, 0, $this->clock->now());
        $this->em->persist($view);
        $this->em->persist(new SavedViewUserState($view->id(), $jana->id(), ['columns' => ['name']], $this->clock->now()));
        $invitation = $this->invitation('newcomer@example.com', $jana->id());
        $this->em->flush();
        mkdir($this->photoDir, 0o700, true);
        file_put_contents($this->photoDir.'/'.$jana->id().'.jpg', 'jpeg-bytes');
        $subject = new DataSubject([], [$jana->id()]);
        $export = new InMemoryPersonalDataExport();

        $this->source->export($subject, $this->source->find($subject), $export);

        self::assertSame(['user', 'membership', 'invitation', 'api_token', 'passkey', 'oauth_authorization_code', 'oauth_refresh_token', 'saved_view', 'saved_view_user_state'], array_keys($export->records));
        $user = $export->valuesOf('user', $jana->id());
        self::assertNotNull($user);
        self::assertSame('jana@example.com', $user['email']);
        self::assertSame('Example Company', $user['display_name']);
        self::assertSame('jana.new@example.com', $user['pending_email']);
        foreach (['password_hash', 'totp_secret_sealed', 'recovery_code_hashes', 'pending_email_token_hash'] as $secret) {
            self::assertArrayNotHasKey($secret, $user);
        }
        self::assertSame($jana->id(), $export->valuesOf('membership', $this->membershipOf($jana))['user_id'] ?? null);
        $invitationValues = $export->valuesOf('invitation', $invitation->id());
        self::assertNotNull($invitationValues);
        self::assertSame('newcomer@example.com', $invitationValues['email']);
        self::assertArrayNotHasKey('token_hash', $invitationValues);
        $tokenValues = $export->valuesOf('api_token', $token->id()) ?? [];
        self::assertSame('Laptop', $tokenValues['name'] ?? null);
        self::assertArrayNotHasKey('token_hash', $tokenValues);
        $passkeyValues = $export->valuesOf('passkey', $passkey->id()) ?? [];
        self::assertSame('My phone', $passkeyValues['name'] ?? null);
        self::assertArrayNotHasKey('public_key', $passkeyValues);
        $codeValues = $export->valuesOf('oauth_authorization_code', $code->id()) ?? [];
        self::assertSame($jana->id(), $codeValues['user_id'] ?? null);
        self::assertArrayNotHasKey('code_hash', $codeValues);
        self::assertArrayNotHasKey('code_challenge', $codeValues);
        $refreshValues = $export->valuesOf('oauth_refresh_token', $refresh->id()) ?? [];
        self::assertSame($token->id(), $refreshValues['api_token_id'] ?? null);
        self::assertArrayNotHasKey('token_hash', $refreshValues);
        self::assertSame('My clients', $export->valuesOf('saved_view', $view->id())['name'] ?? null);
        self::assertSame(['columns' => ['name']], $export->valuesOf('saved_view_user_state', $view->id().'-'.$jana->id())['display'] ?? null);
        self::assertSame([['record' => 'user', 'id' => $jana->id(), 'name' => 'photo.jpg', 'path' => $this->photoDir.'/'.$jana->id().'.jpg']], $export->files);
        self::assertStringNotContainsString(self::HASH, (string) json_encode($export->records));
        self::assertStringNotContainsString(self::CHALLENGE, (string) json_encode($export->records));
        self::assertStringNotContainsString('sealed-totp-secret', (string) json_encode($export->records));
    }

    public function testExportsOnlyTheFoundRecords(): void
    {
        $jana = $this->fixtures->user('jana@example.com');
        $other = $this->fixtures->user('other@example.com');
        $view = SavedView::made('contacts', $jana->id(), 'Mine', Visibility::Private, ['match' => 'all', 'conditions' => []], [], null, true, Placement::Primary, 0, $this->clock->now());
        $second = SavedView::made('contacts', $jana->id(), 'Second', Visibility::Private, ['match' => 'all', 'conditions' => []], [], null, true, Placement::Primary, 1, $this->clock->now());
        $this->em->persist($view);
        $this->em->persist($second);
        $this->em->persist(new SavedViewUserState($view->id(), $jana->id(), [], $this->clock->now()));
        $this->em->persist(new SavedViewUserState($second->id(), $jana->id(), [], $this->clock->now()));
        $this->em->flush();
        $export = new InMemoryPersonalDataExport();

        $this->source->export(new DataSubject([], [$jana->id()]), new FoundRecords(
            new FoundRecord('user', $jana->id(), FoundBy::User),
            new FoundRecord('saved_view_user_state', $view->id().'-'.$jana->id(), FoundBy::User),
        ), $export);

        self::assertSame([$jana->id()], array_keys($export->records['user']));
        self::assertSame([$view->id().'-'.$jana->id()], array_keys($export->records['saved_view_user_state']));
        self::assertArrayNotHasKey($other->id(), $export->records['user']);
        self::assertSame([], $export->files);
    }

    public function testErasesTheUserAndEndsEverythingThatSignsThemIn(): void
    {
        $jana = $this->fixtures->user('jana@example.com');
        $jana->enrolTwoFactor('sealed-totp-secret', [self::HASH]);
        $jana->requestEmailChange('jana.new@example.com', self::HASH, $this->clock->now()->modify('+1 day'));
        $jana->webauthnUserHandle();
        $jana->changePhoto();
        $sessions = $jana->sessionVersion();
        $devices = $jana->trustedDeviceVersion();
        $other = $this->fixtures->user('other@example.com');
        $other->requestEmailChange('other.new@example.com', $this->uniqueHash(), $this->clock->now()->modify('+1 day'));
        $this->fixtures->join($jana, Role::Member);
        $this->fixtures->join($other);
        $token = $this->token($jana);
        $othersToken = $this->token($other);
        $passkey = $this->passkey($jana);
        $othersPasskey = $this->passkey($other, 'other-credential');
        $code = $this->code($jana);
        $othersCode = $this->code($other);
        $refresh = new RefreshToken($this->uniqueHash(), $token->id(), $this->clock->now());
        $this->em->persist($refresh);
        $othersRefresh = new RefreshToken($this->uniqueHash(), $othersToken->id(), $this->clock->now());
        $this->em->persist($othersRefresh);
        $identity = new ExternalIdentity($jana->id(), '01900000-0000-7000-8000-0000000000f1', 'https://login.example.com', 'subject-of-jana', null, 'jana@example.com', $this->clock->now());
        $this->em->persist($identity);
        $othersIdentity = new ExternalIdentity($other->id(), '01900000-0000-7000-8000-0000000000f1', 'https://login.example.com', 'subject-of-other', null, 'other@example.com', $this->clock->now());
        $this->em->persist($othersIdentity);
        $private = SavedView::made('contacts', $jana->id(), 'My clients', Visibility::Private, ['match' => 'all', 'conditions' => []], [], null, true, Placement::Primary, 0, $this->clock->now());
        $shared = SavedView::made('contacts', $jana->id(), 'Everyone', Visibility::Shared, ['match' => 'all', 'conditions' => []], [], null, true, Placement::Primary, 1, $this->clock->now());
        $othersView = SavedView::made('contacts', $other->id(), 'Their clients', Visibility::Shared, ['match' => 'all', 'conditions' => []], [], null, true, Placement::Primary, 2, $this->clock->now());
        $this->em->persist($private);
        $this->em->persist($shared);
        $this->em->persist($othersView);
        $this->em->persist(new SavedViewUserState($private->id(), $jana->id(), ['columns' => ['name']], $this->clock->now()));
        // Another person's display of the person's own view goes with the view.
        $this->em->persist(new SavedViewUserState($private->id(), $other->id(), ['columns' => ['name']], $this->clock->now()));
        // The person's display of another person's view goes alone.
        $this->em->persist(new SavedViewUserState($othersView->id(), $jana->id(), ['columns' => ['name']], $this->clock->now()));
        $kept = new SavedViewUserState($shared->id(), $other->id(), ['columns' => ['name']], $this->clock->now());
        $this->em->persist($kept);
        $sent = $this->invitation('newcomer@example.com', $jana->id());
        $this->em->flush();
        mkdir($this->photoDir, 0o700, true);
        file_put_contents($this->photoDir.'/'.$jana->id().'.jpg', 'jpeg-bytes');
        $subject = new DataSubject([], [$jana->id()], ['jana@example.com', 'jana.new@example.com'], ['Example Company']);
        $found = $this->source->find($subject);
        $context = new ErasureContext('01900000-0000-7000-8000-000000000002', $this->clock->now());

        $outcome = $this->source->erase($subject, $found, $context);
        $this->em->flush();
        $this->em->clear();

        self::assertEqualsCanonicalizing([
            'user '.$jana->id().' erased',
            'membership '.$this->membershipOf($jana).' erased',
            'invitation '.$sent->id().' erased',
            'api_token '.$token->id().' erased',
            'passkey '.$passkey->id().' deleted',
            'external_identity '.$identity->id().' deleted',
            'oauth_authorization_code '.$code->id().' deleted',
            'oauth_refresh_token '.$refresh->id().' deleted',
            'saved_view '.$private->id().' deleted',
            'saved_view '.$shared->id().' erased',
            'saved_view_user_state '.$private->id().'-'.$jana->id().' deleted',
            'saved_view_user_state '.$othersView->id().'-'.$jana->id().' deleted',
        ], $this->results($outcome));
        $erased = $this->em->find(User::class, $jana->id());
        self::assertInstanceOf(User::class, $erased);
        self::assertTrue($erased->isErased());
        self::assertEquals($this->clock->now(), $erased->erasedAt());
        self::assertSame('erased-'.$jana->id().'@erased.invalid', $erased->email());
        self::assertSame('[erased]', $erased->displayName());
        self::assertSame(User::ERASED_PASSWORD_HASH, $erased->passwordHash());
        self::assertFalse(password_verify(IdentityFixtures::PASSWORD, $erased->passwordHash()));
        self::assertFalse($erased->hasTwoFactor());
        self::assertSame(0, $erased->recoveryCodesLeft());
        self::assertNull($erased->pendingEmailExpiresAt());
        self::assertNull($erased->photoVersion());
        self::assertFalse($erased->hasWebauthnUserHandle(''));
        self::assertGreaterThan($sessions, $erased->sessionVersion());
        self::assertGreaterThan($devices, $erased->trustedDeviceVersion());
        $membership = $this->em->find(Membership::class, $this->membershipOf($jana));
        self::assertInstanceOf(Membership::class, $membership);
        self::assertFalse($membership->isActive());
        self::assertTrue($this->em->find(Membership::class, $this->membershipOf($other))?->isActive());
        self::assertNotNull($this->em->find(ApiToken::class, $token->id())?->revokedAt());
        self::assertNull($this->em->find(ApiToken::class, $othersToken->id())?->revokedAt());
        foreach ([Passkey::class => $passkey->id(), ExternalIdentity::class => $identity->id(), AuthorizationCode::class => $code->id(), RefreshToken::class => $refresh->id(), SavedView::class => $private->id()] as $class => $id) {
            self::assertNull($this->em->find($class, $id), $class);
        }
        foreach ([Passkey::class => $othersPasskey->id(), ExternalIdentity::class => $othersIdentity->id(), AuthorizationCode::class => $othersCode->id(), RefreshToken::class => $othersRefresh->id(), SavedView::class => $shared->id()] as $class => $id) {
            self::assertNotNull($this->em->find($class, $id), $class);
        }
        self::assertNotNull($this->em->find(SavedView::class, $othersView->id()));
        self::assertEquals([[$kept->viewId(), $kept->userId()]], array_map(static fn (SavedViewUserState $state): array => [$state->viewId(), $state->userId()], $this->em->getRepository(SavedViewUserState::class)->findAll()));
        // The invitation the person sent is the firm's: it stays as it was.
        $invitation = $this->em->find(Invitation::class, $sent->id());
        self::assertInstanceOf(Invitation::class, $invitation);
        self::assertSame('newcomer@example.com', $invitation->email());
        self::assertTrue($invitation->isPending($this->clock->now()));
        $untouched = $this->em->find(User::class, $other->id());
        self::assertInstanceOf(User::class, $untouched);
        self::assertSame('other@example.com', $untouched->email());
        self::assertSame('other.new@example.com', $untouched->pendingEmail($this->clock->now()));
        self::assertFalse($untouched->isErased());

        // The photo goes only once the erasure is stored.
        self::assertFileExists($this->photoDir.'/'.$jana->id().'.jpg');
        foreach ($context->workAfterwards() as $work) {
            $work();
        }
        self::assertFileDoesNotExist($this->photoDir.'/'.$jana->id().'.jpg');
    }

    public function testEndsEverythingOfAnAccountFoundByItsAddressOnly(): void
    {
        $jana = $this->fixtures->user('jana@example.com');
        $this->fixtures->join($jana, Role::Member);
        $token = $this->token($jana);
        $passkey = $this->passkey($jana);
        $subject = new DataSubject(['01900000-0000-7000-8000-0000000000c1'], [], ['jana@example.com']);

        $outcome = $this->source->erase($subject, $this->source->find($subject), new ErasureContext('01900000-0000-7000-8000-000000000002', $this->clock->now()));
        $this->em->flush();
        $this->em->clear();

        self::assertSame(['user '.$jana->id().' erased'], $this->results($outcome));
        self::assertTrue($this->em->find(User::class, $jana->id())?->isErased());
        self::assertNotNull($this->em->find(ApiToken::class, $token->id())?->revokedAt());
        self::assertNull($this->em->find(Passkey::class, $passkey->id()));
        self::assertFalse($this->em->find(Membership::class, $this->membershipOf($jana))?->isActive());
    }

    public function testEndsEverythingThatSignsTheUserInWhenOnlyTheAccountWasFound(): void
    {
        $jana = $this->fixtures->user('jana@example.com');
        $token = $this->token($jana);
        $refresh = new RefreshToken($this->uniqueHash(), $token->id(), $this->clock->now());
        $this->em->persist($refresh);
        $identity = new ExternalIdentity($jana->id(), '01900000-0000-7000-8000-0000000000f1', 'https://login.example.com', 'subject-of-jana', null, 'jana@example.com', $this->clock->now());
        $this->em->persist($identity);
        $passkey = $this->passkey($jana);
        $code = $this->code($jana);
        $this->em->flush();

        $outcome = $this->source->erase(new DataSubject([], [$jana->id()]), new FoundRecords(new FoundRecord('user', $jana->id(), FoundBy::User)), new ErasureContext('01900000-0000-7000-8000-000000000002', $this->clock->now()));
        $this->em->flush();
        $this->em->clear();

        self::assertSame(['user '.$jana->id().' erased'], $this->results($outcome));
        self::assertEquals($this->clock->now(), $this->em->find(ApiToken::class, $token->id())?->revokedAt());
        foreach ([Passkey::class => $passkey->id(), ExternalIdentity::class => $identity->id(), AuthorizationCode::class => $code->id(), RefreshToken::class => $refresh->id()] as $class => $id) {
            self::assertNull($this->em->find($class, $id), $class);
        }
    }

    public function testRevokesATokenFoundWithoutItsAccount(): void
    {
        $jana = $this->fixtures->user('jana@example.com');
        $token = $this->token($jana);

        $outcome = $this->source->erase(new DataSubject([], [$jana->id()]), new FoundRecords(new FoundRecord('api_token', $token->id(), FoundBy::User)), new ErasureContext('01900000-0000-7000-8000-000000000002', $this->clock->now()));
        $this->em->flush();
        $this->em->clear();

        self::assertSame(['api_token '.$token->id().' erased'], $this->results($outcome));
        self::assertEquals($this->clock->now(), $this->em->find(ApiToken::class, $token->id())?->revokedAt());
        self::assertFalse($this->em->find(User::class, $jana->id())?->isErased());
    }

    public function testErasesTwoUsersWithoutBreakingTheUniqueAddress(): void
    {
        $jana = $this->fixtures->user('jana@example.com');
        $second = $this->fixtures->user('jana.work@example.com');
        $subject = new DataSubject([], [$jana->id(), $second->id()]);

        $this->source->erase($subject, $this->source->find($subject), new ErasureContext('01900000-0000-7000-8000-000000000002', $this->clock->now()));
        $this->em->flush();
        $this->em->clear();

        self::assertSame('erased-'.$second->id().'@erased.invalid', $this->em->find(User::class, $second->id())?->email());
        self::assertSame('erased-'.$jana->id().'@erased.invalid', $this->em->find(User::class, $jana->id())?->email());
    }

    public function testOnlyCancelsTheChangeOfAnotherAccountToThePersonsAddress(): void
    {
        $moving = $this->fixtures->user('old@example.com');
        $moving->requestEmailChange('jana@example.com', self::HASH, $this->clock->now()->modify('+1 day'));
        $this->em->flush();
        $subject = new DataSubject(['01900000-0000-7000-8000-0000000000c1'], [], ['jana@example.com']);

        $outcome = $this->source->erase($subject, $this->source->find($subject), new ErasureContext('01900000-0000-7000-8000-000000000002', $this->clock->now()));
        $this->em->flush();
        $this->em->clear();

        self::assertSame(['user '.$moving->id().' erased'], $this->results($outcome));
        $kept = $this->em->find(User::class, $moving->id());
        self::assertInstanceOf(User::class, $kept);
        self::assertFalse($kept->isErased());
        self::assertSame('old@example.com', $kept->email());
        self::assertNull($kept->pendingEmail($this->clock->now()));
    }

    public function testErasesAndRevokesTheInvitationsToThePerson(): void
    {
        $inviter = $this->fixtures->user('inviter@example.com');
        $party = new Party(PartyKind::Person, 'Alex Example', null, null, '');
        $this->em->persist($party);
        $guest = $this->fixtures->user('guest@example.com');
        $membership = new Membership($guest, Role::Guest, $party);
        $this->em->persist($membership);
        $this->em->flush();
        $byContact = $this->invitation('alex@example.com', $inviter->id(), $party);
        $byAddress = $this->invitation('Jana@Example.com', $inviter->id());
        $other = $this->invitation('someone@example.com', $inviter->id());
        $subject = new DataSubject([$party->id()], [], ['jana@example.com']);

        $outcome = $this->source->erase($subject, $this->source->find($subject), new ErasureContext('01900000-0000-7000-8000-000000000002', $this->clock->now()));
        $this->em->flush();
        $this->em->clear();

        self::assertEqualsCanonicalizing([
            'membership '.$membership->id().' erased',
            'invitation '.$byContact->id().' erased',
            'invitation '.$byAddress->id().' erased',
        ], $this->results($outcome));
        foreach ([$byContact, $byAddress] as $invitation) {
            $stored = $this->em->find(Invitation::class, $invitation->id());
            self::assertInstanceOf(Invitation::class, $stored);
            self::assertSame('[erased]', $stored->email());
            self::assertSame('[erased]', $stored->displayName());
            self::assertSame(InvitationState::Revoked, $stored->state($this->clock->now()));
        }
        self::assertSame('someone@example.com', $this->em->find(Invitation::class, $other->id())?->email());
        // The guest's account is not the request's: it keeps working.
        self::assertTrue($this->em->find(Membership::class, $membership->id())?->isActive());
        self::assertFalse($this->em->find(User::class, $guest->id())?->isErased());
    }

    public function testAPlanLeavesThePhotoAndARecordGoneSinceIsDeleted(): void
    {
        $jana = $this->fixtures->user('jana@example.com');
        mkdir($this->photoDir, 0o700, true);
        file_put_contents($this->photoDir.'/'.$jana->id().'.jpg', 'jpeg-bytes');
        $context = new ErasureContext('01900000-0000-7000-8000-000000000002', $this->clock->now());

        $outcome = $this->source->erase(new DataSubject([], [$jana->id()]), new FoundRecords(
            new FoundRecord('user', $jana->id(), FoundBy::User),
            new FoundRecord('passkey', '01900000-0000-7000-8000-0000000000e1', FoundBy::User),
        ), $context);

        self::assertSame(['user '.$jana->id().' erased', 'passkey 01900000-0000-7000-8000-0000000000e1 deleted'], $this->results($outcome));
        self::assertCount(1, $context->workAfterwards());
        self::assertFileExists($this->photoDir.'/'.$jana->id().'.jpg');
    }

    public function testAnErasedUserIsAFormerUserAndSignsNobodyIn(): void
    {
        $jana = $this->fixtures->user('jana@example.com');
        $this->fixtures->join($jana, Role::Member);
        $other = $this->fixtures->user('other@example.com');
        $subject = new DataSubject([], [$jana->id()]);
        $this->source->erase($subject, $this->source->find($subject), new ErasureContext('01900000-0000-7000-8000-000000000002', $this->clock->now()));
        $this->em->flush();
        $this->em->clear();
        $container = self::getContainer();
        $translator = $container->get(TranslatorInterface::class);
        self::assertSame('Former user', $translator->trans('people.former_user', [], null, 'en'));
        $former = $translator->trans('people.former_user');

        self::assertEquals([$jana->id() => $former, $other->id() => 'Example Company'], $container->get(UserRepository::class)->namesOf([$jana->id(), $other->id()]));
        $listed = array_values(array_filter($container->get(People::class)->all(), static fn (Person $person): bool => $person->userId === $jana->id()));
        self::assertCount(1, $listed);
        self::assertSame($former, $listed[0]->name);
        self::assertSame('', $listed[0]->email);
        self::assertFalse($listed[0]->active);
        $this->expectException(UserNotFoundException::class);
        $container->get(UserProvider::class)->loadUserByIdentifier(User::erasedEmail($jana->id()));
    }

    /**
     * @return list<string> each record as "kind id result"
     */
    private function results(ErasureOutcome $outcome): array
    {
        return array_map(static fn (RecordErasure $one): string => $one->record.' '.$one->id.' '.$one->result->value, $outcome->records);
    }

    private function token(User $user): ApiToken
    {
        $token = new ApiToken($user->id(), 'Laptop', [ApiScope::read()], $this->uniqueHash(), 'abcd', $this->clock->now(), $this->clock->now()->modify('+30 days'));
        $this->em->persist($token);
        $this->em->flush();

        return $token;
    }

    private function passkey(User $user, string $credential = 'credential'): Passkey
    {
        $passkey = new Passkey($user->id(), 'My phone', $credential, 'public-key-bytes', 0, ['internal'], '00000000-0000-0000-0000-000000000000', true, true, $this->clock->now());
        $this->em->persist($passkey);
        $this->em->flush();

        return $passkey;
    }

    private function code(User $user): AuthorizationCode
    {
        $client = new OAuthClient('https://client.example.com/'.bin2hex(random_bytes(4)), OAuthClientKind::Metadata, 'Example client', ['https://client.example.com/callback'], $this->clock->now());
        $this->em->persist($client);
        $code = new AuthorizationCode($this->uniqueHash(), $client->id(), $user->id(), 'https://client.example.com/callback', self::CHALLENGE, [ApiScope::read()], 'https://foresi.example.com/mcp', $this->clock->now());
        $this->em->persist($code);
        $this->em->flush();

        return $code;
    }

    private function invitation(string $email, string $invitedBy, ?Party $party = null): Invitation
    {
        $invitation = new Invitation($email, 'Jana Example', $party instanceof Party ? Role::Guest : Role::Member, $party, $invitedBy, 'en', $this->uniqueHash(), $this->clock->now());
        $this->em->persist($invitation);
        $this->em->flush();

        return $invitation;
    }

    private function uniqueHash(): string
    {
        return hash('sha256', random_bytes(16));
    }

    private function membershipOf(User $user): string
    {
        $membership = $this->em->getRepository(Membership::class)->findOneBy(['user' => $user->id()]);
        self::assertInstanceOf(Membership::class, $membership);

        return $membership->id();
    }
}
