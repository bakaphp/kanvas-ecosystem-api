<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Enums;

use Baka\Support\Str;

/**
 * What a change outside the plan's tickets is. The orchestrator names it and it decides who works the change:
 * a new look is drawn by the designer before the builder builds it, so the builder never builds a screen with
 * no mockup to match.
 */
enum FactoryChangeKindEnum: string
{
    case FIX = 'fix';
    case FEATURE = 'feature';
    case DESIGN = 'design';
    case REFACTOR = 'refactor';

    public const string TOOL_ARGUMENT = 'What kind of change it is, which decides who works it. "fix": something '
        . 'broken or wrong (a bug, a crash, an error, a wrong value, setting or text). Never "feature": something '
        . 'new the app does (a screen, data, a flow, an AI behaviour) is a ticket the Mobile Planning Agent writes, '
        . 'never a change, and this tool refuses it. "design": how the app looks (a new design, redesign, restyle, '
        . 'new layout, look, colours or '
        . 'typography of a screen or the whole app): the designer does it, start to finish, and the builder only '
        . 'adds logic when the new design needs some (say so with needs_logic). '
        . '"refactor": the code is reorganized and nothing a person sees or does changes (clean up, restructure, '
        . 'split or rename code, upgrade a library, remove dead code). Go by what the person wants, not the verb: '
        . '"fix the login screen design" is design, "make the list load faster" is fix. A redesign that also '
        . 'changes what a screen does is design.';

    /**
     * Read off the tool argument, so a model's "Redesign" or " design " is still the kind. FEATURE stays a case
     * so an open "Feature:" plan is still listed as a change, but no new one is started: a feature is a ticket.
     */
    public static function fromAsked(?string $asked): ?self
    {
        $asked = Str::lower(Str::trimToNull($asked) ?? '');

        return self::tryFrom($asked) ?? match ($asked) {
            'bug', 'bugfix', 'bug fix', 'hotfix' => self::FIX,
            'redesign', 'restyle', 'ui', 'ux', 'look' => self::DESIGN,
            'refactoring', 'cleanup', 'clean up' => self::REFACTOR,
            'addition', 'enhancement', 'new feature' => self::FEATURE,
            default => null,
        };
    }

    /** The plan title opens with it, so the person and the open-changes list both see what it is. */
    public function title(): string
    {
        return Str::ucfirst($this->value) . ': ';
    }

    public static function fromTitle(string $planTitle): ?self
    {
        foreach (self::cases() as $kind) {
            if (str_starts_with($planTitle, $kind->title())) {
                return $kind;
            }
        }

        return null;
    }

    public function branchPrefix(): string
    {
        return $this->value . '/';
    }

    public function needsDesigner(): bool
    {
        return $this === self::DESIGN;
    }

    /** What the builder is told this kind of change asks of it, beyond the QA and landing every change has. */
    public function builderBrief(): string
    {
        return match ($this) {
            self::FIX => 'Find the cause, not only the symptom: reproduce it first, on a device or in a test, fix it '
                . 'where it starts, and add a test that fails without your fix.',
            self::FEATURE => 'Build it in the app\'s current look: reuse its components, theme tokens and the patterns '
                . 'of the screens around it, and match any mockup `specs/design/` has for the screen. Add or update '
                . 'the tests for the new logic.',
            self::DESIGN => 'You are not the designer: the design, its mockups in `specs/design/` and its look in code '
                . 'are done, and you never change them (layout, styles, theme tokens, copy, mockups). Yours is only '
                . 'the logic the request and the designer\'s reply ask for: endpoints, services, hooks, data, a new '
                . 'sign-in method, and their tests. When that logic needs something on screen the design lacks, add '
                . 'it with the design\'s own components and style and name it in your reply. The QA also compares '
                . 'every screen and state the change touches, on both platforms, with the mockups: a difference is a '
                . 'finding and is fixed before the work lands.',
            self::REFACTOR => 'Nothing a person sees or does may change: the same screens, copy, navigation, data and '
                . 'Kanvas calls. Before you change anything, run the type check, lint and unit tests and take '
                . 'screenshots of every screen the code touches on both platforms; after, the same checks pass and '
                . 'the screenshots match. Keep or extend the tests and never delete one to make the suite pass.',
        };
    }

    public function noun(): string
    {
        return match ($this) {
            self::FIX => 'fix',
            self::FEATURE => 'feature',
            self::DESIGN => 'design change',
            self::REFACTOR => 'refactor',
        };
    }
}
