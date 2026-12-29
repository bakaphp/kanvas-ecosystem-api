<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Search;

use Illuminate\Support\Carbon;

final readonly class MeetingSearchCriteria
{
    /**
     * @param list<string> $words as `MeetingSearchService::words()` returns them
     * @param bool $everyWord false matches a meeting that has any one of the words
     * @param bool $wordsNameParticipants a word also matches as the name of a speaker or of the CRM person
     */
    public function __construct(
        public array $words = [],
        public ?Carbon $from = null,
        public ?Carbon $to = null,
        public ?string $participant = null,
        public int $limit = MeetingSearchService::DEFAULT_LIMIT,
        public bool $everyWord = true,
        public bool $wordsNameParticipants = false,
    ) {
    }

    public function matchingAnyWord(): self
    {
        return new self(
            words: $this->words,
            from: $this->from,
            to: $this->to,
            participant: $this->participant,
            limit: $this->limit,
            everyWord: false,
            wordsNameParticipants: $this->wordsNameParticipants,
        );
    }
}
