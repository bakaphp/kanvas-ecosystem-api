<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Deliveries\Enums;

enum MeetingSettingEnum: string
{
    /**
     * Company setting: where a meeting goes by itself once its notes are written. `project:{id}`,
     * `agent:{id}`, `company_knowledge` or `orchestrator`; unset, nothing is delivered.
     */
    case DEFAULT_DELIVERY_TARGET = 'meeting_default_delivery_target';

    /**
     * App setting: the client's address of a meeting, `{uuid}` and `{id}` filled in. No client route
     * is known to the API, so without it a delivery names the meeting by its uuid.
     */
    case URL_TEMPLATE = 'meeting_url_template';

    /**
     * User setting: the person's own webhook. Filled, their meetings go there instead of to the
     * company's orchestrator. Clients read it on `me.custom_fields`, so it is saved as public.
     */
    case USER_WEBHOOK = 'webhook_meeting';

    /**
     * Company setting: how many days a meeting's audio is kept after it was uploaded. Unset, 0 or
     * anything that is not a positive whole number keeps it forever. Only the audio goes
     * (`kanvas:meeting:purge-recordings`): the transcript and the notes stay.
     */
    case RECORDING_RETENTION_DAYS = 'meeting_recording_retention_days';

    /**
     * Company setting: where `meeting.completed` is POSTed, signed, once a meeting's notes are
     * written. Unset, nothing is sent.
     */
    case COMPLETED_WEBHOOK_URL = 'meeting_completed_webhook_url';

    /**
     * Company setting, stored encrypted (`setEncrypted`, or `setCompanySetting` with `secret: true`):
     * the key the webhook is signed with. Saved in the clear it is not used and nothing is sent.
     */
    case COMPLETED_WEBHOOK_SECRET = 'meeting_completed_webhook_secret';
}
