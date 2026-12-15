<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Application;

use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyKind;
use Foresi\Party\Domain\RegistrationNumber;
use Foresi\Privacy\Application\Api\CloseRequestInput;
use Foresi\Privacy\Application\Api\ExtendRequestInput;
use Foresi\Privacy\Application\Api\RecordRequestInput;
use Foresi\Privacy\Application\Api\StartExportInput;
use Foresi\Privacy\Application\Export\GenerateExport;
use Foresi\Privacy\Application\PrivacyRefused;
use Foresi\Privacy\Domain\ExportState;
use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Privacy\Domain\RequestKind;
use Foresi\Privacy\Domain\RequestState;
use Foresi\Shared\Contract\RefusalKind;
use Foresi\Tests\Privacy\Support\PrivacyTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The owners record, extend, close and export the requests of people about
 * their data; nobody else does.
 */
final class RequestWritesTest extends PrivacyTestCase
{
    public function testAnOwnerRecordsARequestReceivedTodayUnlessTheySayOtherwise(): void
    {
        $today = $this->request();
        $earlier = $this->request('portability', true, null, '2026-11-30');

        self::assertSame(RequestKind::Access, $today->kind());
        self::assertSame('2026-12-15', $today->receivedOn()->format('Y-m-d'));
        self::assertSame('2027-01-15', $today->dueOn()->format('Y-m-d'));
        self::assertSame($this->owner->user()->id(), $today->handledBy());
        self::assertSame('2026-11-30', $earlier->receivedOn()->format('Y-m-d'));
        self::assertSame('2026-12-30', $earlier->dueOn()->format('Y-m-d'));
        self::assertSame([$earlier->id(), $today->id()], array_map(static fn (\Foresi\Privacy\Application\RequestView $view): string => $view->request->id(), $this->reads()->list()));
    }

    public function testAGuestBringsTheContactTheyRepresent(): void
    {
        $guest = $this->guest->user()->id();
        $request = $this->writes()->record(new RecordRequestInput('erasure', null, $guest));

        self::assertSame($guest, $request->userId());
        self::assertSame($this->guest->party()?->id(), $request->partyId());
        $member = $this->writes()->record(new RecordRequestInput('access', null, $this->member->user()->id()));
        self::assertNull($member->partyId(), 'A member represents no contact.');
        self::assertSame('Morgan Member', $this->reads()->one($member->id())->subjectName);
        self::assertSame('Alex Guest', $this->reads()->one($request->id())->subjectName);
    }

    public function testARequestIsRefusedWhenItsPartsAreWrong(): void
    {
        $company = new Party(PartyKind::Company, 'Example Company', new RegistrationNumber('CZ', '87654321'), null, '');
        $this->em->persist($company);
        $this->em->flush();

        $this->assertRefused('kind_unknown', 'kind', fn (): \Foresi\Privacy\Domain\PrivacyRequest => $this->writes()->record(new RecordRequestInput('rectification', $this->jana->id())));
        $this->assertRefused('subject_required', 'partyId', fn (): \Foresi\Privacy\Domain\PrivacyRequest => $this->writes()->record(new RecordRequestInput('access', ' ', '')));
        $this->assertRefused('party_unknown', 'partyId', fn (): \Foresi\Privacy\Domain\PrivacyRequest => $this->writes()->record(new RecordRequestInput('access', '0193a000-0000-7000-8000-000000000999')));
        $this->assertRefused('party_unknown', 'partyId', fn (): \Foresi\Privacy\Domain\PrivacyRequest => $this->writes()->record(new RecordRequestInput('access', 'not-an-id')));
        $this->assertRefused('party_not_a_person', 'partyId', fn (): \Foresi\Privacy\Domain\PrivacyRequest => $this->writes()->record(new RecordRequestInput('access', $company->id())));
        $this->assertRefused('user_unknown', 'userId', fn (): \Foresi\Privacy\Domain\PrivacyRequest => $this->writes()->record(new RecordRequestInput('access', null, '0193a000-0000-7000-8000-000000000999')));
        $this->assertRefused('received_on_invalid', 'receivedOn', fn (): \Foresi\Privacy\Domain\PrivacyRequest => $this->writes()->record(new RecordRequestInput('access', $this->jana->id(), null, '15. 12. 2026')));
        $this->assertRefused('received_on_invalid', 'receivedOn', fn (): \Foresi\Privacy\Domain\PrivacyRequest => $this->writes()->record(new RecordRequestInput('access', $this->jana->id(), null, '2026-02-30')));
        $this->assertRefused('received_in_future', 'receivedOn', fn (): \Foresi\Privacy\Domain\PrivacyRequest => $this->writes()->record(new RecordRequestInput('access', $this->jana->id(), null, '2026-12-16')));
        self::assertSame([], $this->em->getRepository(PrivacyRequest::class)->findAll());
    }

    public function testOnlyAnOwnerHandlesTheRequests(): void
    {
        $request = $this->request();
        foreach ([$this->member, $this->guest] as $membership) {
            $this->signIn($membership);
            $this->assertRefused('forbidden', null, fn (): \Foresi\Privacy\Domain\PrivacyRequest => $this->request(), RefusalKind::Forbidden);
            $this->assertRefused('forbidden', null, fn (): array => $this->reads()->list(), RefusalKind::Forbidden);
            $this->assertRefused('forbidden', null, fn (): \Foresi\Privacy\Application\RequestView => $this->reads()->one($request->id()), RefusalKind::Forbidden);
            $this->assertRefused('forbidden', null, fn (): \Foresi\Privacy\Domain\PrivacyRequest => $this->writes()->close(new CloseRequestInput($request->id())), RefusalKind::Forbidden);
            $this->assertRefused('forbidden', null, fn (): \Foresi\Privacy\Domain\PrivacyRequest => $this->writes()->startExport(new StartExportInput($request->id())), RefusalKind::Forbidden);
        }
    }

    public function testAnOwnerExtendsAndClosesARequest(): void
    {
        $request = $this->request('erasure', true, null, '2026-11-30');

        $this->assertRefused('extension_reason_required', 'reason', fn (): \Foresi\Privacy\Domain\PrivacyRequest => $this->writes()->extend(new ExtendRequestInput($request->id(), 1, '')));
        $this->assertRefused('extension_too_long', 'months', fn (): \Foresi\Privacy\Domain\PrivacyRequest => $this->writes()->extend(new ExtendRequestInput($request->id(), 3, 'Many records.')));
        $this->writes()->extend(new ExtendRequestInput($request->id(), 2, 'Many records.'));
        $this->clock->modify('+1 day');
        $this->writes()->close(new CloseRequestInput($request->id(), 'Erased on 16 December.'));
        $this->em->clear();

        $view = $this->reads()->one($request->id());
        self::assertSame('2027-02-28', $view->request->dueOn()->format('Y-m-d'));
        self::assertSame(RequestState::Closed, $view->request->state());
        self::assertSame('2026-12-16', $view->request->closedAt()?->format('Y-m-d'));
        self::assertSame('Olivia Owner', $view->handlerName);
        $this->assertRefused('closed', null, fn (): \Foresi\Privacy\Domain\PrivacyRequest => $this->writes()->extend(new ExtendRequestInput($request->id(), 1, 'Late.')), RefusalKind::Conflict);
        $this->assertRefused('closed', null, fn (): \Foresi\Privacy\Domain\PrivacyRequest => $this->writes()->startExport(new StartExportInput($request->id())), RefusalKind::Conflict);
        $this->assertRefused('not_found', null, fn (): \Foresi\Privacy\Domain\PrivacyRequest => $this->writes()->close(new CloseRequestInput('0193a000-0000-7000-8000-000000000999')), RefusalKind::NotFound);
        $this->assertRefused('not_found', null, fn (): \Foresi\Privacy\Application\RequestView => $this->reads()->one('nope'), RefusalKind::NotFound);
        self::assertSame([], $this->reads()->list(RequestState::Open));
        self::assertCount(1, $this->reads()->list(RequestState::Closed));
    }

    public function testAnExportIsQueuedInTheLanguageOfTheOwner(): void
    {
        $request = $this->request();
        $this->owner->user()->changeLocale('cs');
        $this->em->flush();

        $this->writes()->startExport(new StartExportInput($request->id()));

        self::assertSame(ExportState::Generating, $request->exportState());
        $queued = $this->queued();
        self::assertCount(1, $queued);
        self::assertSame($request->id(), $queued[0]->requestId);
        self::assertSame('cs', $queued[0]->locale);
        $this->assertRefused('export_generating', null, fn (): \Foresi\Privacy\Domain\PrivacyRequest => $this->writes()->startExport(new StartExportInput($request->id())), RefusalKind::Conflict);
        self::assertCount(1, $this->queued());
    }

    public function testTheListPutsTheDueFirstAndMarksTheOverdue(): void
    {
        $late = $this->request('access', true, null, '2026-11-01');
        $fresh = $this->request();

        $views = $this->reads()->list(RequestState::Open);

        self::assertSame([$late->id(), $fresh->id()], array_map(static fn (\Foresi\Privacy\Application\RequestView $view): string => $view->request->id(), $views));
        self::assertTrue($views[0]->overdue);
        self::assertFalse($views[1]->overdue);
        self::assertSame('Jana Example', $views[0]->subjectName);
        self::assertNull($views[0]->found, 'The list does not ask the sources.');
    }

    /**
     * @return list<GenerateExport>
     */
    private function queued(): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return array_values(array_filter(array_map(static fn (\Symfony\Component\Messenger\Envelope $envelope): object => $envelope->getMessage(), [...$transport->getSent()]), static fn (object $message): bool => $message instanceof GenerateExport));
    }

    private function assertRefused(string $reason, ?string $field, callable $action, RefusalKind $kind = RefusalKind::Invalid): void
    {
        try {
            $action();
            self::fail(sprintf('Not refused for "%s".', $reason));
        } catch (PrivacyRefused $refused) {
            self::assertSame($reason, $refused->reason());
            self::assertSame($field, $refused->field());
            self::assertSame($kind, $refused->kind());
        }
    }
}
