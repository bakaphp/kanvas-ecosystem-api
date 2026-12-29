<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Templates\Support;

use Illuminate\Support\Carbon;

/**
 * A template as a company sees it, whichever of the two it is: a built-in one (no id until the
 * company has its own row for it) or one the company wrote.
 */
final readonly class ResolvedMeetingNoteTemplate
{
    public function __construct(
        public string $slug,
        public string $name,
        public string $guidance,
        public bool $is_default,
        public bool $is_built_in,
        public ?int $id = null,
        public ?Carbon $updated_at = null,
    ) {
    }
}
