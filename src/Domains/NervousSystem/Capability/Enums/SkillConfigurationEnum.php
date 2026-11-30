<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Capability\Enums;

enum SkillConfigurationEnum: string
{
    /** App setting, on by default: `0` stops the nightly pass proposing skills for the app's agents. */
    case PROPOSALS = 'agent_skill_proposals_enabled';
}
