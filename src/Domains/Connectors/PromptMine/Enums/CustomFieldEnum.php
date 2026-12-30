<?php

declare(strict_types=1);

namespace Kanvas\Connectors\PromptMine\Enums;

enum CustomFieldEnum: string
{
    case VIDEO_REVIEW = 'prompt_mine_video_review';
    case VIDEO_REFUNDED = 'prompt_mine_video_refunded';
}
