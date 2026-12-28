<?php

declare(strict_types=1);

namespace Kanvas\Connectors\OpenCode\DataTransferObject;

/**
 * An open pull request whose branch lives in the repository itself, so work on it can be pushed there.
 */
readonly class ExistingPullRequest
{
    public function __construct(
        public string $url,
        public string $branch,
        /** What it merges into. */
        public string $baseBranch,
        /** GitHub itself refuses a direct push to it, as on a release branch. */
        public bool $isProtected = false,
    ) {
    }
}
