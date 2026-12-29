<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Templates\Enums;

/**
 * The templates every company has. A template changes what the Meeting Notes agent dwells on, never
 * the shape of its reply.
 */
enum BuiltInMeetingNoteTemplateEnum: string
{
    case GENERAL = 'general';
    case PROJECT = 'project';
    case CLIENT = 'client';
    case DAILY = 'daily';
    case INTERVIEW = 'interview';

    public function label(): string
    {
        return match ($this) {
            self::GENERAL => 'General',
            self::PROJECT => 'Project',
            self::CLIENT => 'Client',
            self::DAILY => 'Daily',
            self::INTERVIEW => 'Interview',
        };
    }

    /**
     * Empty for `general`: the agent's own instructions are that template.
     */
    public function guidance(): string
    {
        return match ($this) {
            self::GENERAL => '',
            self::PROJECT => <<<'TEXT'
            This was a project meeting. Give the most room to: the state of each workstream or deliverable
            that was discussed, what is blocked and by whom or what, risks and dependencies that were
            raised, scope or date changes, and who took which next step. Chapters follow the workstreams
            when the meeting did. A deadline that was said belongs in the action item it is for.
            TEXT,
            self::CLIENT => <<<'TEXT'
            This was a meeting with a client or prospect. Give the most room to: what the client asked
            for, their objections and concerns in their own terms, what was promised to them and by whom,
            anything said about budget, timing or who decides, and the agreed next step with its date.
            Keep what the client said apart from what our side said. Sentiment is the client's.
            TEXT,
            self::DAILY => <<<'TEXT'
            This was a short daily stand-up. Keep it brief: per person, what they finished, what they are
            doing next and what blocks them. Key points are one line each. Blockers that need somebody
            else are action items owned by whoever has to unblock them. Skip the small talk; one chapter
            is enough unless the meeting really changed topic.
            TEXT,
            self::INTERVIEW => <<<'TEXT'
            This was an interview. Give the most room to: the questions asked and what the candidate
            answered, the experience and examples they gave, what they asked about the role, and any
            next step that was agreed. Report what was said; do not rate the candidate and do not
            recommend hiring or rejecting. The score is about how complete the conversation was.
            TEXT,
        };
    }
}
