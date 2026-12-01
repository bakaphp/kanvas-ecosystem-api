<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Knowledge\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Knowledge\DataTransferObject\KnowledgeScope;
use Kanvas\Intelligence\Knowledge\Services\KnowledgeComponents;

/**
 * Drops company knowledge sources (a document by uuid, pages by URL) from the index.
 */
final class PruneCompanyKnowledgeJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public const string QUEUE = 'onboarding';

    public function __construct(
        public readonly Apps $app,
        public readonly Companies $company,
        public readonly string $sourceType,
        /** @var list<string> */
        public readonly array $sourceNames,
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);

        if (! KnowledgeComponents::knowledgeEnabled($this->app)) {
            return;
        }

        $store = KnowledgeComponents::store($this->app);
        $scope = KnowledgeScope::forTenant($this->app->getId(), $this->company->getId());
        foreach ($this->sourceNames as $sourceName) {
            $store->deleteBySource($scope, $this->sourceType, $sourceName);
        }
    }
}
