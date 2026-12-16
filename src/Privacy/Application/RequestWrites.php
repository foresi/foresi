<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application;

use Foresi\Identity\Application\UserRepository;
use Foresi\Privacy\Application\Api\CloseRequestInput;
use Foresi\Privacy\Application\Api\ExtendRequestInput;
use Foresi\Privacy\Application\Api\RecordRequestInput;
use Foresi\Privacy\Application\Api\ShareExportInput;
use Foresi\Privacy\Application\Api\StartExportInput;
use Foresi\Privacy\Application\Export\ExportQueue;
use Foresi\Privacy\Application\Export\GenerateExport;
use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Privacy\Domain\RequestKind;
use Foresi\Privacy\Domain\RequestRuleBroken;
use Foresi\Shared\Contract\UnitOfWork;
use Psr\Clock\ClockInterface;

/**
 * An owner records the requests of people about their data, extends their
 * deadline, starts their export, shares it with the person and closes them (ADR 0058), on the screens and
 * over REST alike; over MCP only the export is started.
 */
final readonly class RequestWrites
{
    public const string DEFAULT_LOCALE = 'en';

    public function __construct(
        private PrivacyRequests $requests,
        private RequestReads $reads,
        private PrivacyAccess $access,
        private Subjects $subjects,
        private ExportQueue $queue,
        private UserRepository $users,
        private UnitOfWork $unit,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PrivacyRefused forbidden, kind_unknown, received_on_invalid, received_in_future, subject_required, party_unknown, party_not_a_person, user_unknown
     */
    public function record(RecordRequestInput $input): PrivacyRequest
    {
        $this->access->assertOwner();
        $kind = RequestKind::tryFrom($input->kind) ?? throw PrivacyRefused::invalid('kind_unknown', 'kind', \sprintf('A request is one of %s.', implode(', ', RequestKind::values())));
        $now = $this->now();
        $receivedOn = null === $input->receivedOn || '' === trim($input->receivedOn) ? $now : $this->day($input->receivedOn);
        [$partyId, $userId] = $this->subjects->checked($input->partyId, $input->userId);

        return $this->unit->run(function () use ($kind, $partyId, $userId, $receivedOn, $now): PrivacyRequest {
            $request = $this->rule(fn (): PrivacyRequest => new PrivacyRequest($kind, $partyId, $userId, $receivedOn, $this->access->userId(), $now));
            $this->requests->add($request);

            return $request;
        });
    }

    /**
     * @throws PrivacyRefused forbidden, not_found, closed, extension_months, extension_too_long, extension_reason_required
     */
    public function extend(ExtendRequestInput $input): PrivacyRequest
    {
        $request = $this->reads->request($input->requestId);

        return $this->unit->run(fn (): PrivacyRequest => $this->rule(static function () use ($request, $input): PrivacyRequest {
            $request->extend($input->months, $input->reason);

            return $request;
        }));
    }

    /**
     * @throws PrivacyRefused forbidden, not_found, closed
     */
    public function close(CloseRequestInput $input): PrivacyRequest
    {
        $request = $this->reads->request($input->requestId);

        return $this->unit->run(fn (): PrivacyRequest => $this->rule(function () use ($request, $input): PrivacyRequest {
            $request->close($input->note, $this->access->userId(), $this->now());

            return $request;
        }));
    }

    /**
     * Starts generating the export in the background, its README in the
     * language of the owner who asked.
     *
     * @throws PrivacyRefused forbidden, not_found, closed, export_generating
     */
    public function startExport(StartExportInput $input): PrivacyRequest
    {
        $request = $this->reads->request($input->requestId);
        $this->unit->run(fn (): PrivacyRequest => $this->rule(function () use ($request): PrivacyRequest {
            $request->startExport($this->now());

            return $request;
        }));
        $userId = $this->access->userId();
        $locale = null === $userId ? null : $this->users->findById($userId)?->locale();
        $this->queue->queue(new GenerateExport($request->id(), $locale ?? self::DEFAULT_LOCALE));

        return $request;
    }

    /**
     * Lets the person download the ready export from their profile, once the
     * owner has reviewed it (GDPR Art. 15(4)).
     *
     * @throws PrivacyRefused forbidden, not_found, export_not_ready, no_user
     */
    public function shareExport(ShareExportInput $input): PrivacyRequest
    {
        $request = $this->reads->request($input->requestId);
        $owner = $this->access->userId() ?? throw PrivacyRefused::forbidden();

        return $this->unit->run(fn (): PrivacyRequest => $this->rule(function () use ($request, $owner): PrivacyRequest {
            $request->shareExport($owner, $this->now());

            return $request;
        }));
    }

    /**
     * @template T
     *
     * @param \Closure(): T $change
     *
     * @return T
     */
    private function rule(\Closure $change): mixed
    {
        try {
            return $change();
        } catch (RequestRuleBroken $broken) {
            throw PrivacyRefused::of($broken);
        }
    }

    private function day(string $value): \DateTimeImmutable
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($value), new \DateTimeZone('UTC'));
        if (false === $day || $day->format('Y-m-d') !== trim($value)) {
            throw PrivacyRefused::invalid('received_on_invalid', 'receivedOn', 'The day it was received is a date, YYYY-MM-DD.');
        }

        return $day;
    }

    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now());
    }
}
