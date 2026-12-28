<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Project\Enums;

/**
 * The kinds of inbound context a project can receive through its single ingest funnel (webhook or the
 * explicit attach mutation) — each lands as a typed message on a project channel.
 */
enum ProjectIngestTypeEnum: string
{
    case TRANSCRIPT = 'transcript';
    case EMAIL = 'email';
    case MENTION = 'mention';
    case ERROR_REPORT = 'error_report';

    public function messageVerb(): string
    {
        return match ($this) {
            self::TRANSCRIPT => 'meeting-transcript',
            self::EMAIL => 'project-email',
            self::MENTION => 'project-mention',
            self::ERROR_REPORT => 'project-error-report',
        };
    }

    /**
     * What a person calls this kind of signal. Notes, agent instructions and routing logs are worded
     * from it, so a new kind reads correctly everywhere without touching the routing code.
     */
    public function noun(): string
    {
        return match ($this) {
            self::TRANSCRIPT => 'meeting',
            self::EMAIL => 'email',
            self::MENTION => 'mention',
            self::ERROR_REPORT => 'error report',
        };
    }

    public function bodyLabel(): string
    {
        return match ($this) {
            self::TRANSCRIPT => 'transcript',
            self::EMAIL => 'body',
            self::MENTION => 'message',
            self::ERROR_REPORT => 'details',
        };
    }

    /**
     * A transcript is long enough to bury the thread it lands on and to be cut by any LLM step on the
     * way, so its full text is kept as a file and the message only summarizes it. An email or a
     * mention is the message.
     */
    public function isStoredAsFile(): bool
    {
        return $this === self::TRANSCRIPT;
    }

    /**
     * Only a meeting covers several subjects at once, so only a transcript is split into topics before
     * routing; an email, a mention or an error report goes to one place whole.
     */
    public function coversSeveralTopics(): bool
    {
        return $this === self::TRANSCRIPT;
    }
}
