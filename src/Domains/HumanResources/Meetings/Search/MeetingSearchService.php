<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Search;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Notes\Models\MeetingActionItem;
use Kanvas\HumanResources\Meetings\Transcripts\Models\MeetingTranscript;
use Kanvas\HumanResources\Meetings\Transcripts\Models\MeetingTranscriptSegment;

/**
 * Reads the meetings one person can see by what was said and noted in them: their own, the ones
 * shared with them and the ones published to the company. Every query starts from
 * `Meeting::visibleTo()`: there is no way to ask this for a meeting that person could not open.
 */
final class MeetingSearchService
{
    public const int DEFAULT_LIMIT = 10;
    public const int MAX_LIMIT = 25;

    /**
     * The longest term a search box may send; `words()` then keeps the first eight words of it.
     */
    public const int MAX_TERM_LENGTH = 200;

    private const int MAX_WORDS = 8;
    private const int MIN_WORD_LENGTH = 3;
    private const int MAX_PEOPLE_MATCHES = 100;
    private const int REPORT_MATCHES = 4;
    private const int TRANSCRIPT_MATCHES = 2;
    private const int EXCERPT_RADIUS = 120;
    private const string HELD_AT = 'COALESCE(meetings.started_at, meetings.created_at)';

    /**
     * JSON columns compare as binary text, so "lumen" would miss "Lumen" without the collation.
     */
    private const string JSON_LIKE = 'CAST(%s AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci LIKE ?';

    private const array INSIGHT_JSON_COLUMNS = ['key_points', 'decisions', 'key_questions', 'chapters'];

    public function __construct(
        private readonly UserInterface $reader,
        private readonly CompanyInterface $company,
        private readonly AppInterface $app,
    ) {
    }

    /**
     * The words worth matching in a question: short ones ("de", "to") match every meeting, so they
     * are dropped unless they are all there is.
     *
     * @return list<string>
     */
    public static function words(?string $query): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(trim((string) $query)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $long = array_filter($words, static fn (string $word): bool => mb_strlen($word) >= self::MIN_WORD_LENGTH);

        return array_slice(array_values(array_unique($long !== [] ? $long : $words)), 0, self::MAX_WORDS);
    }

    /**
     * `12:05`, or `1:02:05` past the hour. Null for a moment nobody timed: a decision has no time in
     * the stored notes, and a transcript from a model that could not time its speakers has none either.
     */
    public static function timeMark(?int $milliseconds): ?string
    {
        if ($milliseconds === null || $milliseconds < 0) {
            return null;
        }

        $seconds = intdiv($milliseconds, 1000);
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return $hours > 0
            ? sprintf('%d:%02d:%02d', $hours, $minutes, $seconds % 60)
            : sprintf('%d:%02d', $minutes, $seconds % 60);
    }

    public function find(int $meetingId): ?Meeting
    {
        return $this->visible()->whereKey($meetingId)->first();
    }

    /**
     * Newest first, one more than the limit so the caller can tell there are more.
     *
     * @return Collection<int, Meeting>
     */
    public function search(MeetingSearchCriteria $criteria): Collection
    {
        return $this->apply($this->visible(), $criteria)
            ->with(['insights', 'actionItems', 'latestTranscript', 'user'])
            ->orderByRaw(self::HELD_AT . ' DESC')
            ->orderByDesc('meetings.id')
            ->limit(max(1, min(self::MAX_LIMIT, $criteria->limit)) + 1)
            ->get();
    }

    /**
     * The one place a criteria becomes SQL, for the agent tools and for the `meetings` query alike.
     * It only narrows: the builder it is given must already be held to what the reader may see.
     */
    public function apply(Builder $query, MeetingSearchCriteria $criteria): Builder
    {
        if ($criteria->from !== null) {
            $query->whereRaw(self::HELD_AT . ' >= ?', [$criteria->from->toDateTimeString()]);
        }

        if ($criteria->to !== null) {
            $query->whereRaw(self::HELD_AT . ' <= ?', [$criteria->to->toDateTimeString()]);
        }

        if ($criteria->participant !== null) {
            $this->whereParticipant($query, $criteria->participant);
        }

        if ($criteria->words !== []) {
            $this->whereWords($query, $criteria);
        }

        return $query;
    }

    /**
     * What a person typed in a search box: every word of it must be in the meeting, as something
     * said or noted, or as the name of somebody in it. A term with no word in it finds nothing.
     */
    public function applyTerm(Builder $query, string $term): Builder
    {
        $words = self::words(mb_substr($term, 0, self::MAX_TERM_LENGTH));

        return $words === []
            ? $query->whereRaw('1 = 0')
            : $this->apply($query, new MeetingSearchCriteria(words: $words, wordsNameParticipants: true));
    }

    /**
     * Where in the meeting the words appear, each with its time mark when the meeting has one.
     *
     * @param list<string> $words
     * @return list<array<string, mixed>>
     */
    public function matches(Meeting $meeting, array $words): array
    {
        if ($words === []) {
            return [];
        }

        $matches = [];

        foreach ($this->reportLines($meeting) as $line) {
            if (count($matches) >= self::REPORT_MATCHES) {
                break;
            }

            if ($this->mentions($line['text'], $words)) {
                $matches[] = $this->marked([...$line, 'text' => $this->excerpt($line['text'], $words)], $line['at_ms']);
            }
        }

        $transcript = $meeting->latestTranscript;

        if ($transcript === null) {
            return $matches;
        }

        $names = $transcript->speakerNames();
        $said = $this->fragments($transcript, $words, limit: self::TRANSCRIPT_MATCHES);

        foreach ($said as $segment) {
            $matches[] = $this->marked(
                [
                    'in' => 'transcript',
                    'speaker' => $names[$segment->meeting_transcript_speakers_id] ?? null,
                    'said' => $this->excerpt($segment->text, $words),
                    'position' => $segment->position,
                ],
                $segment->start_ms
            );
        }

        return $matches;
    }

    /**
     * Part of a transcript, in order. Words pick the segments that say any of them; the minute window
     * only reads segments that were timed.
     *
     * @param list<string> $words
     * @return Collection<int, MeetingTranscriptSegment>
     */
    public function fragments(
        MeetingTranscript $transcript,
        array $words = [],
        ?int $fromMs = null,
        ?int $toMs = null,
        ?int $afterPosition = null,
        int $limit = 200,
    ): Collection {
        return MeetingTranscriptSegment::query()
            ->where('meeting_transcripts_id', $transcript->getId())
            ->when($fromMs !== null, fn (Builder $query) => $query->where('start_ms', '>=', $fromMs))
            ->when($toMs !== null, fn (Builder $query) => $query->where('start_ms', '<', $toMs))
            ->when($afterPosition !== null, fn (Builder $query) => $query->where('position', '>', $afterPosition))
            ->when($words !== [], fn (Builder $query) => $query->where(function (Builder $any) use ($words): void {
                foreach ($words as $word) {
                    $any->orWhere('text', 'like', $this->like($word));
                }
            }))
            ->orderBy('position')
            ->limit($limit)
            ->get();
    }

    /**
     * The CRM person the meeting is about, read inside the meeting's own company and app: `people_id`
     * is an id on another connection, not a foreign key.
     */
    public function personOf(Meeting $meeting): ?People
    {
        if ($meeting->people_id === null) {
            return null;
        }

        return People::query()
            ->whereKey($meeting->people_id)
            ->fromApp($this->app)
            ->fromCompany($this->company->getId())
            ->notDeleted()
            ->first();
    }

    /**
     * Whose meeting it is, for a reader who must not take a colleague's meeting for their own.
     *
     * @return array{owned: bool, owner?: ?string}
     */
    public function ownership(Meeting $meeting): array
    {
        return $meeting->isOwnedBy($this->reader)
            ? ['owned' => true]
            : ['owned' => false, 'owner' => $meeting->ownerName()];
    }

    private function visible(): Builder
    {
        return Meeting::query()->visibleTo($this->reader, $this->company, $this->app);
    }

    private function whereWords(Builder $query, MeetingSearchCriteria $criteria): void
    {
        $query->where(function (Builder $group) use ($criteria): void {
            foreach ($criteria->words as $word) {
                $group->where(
                    function (Builder $anywhere) use ($criteria, $word): void {
                        $this->whereMentioned($anywhere, $this->like($word));

                        if ($criteria->wordsNameParticipants) {
                            $anywhere->orWhere(fn (Builder $who) => $this->whereNamed($who, [$word]));
                        }
                    },
                    boolean: $criteria->everyWord ? 'and' : 'or'
                );
            }
        });
    }

    private function whereMentioned(Builder $query, string $like): void
    {
        $query
            ->where('meetings.title', 'like', $like)
            ->orWhereHas(
                'insights',
                fn (Builder $insights) => $insights->where(function (Builder $field) use ($like): void {
                    $field->where('headline', 'like', $like)->orWhere('overview', 'like', $like);

                    foreach (self::INSIGHT_JSON_COLUMNS as $column) {
                        $field->orWhereRaw(sprintf(self::JSON_LIKE, $column), [$like]);
                    }
                })
            )
            ->orWhereHas(
                'actionItems',
                fn (Builder $items) => $items->where(
                    fn (Builder $field) => $field->where('text', 'like', $like)->orWhere('owner', 'like', $like)
                )
            )
            ->orWhereIn('meetings.id', $this->latestTranscripts()->whereHas(
                'segments',
                fn (Builder $segments) => $segments->where('text', 'like', $like)
            )->select('meetings_id'));
    }

    /**
     * A speaker of the transcript, or the CRM person the meeting was assigned to.
     */
    private function whereParticipant(Builder $query, string $participant): void
    {
        $terms = self::words($participant);

        if ($terms === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(fn (Builder $either) => $this->whereNamed($either, $terms));
    }

    /**
     * Somebody in the meeting whose name has every term: a speaker as the transcript names them, or
     * the CRM person, looked up in the reader's company and app.
     *
     * @param list<string> $terms
     */
    private function whereNamed(Builder $either, array $terms): void
    {
        $people = People::query()
            ->fromApp($this->app)
            ->fromCompany($this->company->getId())
            ->notDeleted();

        foreach ($terms as $term) {
            $like = $this->like($term);
            $people->where(
                fn (Builder $name) => $name
                    ->where('name', 'like', $like)
                    ->orWhere('firstname', 'like', $like)
                    ->orWhere('lastname', 'like', $like)
            );
        }

        $peopleIds = $people->limit(self::MAX_PEOPLE_MATCHES)->pluck('id')->all();

        $either->whereIn('meetings.id', $this->latestTranscripts()->whereHas(
            'speakers',
            function (Builder $speakers) use ($terms): void {
                foreach ($terms as $term) {
                    $speakers->where('display_name', 'like', $this->like($term));
                }
            }
        )->select('meetings_id'));

        if ($peopleIds !== []) {
            $either->orWhereIn('meetings.people_id', $peopleIds);
        }
    }

    /**
     * Only the newest version counts: an older transcript is what the meeting used to say.
     */
    private function latestTranscripts(): Builder
    {
        return MeetingTranscript::query()->whereRaw(
            'meeting_transcripts.version = (SELECT MAX(newer.version) FROM meeting_transcripts AS newer '
            . 'WHERE newer.meetings_id = meeting_transcripts.meetings_id)'
        );
    }

    /**
     * @return list<array{in: string, text: string, at_ms: ?int, done?: bool}>
     */
    private function reportLines(Meeting $meeting): array
    {
        $lines = [];

        foreach ($meeting->actionItems as $item) {
            /** @var MeetingActionItem $item */
            $lines[] = [
                'in' => 'action_item',
                'text' => ($item->owner !== null ? $item->owner . ': ' : '') . $item->text,
                'at_ms' => $item->at_ms,
                'done' => $item->is_done,
            ];
        }

        $insights = $meeting->insights;

        if ($insights === null) {
            return $lines;
        }

        foreach ($insights->decisions ?? [] as $decision) {
            $lines[] = ['in' => 'decision', 'text' => (string) $decision, 'at_ms' => null];
        }

        foreach ($insights->key_questions ?? [] as $row) {
            $answer = $row['answer'] ?? null;
            $lines[] = [
                'in' => 'question',
                'text' => (string) ($row['question'] ?? '') . ($answer !== null ? ' — ' . $answer : ''),
                'at_ms' => $row['at_ms'] ?? null,
            ];
        }

        foreach ($insights->key_points ?? [] as $point) {
            $lines[] = ['in' => 'key_point', 'text' => (string) $point, 'at_ms' => null];
        }

        foreach ($insights->chapters ?? [] as $chapter) {
            $lines[] = [
                'in' => 'chapter',
                'text' => trim((string) ($chapter['title'] ?? '') . ': ' . (string) ($chapter['summary'] ?? ''), ': '),
                'at_ms' => $chapter['start_ms'] ?? null,
            ];
        }

        $lines[] = ['in' => 'overview', 'text' => (string) $insights->overview, 'at_ms' => null];

        return $lines;
    }

    /**
     * @param array<string, mixed> $match
     * @return array<string, mixed>
     */
    private function marked(array $match, ?int $atMs): array
    {
        return [...$match, 'at_ms' => $atMs, 'minute' => self::timeMark($atMs)];
    }

    /**
     * @param list<string> $words
     */
    private function mentions(string $text, array $words): bool
    {
        $text = Str::lower(Str::ascii($text));

        return array_any($words, static fn (string $word): bool => str_contains($text, Str::ascii($word)));
    }

    /**
     * @param list<string> $words
     */
    private function excerpt(string $text, array $words): string
    {
        $text = Str::squish($text);

        foreach ($words as $word) {
            $excerpt = Str::excerpt($text, $word, ['radius' => self::EXCERPT_RADIUS]);

            if ($excerpt !== null) {
                return $excerpt;
            }
        }

        return Str::limit($text, self::EXCERPT_RADIUS * 2);
    }

    private function like(string $word): string
    {
        return '%' . addcslashes($word, '%_\\') . '%';
    }
}
