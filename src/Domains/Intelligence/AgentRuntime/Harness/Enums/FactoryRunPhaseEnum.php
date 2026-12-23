<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Enums;

/**
 * Where a factory task run is in its life as a working session on the Mac: it opens the app's folder,
 * starts opencode, does the work, tests it, and closes. Opening, starting and closing are recorded on
 * the run (`launch_stage`, its terminal status); working versus testing is read off the steps it takes
 * (`HarnessTick::$activity`, worded by the harness as "editing `path`", "running `cmd`", ...), so that
 * part is the furthest a step has shown, never a promise.
 */
enum FactoryRunPhaseEnum: string
{
    case WAITING = 'waiting';
    case OPENING_FOLDER = 'opening_folder';
    case STARTING_OPENCODE = 'starting_opencode';
    case WORKING = 'working';
    case TESTING = 'testing';
    case CLOSED = 'closed';

    private const string TEST_COMMAND = '/(\.kanvas\/device|\btest\b|\btsc\b|\blint\b|\bjest\b|\bvitest\b'
        . '|xcodebuild|maestro)/i';

    public function label(): string
    {
        return match ($this) {
            self::WAITING => 'Waiting for the Mac',
            self::OPENING_FOLDER => 'Open the app\'s folder',
            self::STARTING_OPENCODE => 'Start opencode',
            self::WORKING => 'Do the work',
            self::TESTING => 'Test',
            self::CLOSED => 'Close',
        };
    }

    /**
     * The segments a run's progress bar shows, in order. Waiting is not one: a waiting run sits on the
     * first segment with its own label.
     *
     * @return list<self>
     */
    public static function track(): array
    {
        return [self::OPENING_FOLDER, self::STARTING_OPENCODE, self::WORKING, self::TESTING, self::CLOSED];
    }

    public function rank(): int
    {
        return match ($this) {
            self::WAITING => 0,
            self::OPENING_FOLDER => 1,
            self::STARTING_OPENCODE => 2,
            self::WORKING => 3,
            self::TESTING => 4,
            self::CLOSED => 5,
        };
    }

    /** The launch stage a run is in while it is not on the Mac yet. */
    public static function ofLaunchStage(LaunchStageEnum $stage): self
    {
        return match ($stage) {
            LaunchStageEnum::WAITING_FOR_FACTORY => self::WAITING,
            LaunchStageEnum::RESOLVING_REPOSITORY, LaunchStageEnum::PREPARING_WORKTREE => self::OPENING_FOLDER,
            LaunchStageEnum::STARTING_CONTAINER, LaunchStageEnum::PROMPTING => self::STARTING_OPENCODE,
        };
    }

    /** What one step shows: testing, or working. A step that is neither (none yet) says nothing. */
    public static function ofStep(string $step): ?self
    {
        $step = trim($step);

        return match (true) {
            $step === '' => null,
            str_starts_with($step, 'running') && preg_match(self::TEST_COMMAND, $step) === 1 => self::TESTING,
            // Argent drives the device for QA; its tools reach the harness as "using argent_…".
            str_starts_with($step, 'using') && stripos($step, 'argent') !== false => self::TESTING,
            default => self::WORKING,
        };
    }

    public static function furthest(?self $left, ?self $right): ?self
    {
        if ($left === null || $right === null) {
            return $left ?? $right;
        }

        return $right->rank() > $left->rank() ? $right : $left;
    }
}
