<?php

declare(strict_types=1);

namespace Kanvas\Social\Topics\Actions;

use Kanvas\Social\Topics\Models\Topic;
use Kanvas\Users\Models\Users;

class AttachEntityToTopic
{
    public function __construct(
        public Topic $topic,
        public string $entityId,
        public string $entityNamespace,
        public Users $user
    ) {
    }

    public function execute(): Topic
    {
        $this->topic->entities()->firstOrCreate([
            'entity_id' => $this->entityId,
            'entity_namespace' => $this->entityNamespace,
        ], [
            'apps_id' => $this->topic->apps_id,
            'companies_id' => $this->topic->companies_id,
            'users_id' => $this->user->getId(),
        ]);

        return $this->topic;
    }
}
