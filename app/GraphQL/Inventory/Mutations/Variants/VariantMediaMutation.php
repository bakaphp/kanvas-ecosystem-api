<?php

declare(strict_types=1);

namespace App\GraphQL\Inventory\Mutations\Variants;

use Kanvas\Apps\Models\Apps;
use Kanvas\Filesystem\Traits\HasMutationUploadFiles;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Inventory\Variants\Repositories\VariantsRepository;

class VariantMediaMutation
{
    use HasMutationUploadFiles;

    public function attachFileToVariant(mixed $root, array $request): Variants
    {
        $app = app(Apps::class);
        $variant = VariantsRepository::getByIdForWrite(
            id: (int) $request['id'],
            company: auth()->user()->getCurrentCompany(),
            user: auth()->user(),
            app: $app
        );

        return $this->uploadFileToEntity(
            model: $variant,
            app: $app,
            user: auth()->user(),
            request: $request
        );
    }
}
