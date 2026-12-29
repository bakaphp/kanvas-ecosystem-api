<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Events\Enums;

enum MeetingWebhookDeliveryStatusEnum: string
{
    case PENDING = 'pending';
    case DELIVERED = 'delivered';
    case FAILED = 'failed';
}
