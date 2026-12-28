<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Project\Enums;

/** The message types a project's memory is written under, so people and agents can filter for them. */
enum ProjectMemoryTypeEnum: string
{
    /** One per project, updated in place. */
    case SUMMARY = 'project-summary';

    /** One per decision, never edited. */
    case DECISION = 'project-decision';
}
