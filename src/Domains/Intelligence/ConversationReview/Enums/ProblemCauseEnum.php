<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\ConversationReview\Enums;

/**
 * What has to change for the problem to stop.
 */
enum ProblemCauseEnum: string
{
    case PROMPT = 'prompt';
    case TOOL = 'tool';
    case SETUP = 'setup';
    case DATA = 'data';
    case MODEL = 'model';
}
