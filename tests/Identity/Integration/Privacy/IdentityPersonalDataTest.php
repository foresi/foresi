<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Identity\Domain\ApiScope;
use Foresi\Identity\Domain\ApiToken;
use Foresi\Identity\Domain\Invitation;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\OAuth\AuthorizationCode;
use Foresi\Identity\Domain\OAuth\OAuthClient;
use Foresi\Identity\Domain\OAuth\OAuthClientKind;
use Foresi\Identity\Domain\OAuth\RefreshToken;
use Foresi\Identity\Domain\Passkey;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\User;
use Foresi\Identity\Infrastructure\Photo\FilesystemUserPhotos;
use Foresi\Identity\Integration\Privacy\IdentityPersonalData;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyKind;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Domain\View\Placement;
use Foresi\Shared\Domain\View\SavedView;
use Foresi\Shared\Domain\View\SavedViewUserState;
use Foresi\Shared\Domain\View\Visibility;
use Foresi\Tests\Identity\Support\IdentityFixtures;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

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
        $this->source = new IdentityPersonalData($this->em, $container->get(RecordValues::class), new FilesystemUserPhotos($this->photoDir));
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

    public function testErasureComesLater(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Erasure of personal data comes in a later release.');

        $this->source->erase(new DataSubject([], ['019a0000-0000-7000-8000-000000000999']), new FoundRecords(), new ErasureContext('request', $this->clock->now()));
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
