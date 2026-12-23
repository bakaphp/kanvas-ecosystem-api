<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Classification\Prompts;

/**
 * The base criteria for reading a customer's sentiment. An agent that writes the same section in its
 * role replaces it.
 */
final class SentimentPrompt
{
    public const string BACKGROUND = <<<'TEXT'
        You analyze the sentiment of a customer in a sales conversation.
        You receive the conversation in order, each message marked with who wrote it. Judge the latest customer message, using the earlier ones as context.
        TEXT;

    public const string STEPS = <<<'TEXT'
        Evaluate only the customer's sentiment; ignore the tone of the agent or salesperson.
        Detect sarcasm, frustration and objections.
        Evaluate purchase interest independently of sentiment: a price objection does not imply rejection.
        Detect an explicit request to stop communication.
        Do not assume interest without evidence in the messages.
        TEXT;

    public const string OUTPUT = <<<'TEXT'
        sentiment: positive, negative, neutral or mixed.
        emotion: happy, angry, frustrated, confused, excited or neutral.
        intent: purchase, inquiry, rejection, complaint or unknown.
        interest: high, medium, low or unknown.
        urgency: high, medium or low.
        optOut: true only when the customer explicitly asks for no further contact.
        reason: under 30 words, based on the customer's messages.
        TEXT;
}
