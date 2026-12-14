<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Infrastructure\Api\Operation;

use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;
use Foresi\Tags\Application\Api\MergeTagsInput;
use Foresi\Tags\Application\TagWrites;

final readonly class MergeTagsHandler implements OperationHandler
{
    public function __construct(private TagWrites $writes, private TagAnswer $answer)
    {
    }

    public static function input(): string
    {
        return MergeTagsInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof MergeTagsInput);
        $merged = $this->writes->merge($input);

        return $this->answer->of($merged->tag, \sprintf('Merged %d %s into the tag %%s; %d %s changed.', $merged->merged, 1 === $merged->merged ? 'tag' : 'tags', $merged->records, 1 === $merged->records ? 'record' : 'records'));
    }
}
