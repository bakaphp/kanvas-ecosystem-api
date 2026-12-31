<?php

declare(strict_types=1);

namespace App\Console\Commands\Social;

use Illuminate\Console\Command;
use Kanvas\Companies\Models\Companies;
use Kanvas\ContentEngine\Reviews\Models\CompanyReviewType;
use Kanvas\ContentEngine\Reviews\Models\ReviewType;

/**
 * One-off for Gary Force Acura. The frontend receives this dealer's link through
 * the existing companyReviewTypes GraphQL query as {id, type: {name: "Google"}, link, config: null}.
 */
final class AddGaryForceAcuraGoogleLinkCommand extends Command
{
    private const LINK = 'https://search.google.com/local/writereview?placeid=ChIJWWQmhuh7ZIgR0Em-Xs0T8IM';

    protected $signature = 'kanvas:reviews:add-gary-force-acura-google-link
                            {--dry-run : Preview changes without writing}
                            {--force : Replace a different existing link}';

    protected $description = 'Add the Google review link for Gary Force Acura';

    public function __construct(
        private readonly int $companyId = 12052,
        private readonly int $branchId = 11940,
        private readonly int $reviewTypeId = 1,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $company = Companies::query()->notDeleted()->find($this->companyId, ['id']);
        if (! $company) {
            $this->error("Company {$this->companyId} not found.");

            return self::FAILURE;
        }

        if (! $company->branches()->notDeleted()->whereKey($this->branchId)->exists()) {
            $this->error("Branch {$this->branchId} not found for company {$this->companyId}.");

            return self::FAILURE;
        }

        return new ReviewType()->getConnection()->transaction(
            function (): int {
                // Serialize concurrent runs even when there is no company review row to lock yet.
                $name = ReviewType::query()->whereKey($this->reviewTypeId)->lockForUpdate()->value('name');
                if (strcasecmp((string) $name, 'Google') !== 0) {
                    $this->error("Review type {$this->reviewTypeId} is missing or not named Google.");

                    return self::FAILURE;
                }

                return $this->ensureLink();
            }
        );
    }

    private function ensureLink(): int
    {
        $key = [
            'companies_id' => $this->companyId,
            'companies_branches_id' => $this->branchId,
            'review_types_id' => $this->reviewTypeId,
        ];
        $existing = CompanyReviewType::query()->where($key)->first(['id', 'link']);
        if ($existing?->link === self::LINK) {
            $this->info("Google review link already exists (id: {$existing->id}).");

            return self::SUCCESS;
        }

        if ($existing && ! $this->option('force')) {
            $this->error("Row {$existing->id} has a different link. Use --force to replace it.");

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            $action = $existing ? "update row {$existing->id} with" : 'create';
            $this->info("Would {$action} Google review link: " . self::LINK);
        } elseif ($existing) {
            $existing->newModelQuery()->whereKey($existing->id)->toBase()->update(['link' => self::LINK]);
            $this->info("Updated Google review link (id: {$existing->id}).");
        } else {
            // Avoid the inherited creating hook injecting the CLI's current apps_id.
            $id = CompanyReviewType::query()->insertGetId($key + ['link' => self::LINK, 'config' => null]);
            $this->info("Created Google review link (id: {$id}).");
        }

        return self::SUCCESS;
    }
}
