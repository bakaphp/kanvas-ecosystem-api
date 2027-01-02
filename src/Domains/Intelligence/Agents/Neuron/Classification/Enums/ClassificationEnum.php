<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Classification\Enums;

use Kanvas\Intelligence\Agents\Neuron\Classification\Prompts\HandoffPrompt;
use Kanvas\Intelligence\Agents\Neuron\Classification\Prompts\LeadScorePrompt;
use Kanvas\Intelligence\Agents\Neuron\Classification\Prompts\NoteRankPrompt;
use Kanvas\Intelligence\Agents\Neuron\Classification\Prompts\SentimentPrompt;

/**
 * The base prompt a classifier agent starts from, named in the agent's config as `classification`.
 * A new kind of classification is a case here and its base prompt, never a new agent type; the fields
 * it answers with are the ones its output section describes.
 */
enum ClassificationEnum: string
{
    public const string CONFIG_KEY = 'classification';

    case NOTE_RANK = 'note_rank';
    case SENTIMENT = 'sentiment';
    case LEAD_SCORE = 'lead_score';
    case HANDOFF = 'handoff';

    /**
     * The criteria the classification ships with, by role section. Whatever the agent's own role
     * says for a section wins over it.
     *
     * @return array{background: string, steps: string, output: string}
     */
    public function basePrompt(): array
    {
        return match ($this) {
            self::NOTE_RANK => [
                'background' => NoteRankPrompt::BACKGROUND,
                'steps' => NoteRankPrompt::STEPS,
                'output' => NoteRankPrompt::OUTPUT,
            ],
            self::LEAD_SCORE => [
                'background' => LeadScorePrompt::BACKGROUND,
                'steps' => LeadScorePrompt::STEPS,
                'output' => LeadScorePrompt::OUTPUT,
            ],
            self::HANDOFF => [
                'background' => HandoffPrompt::BACKGROUND,
                'steps' => HandoffPrompt::STEPS,
                'output' => HandoffPrompt::OUTPUT,
            ],
            self::SENTIMENT => [
                'background' => SentimentPrompt::BACKGROUND,
                'steps' => SentimentPrompt::STEPS,
                'output' => SentimentPrompt::OUTPUT,
            ],
        };
    }
}
