<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Kanvas\Intelligence\Agents\Services\VoiceAgentSpecService;
use PHPUnit\Framework\TestCase;

/**
 * A voice agent's tool descriptions never point it at a tool it doesn't have: on a dev call
 * (2026-12-16) create_calendar_event's "check get_user_availability first" made the model call
 * get_user_availability, which that agent didn't have.
 */
final class VoiceToolDescriptionTest extends TestCase
{
    private const string CALENDAR = 'Create a calendar event for the lead. '
        . 'A time that overlaps the owner\'s calendar is refused, so check get_user_availability first. '
        . 'Pass the IDs from get_event_configuration unchanged.';

    public function testDropsSentencesNamingAnInactiveTool(): void
    {
        $this->assertSame(
            'Create a calendar event for the lead. Pass the IDs from get_event_configuration unchanged.',
            VoiceAgentSpecService::withoutMentionsOf(self::CALENDAR, ['get_user_availability']),
        );
    }

    public function testKeepsEverythingWhenNoToolIsMissing(): void
    {
        $this->assertSame(self::CALENDAR, VoiceAgentSpecService::withoutMentionsOf(self::CALENDAR, []));
    }

    public function testMatchesWholeNamesOnly(): void
    {
        $description = 'Use list_people_bulk for many rows. Call list_people for one.';

        $this->assertSame(
            'Use list_people_bulk for many rows.',
            VoiceAgentSpecService::withoutMentionsOf($description, ['list_people']),
        );
    }
}
