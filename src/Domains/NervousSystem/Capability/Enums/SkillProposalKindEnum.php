<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Capability\Enums;

enum SkillProposalKindEnum: string
{
    /** An inactive company draft; approving activates it. */
    case NEW = 'new';

    /** New text for a company skill the agent holds, carried in the request; approving applies it. */
    case REVISION = 'revision';
}
