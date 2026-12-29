<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Notes\Actions;

use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Kanvas\HumanResources\Meetings\Notes\Models\MeetingActionItem;

class UpdateMeetingActionItemAction
{
    /**
     * @param array{is_done?: bool|null, owner?: string|null, due_at?: mixed} $changes only the keys sent change
     */
    public function __construct(
        protected readonly MeetingActionItem $item,
        protected readonly array $changes,
    ) {
    }

    /**
     * An owner or a date a person set is theirs from then on: a rewrite of the notes leaves it alone.
     */
    public function execute(): MeetingActionItem
    {
        if (isset($this->changes['is_done'])) {
            $this->item->is_done = (bool) $this->changes['is_done'];
        }

        if (array_key_exists('owner', $this->changes)) {
            $this->item->owner = Str::trimToNull($this->changes['owner']);
            $this->item->is_edited_by_user = true;
        }

        if (array_key_exists('due_at', $this->changes)) {
            $this->item->due_at = $this->changes['due_at'] !== null ? Carbon::parse($this->changes['due_at']) : null;
            $this->item->is_edited_by_user = true;
        }

        $this->item->saveOrFail();

        return $this->item;
    }
}
