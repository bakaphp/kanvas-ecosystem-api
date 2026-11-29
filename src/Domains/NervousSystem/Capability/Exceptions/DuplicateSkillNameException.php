<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Capability\Exceptions;

use Kanvas\Exceptions\ValidationException;

/**
 * Its own class so the released-skill installer can tell "someone inserted this skill first" (update it
 * instead) from every other refusal.
 */
class DuplicateSkillNameException extends ValidationException
{
    public static function for(string $name): self
    {
        return new self(sprintf('A skill named "%s" already exists here.', $name));
    }
}
