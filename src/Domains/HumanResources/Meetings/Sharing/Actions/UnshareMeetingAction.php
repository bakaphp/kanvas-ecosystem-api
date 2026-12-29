<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Sharing\Actions;

use Kanvas\HumanResources\Meetings\Sharing\Models\MeetingShare;

class UnshareMeetingAction
{
    public function __construct(
        protected MeetingShare $share,
    ) {
    }

    /**
     * The row goes, and a guest's link with it: there is no hash left for the token to match.
     */
    public function execute(): bool
    {
        return (bool) $this->share->delete();
    }
}
