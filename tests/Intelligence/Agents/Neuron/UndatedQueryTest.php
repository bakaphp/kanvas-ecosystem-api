<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Neuron;

use Kanvas\Intelligence\Agents\Neuron\RAG\PreProcessors\UndatedQuery;
use NeuronAI\Chat\Messages\UserMessage;
use Tests\TestCase;

final class UndatedQueryTest extends TestCase
{
    private const string DATED = '[Mon 2026-11-30 15:42] what is our refund policy?';

    public function testADatedQuestionIsSearchedWithoutItsDate(): void
    {
        $question = new UserMessage(self::DATED);

        $query = new UndatedQuery()->process($question);

        $this->assertSame('what is our refund policy?', $query->getContent());
        $this->assertSame(self::DATED, $question->getContent(), 'The model still reads the dated question');
    }

    public function testAQuestionWithNoDateIsSearchedAsItIs(): void
    {
        $question = new UserMessage('what is our refund policy?');

        $this->assertSame($question, new UndatedQuery()->process($question));
    }
}
