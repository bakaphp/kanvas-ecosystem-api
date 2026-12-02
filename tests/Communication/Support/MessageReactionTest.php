<?php

declare(strict_types=1);

namespace Tests\Communication\Support;

use Kanvas\Communication\Support\MessageReaction;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class MessageReactionTest extends TestCase
{
    private const string OURS = "Hi Pat! I'm the sales assistant here. Would you like to come by today or Thursday?\n\n"
        . 'Reply STOP to opt out.';

    #[DataProvider('reactions')]
    public function testAQuoteOfOurOwnTextBehindAFewWordsIsAReaction(string $inbound): void
    {
        $this->assertTrue(MessageReaction::isReactionTo($inbound, ['Earlier text.', self::OURS]));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function reactions(): array
    {
        return [
            'a thumbs-up, curled quotes, padded, a zero-width space after the emoji' => [
                "👍\u{200B} to “ Hi Pat! I’m the sales assistant here. Would you like to come by today or "
                    . 'Thursday? Reply STOP to opt out. ”',
            ],
            'an English tapback' => [
                'Liked "Hi Pat! I\'m the sales assistant here. Would you like to come by today or Thursday? '
                    . 'Reply STOP to opt out."',
            ],
            'a quote the phone cut short' => ['Loved “Hi Pat! I’m the sales assistant here. Would you like…”'],
            'another language' => ['Le gustó "Hi Pat! I\'m the sales assistant here. Would you like to come by"'],
            'a reaction taken back' => ['Removed a like from "Hi Pat! I\'m the sales assistant here. Would you"'],
            'an emoji the phone names' => ['Reacted 😂 to "Hi Pat! I\'m the sales assistant here. Would you like"'],
        ];
    }

    #[DataProvider('messages')]
    public function testAnythingElseIsAMessage(string $inbound): void
    {
        $this->assertFalse(MessageReaction::isReactionTo($inbound, ['Earlier text.', self::OURS]));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function messages(): array
    {
        return [
            'words after the quote' => [
                'Liked "Hi Pat! I\'m the sales assistant here. Would you like to come by" yes, Thursday at 3',
            ],
            'a quote of something we never sent' => ['Liked "Is the truck still available this week?"'],
            'a question about what we wrote' => [
                'What do you mean by "Hi Pat! I\'m the sales assistant here. Would you like to come by today"',
            ],
            'a disagreement with what we wrote' => [
                'I disagree with "Hi Pat! I\'m the sales assistant here. Would you like to come by today"',
            ],
            'an emoji and then a real question' => [
                '👍 but what do you mean by "Hi Pat! I\'m the sales assistant here. Would you like to come by"',
            ],
            'a sentence that leads into a quote' => [
                'I showed my wife your message and she asked what you meant when you wrote '
                    . '"Hi Pat! I\'m the sales assistant here. Would you like to come by today or Thursday?"',
            ],
            'a few words of ours, too few to tell' => ['Liked "Hi Pat!"'],
            'an emoji and no quote' => ['👍'],
            'a plain answer' => ['Thursday works'],
            'our text sent back with nothing in front' => ['"Earlier text."'],
        ];
    }

    public function testAShortTextOfOursQuotedWholeIsAReaction(): void
    {
        $this->assertTrue(MessageReaction::isReactionTo('Liked "Ok"', ['Ok.']));
    }
}
