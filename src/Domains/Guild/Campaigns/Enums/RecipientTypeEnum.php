<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Enums;

enum RecipientTypeEnum: string
{
    case LEAD = 'lead';
    case USER = 'user';
    case PEOPLE = 'people';
}
