<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Intras\Actions;

use Baka\Contracts\AppInterface;
use Closure;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Intras\Client;
use Kanvas\Connectors\Intras\Enums\CustomFieldEnum;
use Kanvas\Connectors\Intras\Support\LegacyIdMap;
use Kanvas\Connectors\Intras\Support\ParticipantPhotos;
use Kanvas\Guild\Customers\Models\People;

/**
 * Link SIPGO photos onto People already imported, without re-running the whole participants pull.
 */
class BackfillParticipantPhotosFromIntrasAction
{
    public function __construct(
        protected AppInterface $app,
        protected Companies $company,
        protected ?int $limit = null,
        protected bool $dryRun = false,
        protected ?Closure $onProgress = null,
    ) {
    }

    /**
     * @return array{scanned: int, with_photo: int, linked: int}
     */
    public function execute(): array
    {
        $client = new Client($this->app);
        $participantIdMap = LegacyIdMap::load(People::class, CustomFieldEnum::INTRAS_PARTICIPANT_ID, $this->company);

        if ($this->limit !== null) {
            $participantIdMap = array_slice($participantIdMap, 0, $this->limit, true);
        }

        $result = ['scanned' => 0, 'with_photo' => 0, 'linked' => 0];

        foreach (array_chunk($participantIdMap, 500, true) as $chunk) {
            $result['scanned'] += count($chunk);
            $photos = ParticipantPhotos::load($client, array_keys($chunk));
            $result['with_photo'] += count($photos);

            if ($photos !== [] && ! $this->dryRun) {
                $result['linked'] += $this->link($photos, $chunk);
            }

            if ($this->onProgress !== null) {
                ($this->onProgress)($result);
            }
        }

        return $result;
    }

    /**
     * @param array<int, string> $photos    participants.id => file_url
     * @param array<int, int>    $peopleIds participants.id => peoples.id
     */
    protected function link(array $photos, array $peopleIds): int
    {
        $people = People::query()
            ->whereIn('id', array_values(array_intersect_key($peopleIds, $photos)))
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->get()
            ->keyBy(fn (People $person) => $person->getId());

        $linked = 0;

        foreach ($photos as $participantId => $url) {
            $person = $people[$peopleIds[$participantId]] ?? null;

            if ($person === null) {
                continue;
            }

            // A backfill is an import, not an edit: the SIPGO sync rules must not fire.
            $person->disableWorkflows();

            if (ParticipantPhotos::attach($person, $url)) {
                $linked++;
            }
        }

        return $linked;
    }
}
