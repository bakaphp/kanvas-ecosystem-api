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
}
