<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Capability\Enums;

enum SkillInstallOutcomeEnum: string
{
    case CREATED = 'created';
    case UPDATED = 'updated';
    case UNCHANGED = 'unchanged';
}
