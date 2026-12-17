<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Domain;

/**
 * What started an erasure run.
 */
enum ErasureRunKind: string
{
    /** The owner confirmed the erasure a person asked for. */
    case Request = 'request';
    /** The nightly job erased records whose retention period ended. */
    case RetentionEnd = 'retention_end';
}
