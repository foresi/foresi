<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Application;

use Foresi\Privacy\Application\PrivacyRefused;
use Foresi\Privacy\Application\SelfService\OwnUserRequests;
use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Privacy\Domain\RequestKind;
use Foresi\Shared\Application\SystemMail;
use Foresi\Shared\Application\SystemMailer;
use Foresi\Shared\Application\SystemMailUnavailable;
use Foresi\Shared\Contract\RefusalKind;
use Foresi\Tests\Privacy\Support\PrivacyTestCase;
use Foresi\Tests\Shared\Infrastructure\Mail\RecordingSystemMailer;

/**
 * A person asks about their own data from their profile: the owners handle it
 * and hear of it by mail, and the person downloads only an export an owner has
 * shared with them.
 */
final class OwnUserRequestsTest extends PrivacyTestCase
{
    private RecordingSystemMailer $mailer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mailer = new RecordingSystemMailer();
        // A test of failing mail sets its own mailer, which can be set only before the first use.
        if (!str_starts_with($this->name(), 'testMail')) {
            self::getContainer()->set(SystemMailer::class, $this->mailer);
        }
    }

    public function testAMemberFilesACopyAndAnErasureOnceEachWhileOpen(): void
    {
        $this->signIn($this->member);

        $access = $this->own()->file('access');
        $erasure = $this->own()->file('erasure');

        self::assertSame([RequestKind::Access, RequestKind::Erasure], [$access->kind(), $erasure->kind()]);
        self::assertSame($this->member->user()->id(), $access->userId());
        self::assertNull($access->partyId(), 'A member represents no contact.');
        self::assertTrue($access->isFiledByPerson());
        self::assertNull($access->handledBy());
        $this->assertRefused('already_filed', RefusalKind::Conflict, fn (): PrivacyRequest => $this->own()->file('access'));
        $this->assertRefused('kind_unknown', RefusalKind::Invalid, fn (): PrivacyRequest => $this->own()->file('portability'));
        $this->assertRefused('kind_unknown', RefusalKind::Invalid, fn (): PrivacyRequest => $this->own()->file('rectification'));

        $access->close('Sent by post.', $this->owner->user()->id(), new \DateTimeImmutable('2026-12-16 09:00'));
        $this->em->flush();
        self::assertNotSame($access->id(), $this->own()->file('access')->id(), 'Once answered, the person may ask again.');
        self::assertCount(3, $this->own()->mine());
    }

    public function testEachPersonSeesOnlyTheirOwnRequests(): void
    {
        $recorded = $this->request('erasure', false, $this->guest->user()->id());
        $this->signIn($this->guest);
        $filed = $this->own()->file('access');
        self::assertSame($this->guest->party()?->id(), $filed->partyId(), 'A guest asks as the contact they represent too.');

        self::assertSame([$filed->id(), $recorded->id()], array_map(static fn (PrivacyRequest $request): string => $request->id(), $this->own()->mine()), 'Also what an owner recorded about them, the last first.');
        $this->signIn($this->member);
        self::assertSame([], $this->own()->mine());
    }

    public function testTheActiveOwnersAreToldByMailInTheirLanguage(): void
    {
        $this->owner->user()->changeLocale('cs');
        $this->em->flush();
        $this->signIn($this->member);

        $this->own()->file('erasure');

        self::assertSame(['owner@example.com'], array_map(static fn (SystemMail $mail): string => $mail->to, $this->mailer->sent));
        self::assertSame('cs', $this->mailer->sent[0]->locale);
        self::assertSame('Člověk požádal o výmaz svých údajů', $this->mailer->sent[0]->subject);
        self::assertMatchesRegularExpression('/15\.\s1\.\s2027/u', $this->mailer->sent[0]->text);
    }

    public function testMailNotConfiguredNeverFailsTheFiling(): void
    {
        self::getContainer()->set(SystemMailer::class, new RecordingSystemMailer(new SystemMailUnavailable()));
        $this->signIn($this->guest);

        self::assertTrue($this->own()->file('access')->isOpen(), 'Without a mailer the request still shows in Settings → Privacy.');
    }

    public function testMailThatFailsToSendNeverFailsTheFiling(): void
    {
        $mailer = new class implements SystemMailer {
            /** @var list<string> */
            public array $tries = [];

            public function send(SystemMail $mail): void
            {
                $this->tries[] = $mail->to;

                throw new \InvalidArgumentException('Not an address.');
            }

            public function isConfigured(): bool
            {
                return true;
            }
        };
        self::getContainer()->set(SystemMailer::class, $mailer);
        $this->signIn($this->guest);

        self::assertTrue($this->own()->file('access')->isOpen());
        self::assertSame(['owner@example.com'], $mailer->tries, 'Each owner is tried.');
    }

    private function own(): OwnUserRequests
    {
        return self::getContainer()->get(OwnUserRequests::class);
    }

    private function assertRefused(string $reason, RefusalKind $kind, callable $action, string $message = ''): void
    {
        try {
            $action();
            self::fail(\sprintf('Not refused for "%s". %s', $reason, $message));
        } catch (PrivacyRefused $refused) {
            self::assertSame($reason, $refused->reason(), $message);
            self::assertSame($kind, $refused->kind(), $message);
        }
    }
}
