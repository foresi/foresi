<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Application;

use Foresi\Identity\Application\AcceptInvitation;
use Foresi\Identity\Application\InvitationRefused;
use Foresi\Identity\Application\Invitations;
use Foresi\Identity\Application\MembershipDirectory;
use Foresi\Identity\Application\People;
use Foresi\Identity\Application\Provider\AttemptPurpose;
use Foresi\Identity\Application\Provider\AuthorizationAttempt;
use Foresi\Identity\Application\Provider\ExternalIdentityChange;
use Foresi\Identity\Application\Provider\InvitationLink;
use Foresi\Identity\Application\Provider\ManageExternalIdentities;
use Foresi\Identity\Application\Provider\ProviderIdentity;
use Foresi\Identity\Application\Provider\ProviderRedirect;
use Foresi\Identity\Application\Provider\ProviderRefused;
use Foresi\Identity\Application\Provider\ProviderSignedIn;
use Foresi\Identity\Application\Provider\ProviderSignIn;
use Foresi\Identity\Domain\ExternalIdentity;
use Foresi\Identity\Domain\Invitation;
use Foresi\Identity\Domain\InvitationToken;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\SignInProvider;
use Foresi\Identity\Domain\SignInProviderKind;
use Foresi\Identity\Domain\User;
use Foresi\Shared\Application\TransactionalWork;
use Foresi\Shared\Domain\Id;
use Foresi\Tests\Identity\Support\FakeOpenIdProvider;
use Foresi\Tests\Identity\Support\InMemoryExternalIdentities;
use Foresi\Tests\Identity\Support\InMemorySignInProviders;
use Foresi\Tests\Identity\Support\InMemoryUsers;
use Foresi\Tests\Identity\Support\PlainSealer;
use Foresi\Tests\Identity\Support\ProviderTestKit;
use Foresi\Tests\Identity\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * A provider signs in only the person an account was linked to (ADR 0060):
 * by the issuer and subject it names, never by an e-mail address. An invited
 * person may accept with an account at a provider, which is then linked to the
 * new account; and the provider's multi-factor sign-in counts here only when
 * the owner trusts it and the ID token says it was used.
 */
final class ProviderSignInTest extends TestCase
{
    private const string REDIRECT = 'https://foresi.example.com/login/provider/callback';
    private const string ISSUER = 'https://accounts.google.com';

    private InMemorySignInProviders $providers;
    private InMemoryExternalIdentities $identities;
    private InMemoryUsers $users;
    private FakeOpenIdProvider $openId;
    private PlainSealer $sealer;
    private ProviderTestKit $kit;
    private MockClock $clock;
    private User $person;
    private User $other;
    private SignInProvider $google;
    private RecordingLogger $logger;
    private string $token;
    private Invitation $invitation;
    /** @var list<Membership> */
    private array $members = [];
    /** How many units of work ran. */
    private int $transactions = 0;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-15 09:00:00');
        $this->person = new User('person@example.com', 'hash', 'Example Person');
        $this->other = new User('other@example.com', 'hash', 'Other Person');
        $this->users = new InMemoryUsers($this->person, $this->other);
        $this->providers = new InMemorySignInProviders();
        $this->google = new SignInProvider('Google', SignInProviderKind::Google, self::ISSUER, self::ISSUER, 'client-1', 'sealed:secret-1', $this->clock->now());
        $this->providers->save($this->google);
        $this->identities = new InMemoryExternalIdentities();
        $this->openId = new FakeOpenIdProvider();
        $this->openId->identity = new ProviderIdentity(self::ISSUER, 'subject-1', null, 'person@gmail.example.com');
        $this->sealer = new PlainSealer();
        $this->kit = new ProviderTestKit();
        $this->logger = new RecordingLogger();
        $this->token = InvitationToken::generate();
        $this->invitation = new Invitation('new@example.com', 'New Person', Role::Member, null, Id::generate(), 'en', InvitationToken::hash($this->token), $this->clock->now());
    }

    public function testBeginningSendsThePersonToTheProvider(): void
    {
        $redirect = $this->service()->begin($this->google->id(), AttemptPurpose::SignIn, null, self::REDIRECT);

        self::assertSame($this->google->id(), $redirect->attempt->providerId);
        self::assertStringStartsWith(self::ISSUER.'/authorize?', $redirect->url);
        self::assertStringContainsString('state='.$redirect->attempt->state, $redirect->url);
        self::assertStringContainsString('redirect_uri='.rawurlencode(self::REDIRECT), $redirect->url);
    }

    public function testOnlyAProviderThatIsOnIsOffered(): void
    {
        $this->google->change('Google', 'client-1', false, false);

        self::assertSame(ProviderRefused::NOT_FOUND, $this->refused(fn (): ProviderRedirect => $this->service()->begin($this->google->id(), AttemptPurpose::SignIn, null, self::REDIRECT))->reason());
        self::assertSame(ProviderRefused::NOT_FOUND, $this->refused(fn (): ProviderRedirect => $this->service()->begin('nothing', AttemptPurpose::SignIn, null, self::REDIRECT))->reason());
    }

    public function testALinkedAccountSignsItsPersonIn(): void
    {
        $identity = $this->linked($this->person, 'subject-1');
        $attempt = $this->signInAttempt();
        $this->clock->modify('+2 minutes');

        $signedIn = $this->service()->signIn($attempt, ['code' => 'code-1', 'state' => $attempt->state], self::REDIRECT);

        self::assertSame($this->person, $signedIn->user);
        self::assertFalse($signedIn->multiFactor, 'The provider\'s multi-factor sign-in is not trusted by default.');
        self::assertEquals(new \DateTimeImmutable('2026-12-15 09:02:00'), $identity->lastUsedAt());
        self::assertSame([$identity->id(), $identity->id()], $this->identities->saved, 'The time of use is saved.');
        self::assertSame([], $this->logger->records);
        self::assertSame('secret-1', $this->openId->exchanges[0]['secret']);
        self::assertSame(self::REDIRECT, $this->openId->exchanges[0]['redirect']);
        self::assertSame('code-1', $this->openId->exchanges[0]['response']['code']);
    }

    public function testAnAccountLinkedToNoOneSignsNoOneIn(): void
    {
        $this->linked($this->person, 'subject-2');

        self::assertSame(ProviderRefused::NOT_LINKED, $this->signInRefused()->reason());
        self::assertSame(['notice A provider signed in an account that is linked to no one. {"provider":"'.$this->google->id().'"}'], $this->logger->records);
    }

    public function testTheSameEmailAddressSignsNoOneIn(): void
    {
        $this->openId->identity = new ProviderIdentity(self::ISSUER, 'subject-9', null, 'person@example.com');

        self::assertSame(ProviderRefused::NOT_LINKED, $this->signInRefused()->reason());
    }

    public function testAnAccountLinkedThroughAnotherProviderSignsNoOneIn(): void
    {
        $other = new SignInProvider('Other', SignInProviderKind::Oidc, 'https://id.example.com', 'https://id.example.com', 'client-1', 'sealed:secret-1', $this->clock->now());
        $this->providers->save($other);
        $this->identities->save(new ExternalIdentity($this->person->id(), $other->id(), self::ISSUER, 'subject-1', null, null, $this->clock->now()));

        self::assertSame(ProviderRefused::NOT_LINKED, $this->signInRefused()->reason());
    }

    public function testAMicrosoftAccountMustComeFromTheDirectoryItWasLinkedIn(): void
    {
        $this->identities->save(new ExternalIdentity($this->person->id(), $this->google->id(), self::ISSUER, 'subject-1', 'tenant-1', null, $this->clock->now()));
        $this->openId->identity = new ProviderIdentity(self::ISSUER, 'subject-1', 'tenant-2', null);

        self::assertSame(ProviderRefused::NOT_LINKED, $this->signInRefused()->reason());

        $this->openId->identity = new ProviderIdentity(self::ISSUER, 'subject-1', 'tenant-1', null);
        $attempt = $this->signInAttempt();
        self::assertSame($this->person, $this->service()->signIn($attempt, ['code' => 'code-1', 'state' => $attempt->state], self::REDIRECT)->user);
    }

    public function testAnAccountOfAPersonWhoIsGoneSignsNoOneIn(): void
    {
        $this->identities->save(new ExternalIdentity('gone', $this->google->id(), self::ISSUER, 'subject-1', null, null, $this->clock->now()));

        self::assertSame(ProviderRefused::NOT_LINKED, $this->signInRefused()->reason());
    }

    public function testTheAnswerMustBelongToTheAttempt(): void
    {
        $this->linked($this->person, 'subject-1');
        $attempt = $this->signInAttempt();

        self::assertSame(ProviderRefused::EXPIRED, $this->refused(fn (): ProviderSignedIn => $this->service()->signIn(null, ['code' => 'code-1', 'state' => $attempt->state], self::REDIRECT))->reason());
        self::assertSame(ProviderRefused::EXPIRED, $this->refused(fn (): ProviderSignedIn => $this->service()->signIn($attempt, ['code' => 'code-1', 'state' => 'other'], self::REDIRECT))->reason());
        self::assertSame(ProviderRefused::EXPIRED, $this->refused(fn (): ProviderSignedIn => $this->service()->signIn($attempt, ['code' => 'code-1'], self::REDIRECT))->reason());
        $link = AuthorizationAttempt::start($this->google->id(), AttemptPurpose::Link, $this->person->id(), $this->clock->now());
        self::assertSame(ProviderRefused::EXPIRED, $this->refused(fn (): ProviderSignedIn => $this->service()->signIn($link, ['code' => 'code-1', 'state' => $link->state], self::REDIRECT))->reason());
        $this->clock->modify('+11 minutes');
        self::assertSame(ProviderRefused::EXPIRED, $this->refused(fn (): ProviderSignedIn => $this->service()->signIn($attempt, ['code' => 'code-1', 'state' => $attempt->state], self::REDIRECT))->reason());
        self::assertSame([], $this->openId->exchanges);
    }

    public function testAProviderTurnedOffMeanwhileSignsNoOneIn(): void
    {
        $this->linked($this->person, 'subject-1');
        $attempt = $this->signInAttempt();
        $this->google->change('Google', 'client-1', false, false);

        self::assertSame(ProviderRefused::NOT_FOUND, $this->refused(fn (): ProviderSignedIn => $this->service()->signIn($attempt, ['code' => 'code-1', 'state' => $attempt->state], self::REDIRECT))->reason());
    }

    public function testTheProviderMayAnswerWithAnError(): void
    {
        $attempt = $this->signInAttempt();

        self::assertSame(ProviderRefused::CANCELLED, $this->refused(fn (): ProviderSignedIn => $this->service()->signIn($attempt, ['error' => 'access_denied', 'state' => $attempt->state], self::REDIRECT))->reason());
        self::assertSame(ProviderRefused::FAILED, $this->refused(fn (): ProviderSignedIn => $this->service()->signIn($attempt, ['error' => str_repeat('é', 70), 'state' => $attempt->state], self::REDIRECT))->reason());
        self::assertSame([], $this->openId->exchanges);
        self::assertSame([
            'notice A provider answered with an error. {"provider":"'.$this->google->id().'","error":"access_denied"}',
            'notice A provider answered with an error. {"provider":"'.$this->google->id().'","error":"'.str_repeat('\\u00e9', 64).'"}',
        ], $this->logger->records);
    }

    public function testAnAnswerThatDoesNotVerifySignsNoOneIn(): void
    {
        $this->openId->identity = null;

        self::assertSame(ProviderRefused::FAILED, $this->signInRefused()->reason());
        self::assertSame(['notice A provider\'s answer did not verify. {"provider":"'.$this->google->id().'","reason":"The ID token did not verify."}'], $this->logger->records);
    }

    public function testAnIdTokenOfAnotherIssuerSignsNoOneIn(): void
    {
        $this->identities->save(new ExternalIdentity($this->person->id(), $this->google->id(), 'https://id.example.com', 'subject-1', null, null, $this->clock->now()));
        $this->openId->identity = new ProviderIdentity('https://id.example.com', 'subject-1', null, null);

        self::assertSame(ProviderRefused::FAILED, $this->signInRefused()->reason());
    }

    public function testWithoutTheKeyTheSecretCannotBeOpened(): void
    {
        $this->linked($this->person, 'subject-1');
        $this->sealer->configured = false;

        self::assertSame(ProviderRefused::FAILED, $this->signInRefused()->reason());
        self::assertSame([], $this->openId->exchanges);
        self::assertSame(['error The client secret of a sign-in provider could not be opened. {"provider":"'.$this->google->id().'"}'], $this->logger->records);
    }

    public function testATrustedProviderThatUsedMultiFactorSignInCountsAsTheSecondFactor(): void
    {
        $this->linked($this->person, 'subject-1');
        $this->google->change('Google', 'client-1', true, true);

        foreach ([[['pwd', 'mfa'], true], [['otp'], true], [['hwk'], true], [['swk'], true], [['pwd'], false], [[], false], [['sms', 'pwd'], false]] as [$methods, $multiFactor]) {
            $this->openId->identity = new ProviderIdentity(self::ISSUER, 'subject-1', null, null, null, $methods);
            $attempt = $this->signInAttempt();

            self::assertSame($multiFactor, $this->service()->signIn($attempt, ['code' => 'code-1', 'state' => $attempt->state], self::REDIRECT)->multiFactor, implode(' ', $methods));
        }
    }

    public function testAnUntrustedProviderNeverCountsAsTheSecondFactor(): void
    {
        $this->linked($this->person, 'subject-1');
        $this->openId->identity = new ProviderIdentity(self::ISSUER, 'subject-1', null, null, null, ['pwd', 'mfa']);
        $attempt = $this->signInAttempt();

        self::assertFalse($this->service()->signIn($attempt, ['code' => 'code-1', 'state' => $attempt->state], self::REDIRECT)->multiFactor);
    }

    public function testAnInvitedPersonIsSentToTheProviderWhileTheInvitationIsOpen(): void
    {
        $redirect = $this->service()->begin($this->google->id(), AttemptPurpose::Invitation, null, self::REDIRECT, $this->token);

        self::assertSame(AttemptPurpose::Invitation, $redirect->attempt->purpose);
        self::assertSame($this->token, $redirect->attempt->invitationToken);

        $this->invitation->revoke($this->clock->now());
        self::assertSame('not_pending', $this->invitationRefused(fn (): ProviderRedirect => $this->service()->begin($this->google->id(), AttemptPurpose::Invitation, null, self::REDIRECT, $this->token))->reason);
    }

    public function testTheProviderVouchesForAnInvitedPerson(): void
    {
        $this->openId->identity = new ProviderIdentity(self::ISSUER, 'subject-5', 'tenant-1', 'new@gmail.example.com', 'New Person at Google', ['pwd']);
        $attempt = $this->invitationAttempt();
        $this->clock->modify('+1 minute');

        $link = $this->service()->invitation($attempt, ['code' => 'code-1', 'state' => $attempt->state], self::REDIRECT);

        self::assertSame($this->token, $link->invitationToken);
        self::assertSame($this->google->id(), $link->providerId);
        self::assertSame('Google', $link->providerName);
        self::assertSame('subject-5', $link->identity->subject);
        self::assertSame('New Person at Google', $link->identity->name);
        self::assertEquals(new \DateTimeImmutable('2026-12-15 09:01:00'), $link->verifiedAt);
        self::assertSame(0, $this->identities->count(), 'Nothing is linked until the person has a password.');
        self::assertNull($this->users->findByEmail('new@example.com'));
    }

    public function testAnInvitationTakesAnAccountLinkedToNoOne(): void
    {
        $this->linked($this->person, 'subject-1');
        $attempt = $this->invitationAttempt();

        self::assertSame(ProviderRefused::LINKED_ELSEWHERE, $this->refused(fn (): InvitationLink => $this->service()->invitation($attempt, ['code' => 'code-1', 'state' => $attempt->state], self::REDIRECT))->reason());
    }

    public function testAnInvitationThatCannotBeAcceptedTakesNoAccount(): void
    {
        $attempt = $this->invitationAttempt();
        $this->users->save(new User('new@example.com', 'hash', 'New Person'));
        self::assertSame('user_exists', $this->invitationRefused(fn (): InvitationLink => $this->service()->invitation($attempt, ['code' => 'code-1', 'state' => $attempt->state], self::REDIRECT))->reason);

        $unknown = AuthorizationAttempt::start($this->google->id(), AttemptPurpose::Invitation, null, $this->clock->now(), 'unknown-token');
        self::assertSame('unknown', $this->invitationRefused(fn (): InvitationLink => $this->service()->invitation($unknown, ['code' => 'code-1', 'state' => $unknown->state], self::REDIRECT))->reason);

        $signIn = $this->signInAttempt();
        self::assertSame(ProviderRefused::EXPIRED, $this->refused(fn (): InvitationLink => $this->service()->invitation($signIn, ['code' => 'code-1', 'state' => $signIn->state], self::REDIRECT))->reason());
    }

    public function testAcceptingWithAProviderMakesTheAccountAndLinksIt(): void
    {
        $link = $this->invitationLink(new ProviderIdentity(self::ISSUER, 'subject-5', 'tenant-1', 'new@gmail.example.com', 'New Person at Google', ['pwd', 'mfa']));
        $this->clock->modify('+3 minutes');

        $signedIn = $this->service()->acceptInvitation($link, 'New Person', 'new-hash');

        self::assertSame('new@example.com', $signedIn->user->email(), 'The account has the invited address, not the provider\'s.');
        self::assertSame('New Person', $signedIn->user->displayName());
        self::assertSame('new-hash', $signedIn->user->passwordHash());
        self::assertSame($signedIn->user, $this->users->findByEmail('new@example.com'));
        self::assertCount(1, $this->members);
        self::assertSame(1, $this->transactions);
        $identity = $this->identities->of($signedIn->user->id())[0];
        self::assertSame($this->google->id(), $identity->providerId());
        self::assertSame(self::ISSUER, $identity->issuer());
        self::assertSame('subject-5', $identity->subject());
        self::assertSame('tenant-1', $identity->tenantId());
        self::assertSame('new@gmail.example.com', $identity->emailAtLink());
        self::assertEquals(new \DateTimeImmutable('2026-12-15 09:03:00'), $identity->lastUsedAt());
        self::assertFalse($signedIn->multiFactor, 'Not trusted, so not a second factor.');
        self::assertSame([], $this->kit->notices, 'The invitation is the notice.');
    }

    public function testAcceptingWithATrustedProviderThatUsedMultiFactorSignInCountsAsTheSecondFactor(): void
    {
        $this->google->change('Google', 'client-1', true, true);

        self::assertTrue($this->service()->acceptInvitation($this->invitationLink(new ProviderIdentity(self::ISSUER, 'subject-5', null, null, null, ['mfa'])), 'New Person', 'hash')->multiFactor);
    }

    public function testAcceptingWithAProviderIsRefusedWhenTheAnswerIsStale(): void
    {
        $link = $this->invitationLink(new ProviderIdentity(self::ISSUER, 'subject-5', null, null));

        $this->clock->modify('+11 minutes');
        self::assertSame(ProviderRefused::EXPIRED, $this->refused(fn (): ProviderSignedIn => $this->service()->acceptInvitation($link, 'New Person', 'hash'))->reason());
        $this->clock->modify('-11 minutes');

        $this->google->change('Google', 'client-1', false, false);
        self::assertSame(ProviderRefused::NOT_FOUND, $this->refused(fn (): ProviderSignedIn => $this->service()->acceptInvitation($link, 'New Person', 'hash'))->reason());
        $this->google->change('Google', 'client-1', true, false);

        $elsewhere = $this->invitationLink(new ProviderIdentity('https://id.example.com', 'subject-5', null, null));
        self::assertSame(ProviderRefused::NOT_FOUND, $this->refused(fn (): ProviderSignedIn => $this->service()->acceptInvitation($elsewhere, 'New Person', 'hash'))->reason());

        $this->linked($this->person, 'subject-5');
        self::assertSame(ProviderRefused::LINKED_ELSEWHERE, $this->refused(fn (): ProviderSignedIn => $this->service()->acceptInvitation($link, 'New Person', 'hash'))->reason());
        self::assertNull($this->users->findByEmail('new@example.com'));
        self::assertSame([], $this->members);
        self::assertSame(1, $this->transactions, 'Only the last one got as far as the unit of work.');
    }

    public function testAPersonLinksAnAccount(): void
    {
        $attempt = $this->linkAttempt($this->person);

        $identity = $this->service()->link($attempt, ['code' => 'code-1', 'state' => $attempt->state], self::REDIRECT, $this->person->id());

        self::assertSame($this->person->id(), $identity->userId());
        self::assertSame($this->google->id(), $identity->providerId());
        self::assertSame(self::ISSUER, $identity->issuer());
        self::assertSame('subject-1', $identity->subject());
        self::assertSame('person@gmail.example.com', $identity->emailAtLink());
        self::assertSame([$identity], $this->identities->of($this->person->id()));
        self::assertCount(1, $this->kit->notices);
        self::assertSame(ExternalIdentityChange::Linked, $this->kit->notices[0]['change']);
        self::assertSame('person@example.com', $this->kit->notices[0]['user']);
        self::assertSame('Google', $this->kit->notices[0]['provider']);
        self::assertSame('person@gmail.example.com', $this->kit->notices[0]['account']);
    }

    public function testALinkIsMadeOnlyByThePersonWhoBeganIt(): void
    {
        $attempt = $this->linkAttempt($this->person);

        self::assertSame(ProviderRefused::EXPIRED, $this->refused(fn (): ExternalIdentity => $this->service()->link($attempt, ['code' => 'code-1', 'state' => $attempt->state], self::REDIRECT, $this->other->id()))->reason());
        $signIn = $this->signInAttempt();
        self::assertSame(ProviderRefused::EXPIRED, $this->refused(fn (): ExternalIdentity => $this->service()->link($signIn, ['code' => 'code-1', 'state' => $signIn->state], self::REDIRECT, $this->person->id()))->reason());
        self::assertSame(0, $this->identities->count());
    }

    public function testAnAccountIsLinkedToOnePerson(): void
    {
        $this->linked($this->other, 'subject-1');
        $attempt = $this->linkAttempt($this->person);

        self::assertSame(ProviderRefused::LINKED_ELSEWHERE, $this->refused(fn (): ExternalIdentity => $this->service()->link($attempt, ['code' => 'code-1', 'state' => $attempt->state], self::REDIRECT, $this->person->id()))->reason());

        $attempt = $this->linkAttempt($this->other);
        self::assertSame(ProviderRefused::ALREADY_LINKED, $this->refused(fn (): ExternalIdentity => $this->service()->link($attempt, ['code' => 'code-1', 'state' => $attempt->state], self::REDIRECT, $this->other->id()))->reason());
        self::assertSame([], $this->kit->notices);
    }

    public function testAPersonLinksOneAccountPerProvider(): void
    {
        $this->linked($this->person, 'subject-2');
        $attempt = $this->linkAttempt($this->person);

        self::assertSame(ProviderRefused::ALREADY_LINKED, $this->refused(fn (): ExternalIdentity => $this->service()->link($attempt, ['code' => 'code-1', 'state' => $attempt->state], self::REDIRECT, $this->person->id()))->reason());
    }

    public function testAPersonWhoIsGoneLinksNothing(): void
    {
        $attempt = AuthorizationAttempt::start($this->google->id(), AttemptPurpose::Link, 'gone', $this->clock->now());

        self::assertSame(ProviderRefused::NOT_FOUND, $this->refused(fn (): ExternalIdentity => $this->service()->link($attempt, ['code' => 'code-1', 'state' => $attempt->state], self::REDIRECT, 'gone'))->reason());
    }

    public function testAPersonUnlinksTheirAccount(): void
    {
        $identity = $this->linked($this->person, 'subject-1', 'person@gmail.example.com');
        $this->linked($this->other, 'subject-2');
        $manage = new ManageExternalIdentities($this->identities, $this->providers, $this->users, $this->kit, $this->clock);

        self::assertSame([$identity], $manage->of($this->person->id()));
        self::assertSame('Google', $manage->providerName($identity));
        self::assertSame(ProviderRefused::NOT_FOUND, $this->refused(fn (): ExternalIdentity => $manage->unlink($this->other->id(), $identity->id()))->reason());
        $gone = new ExternalIdentity('gone', $this->google->id(), self::ISSUER, 'subject-9', null, null, $this->clock->now());
        $this->identities->save($gone);
        self::assertSame(ProviderRefused::NOT_FOUND, $this->refused(fn (): ExternalIdentity => $manage->unlink('gone', $gone->id()))->reason());
        $this->identities->remove($gone);

        self::assertSame($identity, $manage->unlink($this->person->id(), $identity->id()));

        self::assertSame([], $manage->of($this->person->id()));
        self::assertSame(1, $this->identities->count());
        self::assertSame(ExternalIdentityChange::Unlinked, $this->kit->notices[0]['change']);
        self::assertSame('person@gmail.example.com', $this->kit->notices[0]['account']);
        self::assertSame('Google', $this->kit->notices[0]['provider']);

        $this->providers->remove($this->google);
        $left = $this->identities->of($this->other->id())[0];
        self::assertSame(self::ISSUER, $manage->providerName($left));
    }

    private function linked(User $user, string $subject, ?string $email = null): ExternalIdentity
    {
        $identity = new ExternalIdentity($user->id(), $this->google->id(), self::ISSUER, $subject, null, $email, $this->clock->now());
        $this->identities->save($identity);

        return $identity;
    }

    private function invitationAttempt(): AuthorizationAttempt
    {
        return AuthorizationAttempt::start($this->google->id(), AttemptPurpose::Invitation, null, $this->clock->now(), $this->token);
    }

    private function invitationLink(ProviderIdentity $identity): InvitationLink
    {
        return new InvitationLink($this->token, $this->google->id(), 'Google', $identity, $this->clock->now());
    }

    private function signInAttempt(): AuthorizationAttempt
    {
        return AuthorizationAttempt::start($this->google->id(), AttemptPurpose::SignIn, null, $this->clock->now());
    }

    private function linkAttempt(User $user): AuthorizationAttempt
    {
        return AuthorizationAttempt::start($this->google->id(), AttemptPurpose::Link, $user->id(), $this->clock->now());
    }

    private function signInRefused(): ProviderRefused
    {
        $attempt = $this->signInAttempt();

        return $this->refused(fn (): ProviderSignedIn => $this->service()->signIn($attempt, ['code' => 'code-1', 'state' => $attempt->state], self::REDIRECT));
    }

    private function service(): ProviderSignIn
    {
        $invitations = self::createStub(Invitations::class);
        $invitations->method('byTokenHash')->willReturnCallback(fn (string $hash): ?Invitation => InvitationToken::hash($this->token) === $hash ? $this->invitation : null);
        $people = self::createStub(People::class);
        $people->method('add')->willReturnCallback(function (Membership $membership): void {
            $this->members[] = $membership;
        });
        $transaction = new readonly class(fn (): int => ++$this->transactions) implements TransactionalWork {
            public function __construct(private \Closure $counted)
            {
            }

            public function run(callable $work): mixed
            {
                ($this->counted)();

                return $work();
            }
        };
        $accepting = new AcceptInvitation($invitations, $people, $this->users, self::createStub(MembershipDirectory::class), $this->clock);

        return new ProviderSignIn($this->providers, $this->identities, $this->users, $this->openId, $this->kit, $accepting, $transaction, $this->sealer, $this->clock, $this->logger);
    }

    /**
     * @phpstan-impure
     */
    private function invitationRefused(\Closure $attempt): InvitationRefused
    {
        try {
            $attempt();
        } catch (InvitationRefused $refused) {
            return $refused;
        }
        self::fail('Nothing was refused.');
    }

    /**
     * @phpstan-impure
     */
    private function refused(\Closure $attempt): ProviderRefused
    {
        try {
            $attempt();
        } catch (ProviderRefused $refused) {
            return $refused;
        }
        self::fail('Nothing was refused.');
    }
}
