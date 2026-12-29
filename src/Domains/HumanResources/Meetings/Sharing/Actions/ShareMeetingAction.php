<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Sharing\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\HumanResources\Meetings\Sharing\DataTransferObject\MeetingShare as MeetingShareData;
use Kanvas\HumanResources\Meetings\Sharing\Enums\MeetingVisibilityEnum;
use Kanvas\HumanResources\Meetings\Sharing\Models\MeetingShare;

class ShareMeetingAction
{
    private const int TOKEN_BYTES = 32;

    public function __construct(
        protected MeetingShareData $data,
    ) {
    }

    /**
     * Sharing again with the same person answers with the share there is. For a guest that also
     * replaces the link: the old token was never stored, so it cannot be told again, and a new one
     * is the way back for a link that was lost. The old link stops working.
     */
    public function execute(): MeetingShare
    {
        return DB::connection('hr')->transaction(function (): MeetingShare {
            $meeting = $this->data->meeting->lockForWrite();
            $share = MeetingShare::query()->firstOrNew(
                $this->data->user !== null
                    ? ['meetings_id' => $meeting->getId(), 'users_id' => $this->data->user->getId()]
                    : ['meetings_id' => $meeting->getId(), 'email' => $this->data->email]
            );
            $share->shared_by_users_id = $meeting->users_id;
            $share->expires_at = $this->data->expiresAt;

            if ($share->isGuest()) {
                $token = bin2hex(random_bytes(self::TOKEN_BYTES));
                $share->token_hash = MeetingShare::hashToken($token);
                $share->issuedToken = $token;
            }

            $share->saveOrFail();

            // A share on a private meeting would open nothing.
            if ($meeting->visibility === MeetingVisibilityEnum::PRIVATE) {
                $meeting->visibility = MeetingVisibilityEnum::SHARED;
                $meeting->saveOrFail();
            }

            return $share;
        });
    }
}
