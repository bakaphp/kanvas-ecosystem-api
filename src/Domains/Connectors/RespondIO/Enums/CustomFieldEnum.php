<?php

declare(strict_types=1);

namespace Kanvas\Connectors\RespondIO\Enums;

enum CustomFieldEnum: string
{
    case RESPONDIO_CONTACT_ID = 'RESPONDIO_CONTACT_ID';
    case RESPONDIO_LAST_PUSHED_NOTE_ID = 'RESPONDIO_LAST_PUSHED_NOTE_ID';
    case RESPONDIO_FIRST_MESSAGE_ID = 'RESPONDIO_FIRST_MESSAGE_ID';
}
