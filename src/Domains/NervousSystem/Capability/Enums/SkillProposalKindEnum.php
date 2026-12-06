<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Capability\Enums;

use Kanvas\NervousSystem\Capability\Models\Skill;

enum SkillProposalKindEnum: string
{
    /** An inactive company draft; approving activates it. */
    case NEW = 'new';

    /** New text for a company skill the agent holds, carried in the request; approving applies it. */
    case REVISION = 'revision';

    /** An app-wide skill is never edited in place: the company gets its own draft that overrides it. */
    public static function forExisting(?Skill $existing): self
    {
        return $existing === null || $existing->isAppWide() ? self::NEW : self::REVISION;
    }
}
