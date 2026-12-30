<?php

declare(strict_types=1);

namespace Tests\Stubs\Workflow;

use Baka\Contracts\AppInterface;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Guild\Leads\Models\Lead;
use Override;

/**
 * Stands in for a CRM note push: records the lead it finds on the message when its turn comes.
 */
class RecordingLinkedLeadActivity extends RecordingActivity
{
    /** @var list<array{entity_id: int, params: array<string, mixed>}> */
    public static array $calls = [];

    #[Override]
    public function execute(Model $entity, AppInterface $app, array $params): array
    {
        return parent::execute($entity, $app, ['lead_id' => $entity->entity(Lead::class)?->getId()]);
    }
}
