<?php

declare(strict_types=1);

namespace App\GraphQL\Inventory\Mutations\Products;

use Illuminate\Auth\Access\AuthorizationException;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Inventory\Attributes\Models\Attributes;
use Kanvas\Inventory\Attributes\Repositories\AttributesRepository;
use Kanvas\Inventory\Products\Actions\AddAttributeAction;
use Kanvas\Inventory\Products\Actions\CreateProductAction;
use Kanvas\Inventory\Products\Actions\DuplicateProductAction;
use Kanvas\Inventory\Products\Actions\RemoveAttributeAction;
use Kanvas\Inventory\Products\Actions\UpdateProductAction;
use Kanvas\Inventory\Products\DataTransferObject\Product as ProductDto;
use Kanvas\Inventory\Products\DataTransferObject\Translate as ProductTranslateDto;
use Kanvas\Inventory\Products\Models\Products as ProductsModel;
use Kanvas\Inventory\Products\Models\ProductsAttributes;
use Kanvas\Inventory\Products\Models\ProductsWarehouses;
use Kanvas\Inventory\Products\Repositories\ProductsRepository;
use Kanvas\Inventory\Status\Repositories\StatusRepository;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Languages\Models\Languages;

class Products
{
    /**
     * create.
     * @todo allow to search only companies with access to the app
     */
    public function create(mixed $root, array $req): ProductsModel
    {
        if (isset($req['input']['status'])) {
            $req['input']['status_id'] = StatusRepository::getById(
                (int) $req['input']['status']['id'],
                auth()->user()->getCurrentCompany()
            )->getId();
        }

        $app = app(Apps::class);

        if (auth()->user()->isAppOwner() && isset($req['input']['company_id'])) {
            $company = Companies::getById($req['input']['company_id']);
        } else {
            $company = auth()->user()->getCurrentCompany();
        }

        $productDto = ProductDto::from(
            request: $req['input'],
            company: $company,
            user: auth()->user(),
            app: $app
        );
        $action = new CreateProductAction(
            $productDto,
            auth()->user()
        );

        return $action->execute();
    }

    /**
     * update.
     */
    public function update(mixed $root, array $req): ProductsModel
    {
        $company = auth()->user()->getCurrentCompany();

        $app = app(Apps::class);

        if (isset($req['input']['status'])) {
            $req['input']['status_id'] = StatusRepository::getById(
                (int) $req['input']['status']['id'],
                $company
            )->getId();
        }

        $product = ProductsRepository::getByIdForWrite((int) $req['id'], $company, auth()->user());

        $req['input']['name'] ??= $product->name;

        $productDto = ProductDto::from(
            request: $req['input'],
            company: $product->company,
            user: auth()->user(),
            app: $app
        );

        $productModel = new UpdateProductAction(
            $product,
            $productDto,
            auth()->user()
        )->execute();

        return $productModel;
    }

    /**
     * delete.
     */
    public function delete(mixed $root, array $req): bool
    {
        $product = ProductsRepository::getByIdForWrite(
            (int) $req['id'],
            auth()->user()->getCurrentCompany(),
            auth()->user()
        );

        Variants::withoutEvents(function () use ($product) {
            foreach ($product->variants as $variant) {
                $variant->delete();
            }
        });

        return $product->delete();
    }

    /**
     * addAttribute.
     */
    public function addAttribute(mixed $root, array $req): ProductsModel
    {
        $product = ProductsRepository::getByIdForWrite(
            (int) $req['id'],
            auth()->user()->getCurrentCompany(),
            auth()->user()
        );
        $attribute = AttributesRepository::getById(
            (int) $req['attribute_id'],
            auth()->user()->getCurrentCompany()
        );
        $action = new AddAttributeAction(
            $product,
            $attribute,
            $req['value']
        );

        return $action->execute();
    }

    public function addAttributeToProduct(mixed $root, array $req): ProductsModel
    {
        $user = auth()->user();
        $company = $user->getCurrentCompany();
        $app = app(Apps::class);
        $input = $req['input'];

        $product = ProductsRepository::getByIdForWrite((int) $req['id'], $company, auth()->user());

        $attribute = Attributes::firstOrCreate(
            [
                'slug' => str_replace(' ', '-', strtolower($input['name'])),
                'apps_id' => $app->getId(),
                'companies_id' => $company->getId(),
            ],
            [
                'name' => $input['name'],
                'users_id' => $user->getId(),
            ]
        );

        return new AddAttributeAction(
            $product,
            $attribute,
            $input['value'],
        )->execute();
    }

    /**
     * removeAttribute.
     */
    public function removeAttribute(mixed $root, array $req): ProductsModel
    {
        $app = app(Apps::class);
        $product = ProductsRepository::getByIdForWrite(
            id: (int) $req['id'],
            company: auth()->user()->getCurrentCompany(),
            user: auth()->user(),
            app: $app
        );
        $attribute = AttributesRepository::getById(
            (int) $req['attribute_id'],
            auth()->user()->getCurrentCompany()
        );
        $action = new RemoveAttributeAction(
            $product,
            $attribute
        );

        return $action->execute();
    }

    /**
     * addWarehouse.
     */
    public function addWarehouse(mixed $root, array $req): ProductsModel
    {
        $app = app(Apps::class);
        $product = ProductsRepository::getByIdForWrite(
            id: (int) $req['id'],
            company: auth()->user()->getCurrentCompany(),
            user: auth()->user(),
            app: $app
        );

        $productWarehouse = ProductsWarehouses::where('products_id', $product->getId())
           ->where('warehouses_id', $req['warehouse_id'])
           ->first();

        if ($productWarehouse === null) {
            $product->warehouses()->attach($req['warehouse_id']);
        }

        return $product;
    }

    /**
     * removeWarehouse.
     */
    public function removeWarehouse(mixed $root, array $req): ProductsModel
    {
        $product = ProductsRepository::getByIdForWrite(
            (int) $req['id'],
            auth()->user()->getCurrentCompany(),
            auth()->user()
        );
        $product->warehouses()->detach($req['warehouse_id']);

        return $product;
    }

    /**
     * addCategory.
     */
    public function addCategory(mixed $root, array $req): ProductsModel
    {
        $product = ProductsRepository::getByIdForWrite(
            (int) $req['id'],
            auth()->user()->getCurrentCompany(),
            auth()->user()
        );
        $product->categories()->attach($req['category_id']);

        return $product;
    }

    /**
     * removeCategory.
     */
    public function removeCategory(mixed $root, array $req): ProductsModel
    {
        $product = ProductsRepository::getByIdForWrite(
            (int) $req['id'],
            auth()->user()->getCurrentCompany(),
            auth()->user()
        );
        $product->categories()->detach($req['category_id']);

        return $product;
    }

    /**
     * update.
     */
    public function updateProductTranslation(mixed $root, array $req): ProductsModel
    {
        $company = auth()->user()->getCurrentCompany();
        $language = Languages::getByCode($req['code']);

        $product = ProductsRepository::getByIdForWrite((int) $req['id'], $company, auth()->user());
        $productTranslateDto = ProductTranslateDto::fromMultiple(
            $req['input'],
            $product->company
        );

        foreach ($productTranslateDto->toArray() as $key => $value) {
            $product->setTranslation($key, $language->code, $value);
            $product->save();
        }

        return $product;
    }

    public function updateProductAttributeTranslation(mixed $root, array $req): ProductsAttributes
    {
        $company = auth()->user()->getCurrentCompany();
        $language = Languages::getByCode($req['code']);
        $attribute = AttributesRepository::getById(
            (int) $req['attribute_id'],
            $company
        );
        $product = ProductsRepository::getByIdForWrite((int) $req['product_id'], $company, auth()->user());

        $productAttribute = $product->attributeValues(
            'attribute_id',
            $attribute->getId()
        )->firstOrFail();
        $value = $req['value'];
        $productAttribute->setTranslation(
            'value',
            $language->code,
            $value
        );
        $productAttribute->save();

        return $productAttribute;
    }

    public function duplicateProduct(mixed $root, array $req): ProductsModel
    {
        $company = auth()->user()->getCurrentCompany();

        $product = ProductsRepository::getById(
            (int) $req['id'],
            $company
        );
        $productModel = (new DuplicateProductAction(
            $product,
            auth()->user()
        ))->execute();

        return $productModel;
    }

    public function publishManagement(mixed $root, array $req): ProductsModel
    {
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        if (! $user->can('is_published', ProductsModel::class) || ! $user->isAdmin()) {
            throw new AuthorizationException('You are not allowed to perform this action');
        }

        $product = ProductsRepository::getById(
            (int) $req['id'],
            $company
        );

        if ($req['is_published']) {
            $product->publish();
            $product->searchable();
        } else {
            $product->unPublish();
            $product->unsearchable();
        }

        return $product;
    }
}
