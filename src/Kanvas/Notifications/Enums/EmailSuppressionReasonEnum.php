<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Enums;

enum EmailSuppressionReasonEnum: string
{
    case HARD_BOUNCE = 'hard_bounce';
    case MANUAL = 'manual';
}
