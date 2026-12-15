<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Ui\Support;

use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Test-only page that fails with the given status, behind the sign-in: any status below 500
 * as an HTTP error, 500 as an exception whose message must never reach the page, and a
 * number that is no error status as 404.
 */
final class ErrorProbeController
{
    public const string SECRET = 'SQLSTATE[08006] secret detail of the failure';

    #[Route('/_test/error/{status}', name: 'test_error_probe', requirements: ['status' => '\d+'], methods: ['GET'])]
    public function __invoke(int $status): never
    {
        if ($status < 400 || $status > 599) {
            $status = 404;
        }
        if (500 === $status) {
            throw new \RuntimeException(self::SECRET);
        }

        throw new HttpException($status, self::SECRET);
    }
}
