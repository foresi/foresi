<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\SelfService;

use Foresi\Privacy\Application\PrivacyAccess;
use Foresi\Privacy\Application\PrivacyRefused;
use Foresi\Privacy\Application\PrivacyRequests;
use Foresi\Privacy\Application\Subjects;
use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Privacy\Domain\RequestKind;
use Foresi\Privacy\Domain\RequestRuleBroken;
use Foresi\Shared\Contract\UnitOfWork;
use Psr\Clock\ClockInterface;

/**
 * A signed-in person, staff or guest, asks the firm about their own data from
 * their profile (ADR 0065): for a copy of it or for its erasure. The owners
 * handle what they file as any other request; the person sees each request's
 * state and downloads an export once an owner has shared it.
 */
final readonly class OwnUserRequests
{
    /** What a person files themselves: a copy of their data, or its erasure. */
    public const array KINDS = [RequestKind::Access, RequestKind::Erasure];

    public function __construct(
        private PrivacyRequests $requests,
        private PrivacyAccess $access,
        private Subjects $subjects,
        private RequestFiledNotice $notice,
        private UnitOfWork $unit,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<PrivacyRequest> the requests about the signed-in person, the last received first
     *
     * @throws PrivacyRefused forbidden
     */
    public function mine(): array
    {
        return $this->requests->ofUser($this->me());
    }

    /**
     * Files a request received today, unless the person has one of this kind still open.
     *
     * @throws PrivacyRefused forbidden, kind_unknown, already_filed
     */
    public function file(string $kind): PrivacyRequest
    {
        $userId = $this->me();
        $kind = RequestKind::tryFrom($kind);
        if (!\in_array($kind, self::KINDS, true)) {
            throw PrivacyRefused::invalid('kind_unknown', 'kind', 'A person asks for a copy of their data (access) or for its erasure (erasure).');
        }
        foreach ($this->requests->ofUser($userId) as $request) {
            if ($request->isOpen() && $kind === $request->kind()) {
                throw PrivacyRefused::of(new RequestRuleBroken('already_filed', null, 'A request of this kind is open already: the firm answers it by its due day.'));
            }
        }
        [$partyId] = $this->subjects->checked(null, $userId);
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $request = $this->unit->run(function () use ($kind, $partyId, $userId, $now): PrivacyRequest {
            $request = PrivacyRequest::filedBy($kind, $partyId, $userId, $now);
            $this->requests->add($request);

            return $request;
        });
        $this->notice->filed($request);

        return $request;
    }

    /**
     * The request of the signed-in person whose export is shared with them.
     *
     * @throws PrivacyRefused forbidden, not_found
     */
    public function shared(string $requestId): PrivacyRequest
    {
        $request = $this->requests->get($requestId);
        if (!$request instanceof PrivacyRequest || $request->userId() !== $this->me() || !$request->isExportShared()) {
            throw PrivacyRefused::notFound();
        }

        return $request;
    }

    private function me(): string
    {
        return $this->access->userId() ?? throw PrivacyRefused::forbidden();
    }
}
