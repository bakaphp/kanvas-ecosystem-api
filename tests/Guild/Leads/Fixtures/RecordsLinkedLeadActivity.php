<?php

declare(strict_types=1);

namespace Tests\Guild\Leads\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\KanvasActivity;

/**
 * Stands in for a CRM push: it reads the lead off the message the way they all do.
 */
final class RecordsLinkedLeadActivity extends KanvasActivity
{
    /** @var list<int|null> */
    public static array $leadIds = [];

    public function execute(Model $entity, Apps $app, array $params): array
    {
        self::$leadIds[] = $entity->entity(Lead::class)?->getId();

        return ['message' => 'recorded'];
    }
}
