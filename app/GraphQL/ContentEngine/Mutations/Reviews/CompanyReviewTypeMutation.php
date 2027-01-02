<?php

declare(strict_types=1);

namespace App\GraphQL\ContentEngine\Mutations\Reviews;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Companies\Models\Companies;
use Kanvas\ContentEngine\Reviews\Actions\UpsertCompanyReviewTypeAction;
use Kanvas\ContentEngine\Reviews\DataTransferObject\CompanyReviewType as CompanyReviewTypeData;
use Kanvas\ContentEngine\Reviews\Models\CompanyReviewType;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;

class CompanyReviewTypeMutation
{
    use ResolvesActingContext;

    public function upsert(mixed $rootValue, array $request): CompanyReviewType
    {
        $ctx = $this->actingContext();
        $input = $request['input'];
        $company = Companies::getById($input['companies_id']);
        $company->hasCompanyPermission($ctx->user, $ctx->app);

        if ($company->getId() !== $ctx->company->getId() && ! $ctx->user->isOwnerOf($ctx->app)) {
            throw new AuthorizationException('Only the application owner can administer another company.');
        }

        $data = CompanyReviewTypeData::from(
            $ctx->app,
            $ctx->user,
            $company,
            $input
        );

        return new UpsertCompanyReviewTypeAction($data)->execute();
    }
}
