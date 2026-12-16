<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application;

use Foresi\Identity\Application\UserRepository;
use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Privacy\Domain\RequestState;
use Foresi\Shared\Domain\Id;
use Psr\Clock\ClockInterface;

/**
 * The requests of people about their data, for the owners.
 */
final readonly class RequestReads
{
    public function __construct(
        private PrivacyRequests $requests,
        private PrivacyAccess $access,
        private Subjects $subjects,
        private Sources $sources,
        private UserRepository $users,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<RequestView> the open ones by due day, or the closed ones the last closed first; all when null
     *
     * @throws PrivacyRefused forbidden
     */
    public function list(?RequestState $state = null): array
    {
        $this->access->assertOwner();

        return $this->views($this->requests->list($state), false);
    }

    /**
     * @param bool $found whether to ask every module what it keeps about the person
     *
     * @throws PrivacyRefused forbidden, not_found
     */
    public function one(string $id, bool $found = false): RequestView
    {
        return $this->views([$this->request($id)], $found)[0];
    }

    /**
     * @throws PrivacyRefused forbidden, not_found
     */
    public function request(string $id): PrivacyRequest
    {
        $this->access->assertOwner();

        return (Id::isValid($id) ? $this->requests->get($id) : null) ?? throw PrivacyRefused::notFound();
    }

    /**
     * @param list<PrivacyRequest> $requests
     *
     * @return list<RequestView>
     */
    private function views(array $requests, bool $found): array
    {
        $handlers = [];
        foreach ($requests as $request) {
            if (null !== $request->handledBy()) {
                $handlers[$request->handledBy()] = $request->handledBy();
            }
        }
        $names = [] === $handlers ? [] : $this->users->namesOf(array_values($handlers));
        $today = \DateTimeImmutable::createFromInterface($this->clock->now());

        return array_map(fn (PrivacyRequest $request): RequestView => new RequestView(
            $request,
            $this->subjects->nameOf($request),
            $names[$request->handledBy() ?? ''] ?? null,
            $request->isOverdue($today),
            $found ? $this->found($request) : null,
        ), $requests);
    }

    /**
     * @return list<Finding>
     */
    private function found(PrivacyRequest $request): array
    {
        $findings = [];
        foreach ($this->sources->find($this->subjects->of($request)) as $module => $records) {
            $counts = [];
            foreach ($records->all() as $record) {
                $counts[$record->record] = ($counts[$record->record] ?? 0) + 1;
            }
            ksort($counts);
            foreach ($counts as $record => $count) {
                $findings[] = new Finding($module, $record, $count);
            }
        }

        return $findings;
    }
}
