<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Providers;

use NeuronAI\Chat\Messages\ContentBlocks\ReasoningContent;
use NeuronAI\Providers\AWS\StreamState;
use Override;

/**
 * Neuron opens a thinking block at its first text, so one that streams only a signature is lost. Claude then
 * refuses the thinking block after it, because the one before it is missing (KANVAS-ECOSYSTEM-7B3).
 */
class BedrockStreamState extends StreamState
{
    #[Override]
    public function signReasoningContentBlock(int $index, string $signature): void
    {
        $this->blocks[$index] ??= new ReasoningContent('');

        parent::signReasoningContentBlock($index, $signature);
    }
}
