<?php

declare(strict_types=1);

namespace App\GraphQL\Inventory\Mutations\Products;

use Kanvas\Apps\Models\Apps;
use Kanvas\Filesystem\Traits\HasMutationUploadFiles;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\Products\Repositories\ProductsRepository;

class ProductMediaMutation
{
    use HasMutationUploadFiles;

    public function attachFileToProduct(mixed $root, array $request): Products
    {
        $app = app(Apps::class);
        $product = ProductsRepository::getByIdForWrite(
            id: (int) $request['id'],
            company: auth()->user()->getCurrentCompany(),
            user: auth()->user(),
            app: $app
        );

        return $this->uploadFileToEntity(
            model: $product,
            app: $app,
            user: auth()->user(),
            request: $request
        );
    }
}
