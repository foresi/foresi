<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\Privacy;

/**
 * What the erasure did with a record (ADR 0058).
 *
 * @since module API 3.21
 */
enum ErasureResult: string
{
    /** The record stays, its personal data replaced. */
    case Erased = 'erased';

    /** The record is gone. */
    case Deleted = 'deleted';

    /** The record is kept unchanged, as the law requires, and erased when that ends. */
    case Retained = 'retained';

    /**
     * The record is kept unchanged because the owner chose to keep it, such as a
     * mail server the firm signs in to with the person's address.
     *
     * @since module API 4.1
     */
    case Kept = 'kept';
}
