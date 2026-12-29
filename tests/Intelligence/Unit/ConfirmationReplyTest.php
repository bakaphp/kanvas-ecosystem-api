<?php

declare(strict_types=1);

namespace Tests\Intelligence\Unit;

use Kanvas\Intelligence\Agents\Enums\ConfirmationReplyEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfirmationReplyTest extends TestCase
{
    /**
     * @return array<string, array{string, ConfirmationReplyEnum}>
     */
    public static function replies(): array
    {
        $yes = ConfirmationReplyEnum::YES;
        $no = ConfirmationReplyEnum::NO;
        $unclear = ConfirmationReplyEnum::UNCLEAR;

        return [
            'yes' => ['Yes!', $yes],
            'yep go' => ['yep go', $yes],
            'approved' => ['approved', $yes],
            'a button' => ['Confirm', $yes],
            'spanish yes' => ['Sí, envíalo', $yes],
            'thumbs up' => ['👍', $yes],
            'no problem is not a no' => ['no problem, go ahead', $yes],
            'no' => ['No', $no],
            'no, do not send' => ['No, do not send', $no],
            'curly apostrophe' => ['don’t', $no],
            'yes, then wait' => ['yes... wait', $no],
            'spanish no' => ['no, espera', $no],
            'a question' => ['who is on that list?', $unclear],
            'nobody typed' => ['', $unclear],
            'a word that contains one' => ['the notebook is yesterday\'s', $unclear],
        ];
    }

    #[DataProvider('replies')]
    public function testItReadsWhatThePersonSaid(string $said, ConfirmationReplyEnum $expected): void
    {
        $this->assertSame($expected, ConfirmationReplyEnum::read($said));
    }

    public function testStopWordsRepeatAQuestionAboutStopping(): void
    {
        $read = fn (string $said): ConfirmationReplyEnum => ConfirmationReplyEnum::read($said, stopsSomething: true);

        $this->assertSame(ConfirmationReplyEnum::NO, ConfirmationReplyEnum::read('yes, cancel it'));

        $agreements = [
            'yes, cancel it',
            'yes, cancel it please',
            'Yes please stop',
            'ok, stop the follow-ups',
            'yes cancel her follow-up plan',
        ];
        foreach ($agreements as $agrees) {
            $this->assertSame(ConfirmationReplyEnum::YES, $read($agrees), $agrees);
        }

        foreach (["no, don't cancel it", 'OK, cancel the request to stop follow-up', 'ok cancel', 'yes... wait'] as $refuses) {
            $this->assertSame(ConfirmationReplyEnum::NO, $read($refuses), $refuses);
        }

        $this->assertSame(ConfirmationReplyEnum::UNCLEAR, $read('cancel it'));
    }
}
