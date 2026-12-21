<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Actions;

use Kanvas\Guild\Actions\RecordEntityNoteAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Models\BaseModel;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Users\Models\Users;
use Override;

class RecordPeopleNoteAction extends RecordEntityNoteAction
{
    public function __construct(
        protected readonly People $people,
    ) {
    }

    #[Override]
    protected function entity(): BaseModel
    {
        return $this->people;
    }

    /**
     * The person's default channel, as on a lead; the notes channel keeps what a rep types. Never the
     * people-channel-{id} conversation channel: that one is replayed to the LLM as agent history, and
     * a note written there would read back as something the agent said. A note also filed there for
     * a rep to see stays out of that history because it is on this channel.
     */
    #[Override]
    protected function resolveNotesChannel(Users $user): ?Channel
    {
        return $this->people->findOrCreateDefaultChannel();
    }
}
