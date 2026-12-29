<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Notes\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\HumanResources\Meetings\Notes\Models\MeetingActionItem;
use Kanvas\HumanResources\Meetings\Notes\Models\MeetingInsight;
use Kanvas\HumanResources\Meetings\Transcripts\Models\MeetingTranscript;

class SaveMeetingInsightsAction
{
    /**
     * Two wordings of one action item this alike (percent) are the same item.
     */
    private const float SAME_ITEM_PERCENT = 80.0;

    /**
     * @param array $insights as `MeetingInsightsReply::parse()` returns them
     */
    public function __construct(
        protected readonly MeetingTranscript $transcript,
        protected readonly array $insights,
    ) {
    }

    /**
     * One set of insights per meeting, rewritten by a later transcript version. Action items are
     * matched to the ones already there by their wording, so one a person ticked off or edited keeps
     * its row, its state and what they typed; one they touched that the new notes no longer mention
     * is kept too, and the untouched rest is replaced. Null when a newer transcript version exists.
     */
    public function execute(): ?MeetingInsight
    {
        return DB::connection('hr')->transaction(function (): ?MeetingInsight {
            $meeting = $this->transcript->meeting->lockForWrite();

            // Under the lock: a newer version that finished while this one was being written keeps its report.
            if ((int) $meeting->transcripts()->max('version') > $this->transcript->version) {
                return null;
            }
            $insight = MeetingInsight::query()->updateOrCreate(
                ['meetings_id' => $meeting->getId()],
                [
                    'meeting_transcripts_id' => $this->transcript->getId(),
                    ...collect($this->insights)->except('action_items')->all(),
                ]
            );

            $existing = MeetingActionItem::query()->where('meetings_id', $meeting->getId())->get()->keyBy('id');

            foreach ($this->insights['action_items'] as $position => $item) {
                $match = $this->sameItem($item['text'], $existing->all());
                $existing->forget($match?->getId());
                $row = $match ?? new MeetingActionItem(['meetings_id' => $meeting->getId()]);
                $row->position = $position;

                if (! $row->is_edited_by_user) {
                    $row->fill($item);
                }

                $row->saveOrFail();
            }

            $existing
                // One that became a card on a board was touched too: the card points back at it.
                ->reject(
                    fn (MeetingActionItem $item): bool => $item->is_done
                        || $item->is_edited_by_user
                        || $item->plan_id !== null
                )
                ->each(fn (MeetingActionItem $item) => $item->delete());

            return $insight;
        });
    }

    /**
     * @param array<int, MeetingActionItem> $candidates
     */
    private function sameItem(string $text, array $candidates): ?MeetingActionItem
    {
        $best = null;
        $bestPercent = self::SAME_ITEM_PERCENT;

        foreach ($candidates as $candidate) {
            similar_text(mb_strtolower($text), mb_strtolower($candidate->text), $percent);

            if ($percent >= $bestPercent) {
                $best = $candidate;
                $bestPercent = $percent;
            }
        }

        return $best;
    }
}
