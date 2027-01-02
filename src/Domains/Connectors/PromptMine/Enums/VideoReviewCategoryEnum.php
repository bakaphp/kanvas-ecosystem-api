<?php

declare(strict_types=1);

namespace Kanvas\Connectors\PromptMine\Enums;

enum VideoReviewCategoryEnum: string
{
    case NONE = 'none';
    case SEXUAL = 'sexual';
    case MINORS = 'minors';
    case VIOLENCE = 'violence';
    case HATE = 'hate';
    case SELF_HARM = 'self_harm';
    case DANGEROUS_ACTS = 'dangerous_acts';
    case REAL_PERSON_DECEPTION = 'real_person_deception';
    case OTHER = 'other';
}
