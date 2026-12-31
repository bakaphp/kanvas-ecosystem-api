<?php

declare(strict_types=1);

namespace Kanvas\ContentEngine\Reviews\DataTransferObject;

use Baka\Contracts\AppInterface;
use Baka\Users\Contracts\UserInterface;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\ContentEngine\Reviews\Models\ReviewType;
use Spatie\LaravelData\Data;

class CompanyReviewType extends Data
{
    public function __construct(
        public readonly AppInterface $app,
        public readonly UserInterface $user,
        public readonly Companies $company,
        public readonly CompaniesBranches $branch,
        public readonly ReviewType $type,
        public readonly string $link,
        public readonly mixed $config,
        public readonly bool $hasConfig,
    ) {
    }

    public static function fromMultiple(
        AppInterface $app,
        UserInterface $user,
        Companies $company,
        array $input,
    ): self {
        // The company relationship stays strict even when an app key widens fromCompany().
        $branch = $company->branches()->notDeleted()->findOrFail($input['companies_branches_id']);
        $type = new ReviewType();
        $schema = $type->getConnection()->getSchemaBuilder();
        $typeApp = $schema->hasColumn($type->getTable(), 'apps_id') ? $app : null;

        return new self(
            app: $app,
            user: $user,
            company: $company,
            branch: $branch,
            type: ReviewType::getById($input['review_types_id'], $typeApp),
            link: trim($input['link']),
            config: $input['config'] ?? null,
            hasConfig: array_key_exists('config', $input),
        );
    }
}
