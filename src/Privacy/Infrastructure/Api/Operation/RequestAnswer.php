<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Infrastructure\Api\Operation;

use Foresi\Privacy\Application\RequestReads;
use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Privacy\Infrastructure\Api\PrivacyApiController;
use Foresi\Privacy\Infrastructure\Api\PrivacyJson;
use Foresi\Shared\Contract\Operation\OperationOutput;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The answer of a write of Privacy: the request as GET
 * /api/v1/privacy/requests/{id} lists it, a summary and, for a new one, where
 * it is read.
 */
final readonly class RequestAnswer
{
    public function __construct(private RequestReads $reads, private UrlGeneratorInterface $urls)
    {
    }

    public function of(PrivacyRequest $request, string $summary, bool $created = false): OperationOutput
    {
        return new OperationOutput(
            PrivacyJson::request($this->reads->one($request->id()), $this->urls->generate(PrivacyApiController::EXPORT, ['requestId' => $request->id()])),
            $summary,
            $created ? $this->urls->generate(PrivacyApiController::REQUEST, ['requestId' => $request->id()]) : null,
        );
    }
}
