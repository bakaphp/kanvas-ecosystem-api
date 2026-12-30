<?php

declare(strict_types=1);

namespace App\GraphQL\Inventory\Mutations\Variants;

use App\GraphQL\Concerns\SyncsEntityRelatedInput;
use Kanvas\Companies\Repositories\CompaniesRepository;
use Kanvas\Inventory\Attributes\Repositories\AttributesRepository;
use Kanvas\Inventory\Channels\Repositories\ChannelRepository;
use Kanvas\Inventory\Channels\Services\ChannelService;
use Kanvas\Inventory\Status\Repositories\StatusRepository;
use Kanvas\Inventory\Variants\Actions\AddAttributeAction;
use Kanvas\Inventory\Variants\Actions\AddToWarehouseAction as AddToWarehouse;
use Kanvas\Inventory\Variants\Actions\CreateVariantsAction;
use Kanvas\Inventory\Variants\Actions\DeleteVariantsAction;
use Kanvas\Inventory\Variants\Actions\RemoveAttributeAction;
use Kanvas\Inventory\Variants\Actions\UpdateVariantsAction;
use Kanvas\Inventory\Variants\DataTransferObject\Translate as VariantTranslateDto;
use Kanvas\Inventory\Variants\DataTransferObject\VariantChannel;
use Kanvas\Inventory\Variants\DataTransferObject\Variants as VariantDto;
use Kanvas\Inventory\Variants\DataTransferObject\VariantsWarehouses;
use Kanvas\Inventory\Variants\Models\Variants as VariantModel;
use Kanvas\Inventory\Variants\Models\VariantsAttributes;
use Kanvas\Inventory\Variants\Models\VariantsChannels;
use Kanvas\Inventory\Variants\Models\VariantsWarehouses as ModelsVariantsWarehouses;
use Kanvas\Inventory\Variants\Repositories\VariantsRepository;
use Kanvas\Inventory\Variants\Services\VariantService;
use Kanvas\Inventory\Warehouses\Models\Warehouses;
use Kanvas\Inventory\Warehouses\Repositories\WarehouseRepository;
use Kanvas\Inventory\Warehouses\Services\WarehouseService;
use Kanvas\Languages\Models\Languages;

class Variants
{
    use SyncsEntityRelatedInput;

    /**
     * create.
     */
    public function create(mixed $root, array $req): VariantModel
    {
        if (isset($req['input']['status'])) {
            $req['input']['status_id'] = StatusRepository::getById(
                (int) $req['input']['status']['id'],
                auth()->user()->getCurrentCompany()
            )->getId();
        }

        $variantDto = VariantDto::viaRequest($req['input'], auth()->user());
        $action = new CreateVariantsAction($variantDto, auth()->user());
        $variantModel = $action->execute();
        $company = $variantDto->product->company;

        if (isset($req['input']['attributes'])) {
            $variantModel->addAttributes(auth()->user(), $req['input']['attributes']);
        }

        if (isset($req['input']['warehouses'])) {
            foreach ($req['input']['warehouses'] as $warehouseData) {
                $warehouse = WarehouseRepository::getById((int) $warehouseData['id'], $company);

                WarehouseService::addToWarehouses(
                    $variantModel,
                    $warehouse,
                    $company,
                    $warehouseData
                );
            }
        } else {
            $warehouse = Warehouses::getDefault($company);

            WarehouseService::addToWarehouses(
                $variantModel,
                $warehouse,
                $company,
                []
            );
        }

        if (! empty($variantDto->files)) {
            foreach ($variantDto->files as $file) {
                $variantModel->addFileFromUrl($file['url'], $file['name']);
            }
        }

        if (isset($req['input']['channels'])) {
            foreach ($req['input']['channels'] as $variantChannel) {
                $warehouse = WarehouseRepository::getById((int) $variantChannel['warehouses_id']);
                $channel = ChannelRepository::getByIdOrGlobal((int) $variantChannel['channels_id'], $company);
                $variantChannelDto = VariantChannel::from($variantChannel);

                VariantService::addVariantChannel(
                    $variantModel,
                    $warehouse,
                    $channel,
                    $variantChannelDto
                );
            }
        }

        self::syncTagsAndReindex($variantModel, $req['input']);

        $variantModel->products->searchable();

        return $variantModel;
    }

    /**
     * update.
     */
    public function update(mixed $root, array $req): VariantModel
    {
        $company = auth()->user()->getCurrentCompany();
        if (isset($req['input']['status'])) {
            $req['input']['status_id'] = StatusRepository::getById((int) $req['input']['status']['id'], $company)->getId();
        }

        $variant = VariantsRepository::getByIdForWrite((int) $req['id'], $company, auth()->user());
        $req['input']['products_id'] = $variant->product->getId();
        $variantDto = VariantDto::viaRequest($req['input'], auth()->user());
        $variantModel = new UpdateVariantsAction($variant, $variantDto, auth()->user())->execute();

        if (isset($req['input']['attributes'])) {
            $variantModel->addAttributes(auth()->user(), $req['input']['attributes']);
        }

        if (isset($req['input']['warehouses'])) {
            WarehouseService::updateWarehouseVariant($variantModel, auth()->user(), $req['input']['warehouses']);
        }

        if (isset($req['input']['channels'])) {
            ChannelService::updateChannelVariant($variantModel, $req['input']['channels']);
        }

        self::syncTagsAndReindex($variantModel, $req['input']);

        $variantModel->products->searchable();

        return $variantModel;
    }

    /**
     * delete.
     */
    public function delete(mixed $root, array $req): bool
    {
        $variant = VariantsRepository::getByIdForWrite(
            id: (int) $req['id'],
            company: auth()->user()->getCurrentCompany(),
            user: auth()->user()
        );

        CompaniesRepository::userAssociatedToCompany(
            $variant->company,
            auth()->user()
        );

        return new DeleteVariantsAction($variant, auth()->user())->execute();
    }

    /**
     * addToWarehouse.
     */
    public function addToWarehouse(mixed $root, array $req): VariantModel
    {
        $company = auth()->user()->getCurrentCompany();
        $variant = VariantsRepository::getByIdForWrite((int) $req['id'], $company, auth()->user());

        $warehouse = WarehouseRepository::getById((int) $req['input']['id']);
        if (isset($req['input']['status'])) {
            $req['input']['status_id'] = StatusRepository::getById((int) $req['input']['status']['id'], $company)->getId();
        }
        $variantWarehouses = VariantsWarehouses::viaRequest($variant, $warehouse, $req['input']);

        new AddToWarehouse(
            $variant,
            $warehouse,
            $variantWarehouses
        )->execute();

        return $variant;
    }

    /**
     * updateVariantInWarehouse.
     */
    public function updateVariantInWarehouse(mixed $root, array $req): VariantModel
    {
        $company = auth()->user()->getCurrentCompany();

        $variant = VariantsRepository::getByIdForWrite((int) $req['id'], $company, auth()->user());
        $warehouse = WarehouseRepository::getById((int) $req['input']['id'], $company);

        return VariantService::updateWarehouseVariant($variant, $warehouse, $req['input']);
    }

    /**
     * removeToWarehouse.
     */
    public function removeToWarehouse(mixed $root, array $req): VariantModel
    {
        $company = auth()->user()->getCurrentCompany();

        $variant = VariantsRepository::getByIdForWrite((int) $req['id'], $company, auth()->user());
        $warehouse = WarehouseRepository::getById($req['warehouse_id'], $company);

        WarehouseService::removeVariantWarehouses($variant, $warehouse, auth()->user());

        return $variant;
    }

    /**
     * addAttribute.
     */
    public function addAttribute(mixed $root, array $req): VariantModel
    {
        $variant = VariantsRepository::getByIdForWrite(
            id: (int) $req['id'],
            company: auth()->user()->getCurrentCompany(),
            user: auth()->user()
        );

        $attribute = AttributesRepository::getById((int) $req['attributes_id']);
        new AddAttributeAction($variant, $attribute, $req['input']['value'])->execute();

        return $variant;
    }

    public function removeAttribute(mixed $root, array $req): VariantModel
    {
        $variant = VariantsRepository::getByIdForWrite(
            id: (int) $req['id'],
            company: auth()->user()->getCurrentCompany(),
            user: auth()->user()
        );
        $attribute = AttributesRepository::getById((int) $req['attributes_id']);

        return new RemoveAttributeAction($variant, $attribute)->execute();
    }

    /**
     * addToChannel.
     */
    public function addToChannel(mixed $root, array $req): VariantModel
    {
        $company = auth()->user()->getCurrentCompany();
        $variant = VariantsRepository::getByIdForWrite((int) $req['variants_id'], $company, auth()->user());
        $warehouse = WarehouseRepository::getById((int) $req['warehouses_id']);
        $channel = ChannelRepository::getByIdOrGlobal((int) $req['channels_id'], $company);
        $variantChannelDto = VariantChannel::from($req['input']);

        VariantService::addVariantChannel(
            $variant,
            $warehouse,
            $channel,
            $variantChannelDto
        );

        return $variant;
    }

    /**
     * update variant In channels.
     */
    public function updateVariantInChannel(mixed $root, array $req)
    {
        $company = auth()->user()->getCurrentCompany();
        $variant = VariantsRepository::getByIdForWrite((int) $req['variants_id'], $company, auth()->user());
        $warehouse = WarehouseRepository::getById((int) $req['warehouses_id'], $company);
        $channel = ChannelRepository::getByIdOrGlobal((int) $req['channels_id'], $company);

        $variantChannel = VariantsChannels::where('products_variants_id', $variant->getId())
            ->where('warehouses_id', $warehouse->getId())
            ->where('channels_id', $channel->getId())
            ->firstOrFail();

        VariantService::updateVariantChannel(
            $variantChannel,
            $req['input']
        );

        return $variant;
    }

    /**
     * @todo Remove and use softdelete.
     * removeChannel.
     * @todo Use softdelete and cascade softdelete and remove detach
     */
    public function removeChannel(mixed $root, array $req): VariantModel
    {
        $company = auth()->user()->getCurrentCompany();
        $variant = VariantsRepository::getByIdForWrite((int) $req['variants_id'], $company, auth()->user());
        $warehouse = WarehouseRepository::getById((int) $req['warehouses_id']);
        $variantWarehouses = ModelsVariantsWarehouses::where('products_variants_id', $variant->getId())
            ->where('warehouses_id', $warehouse->getId())
            ->firstOrFail();
        $channel = ChannelRepository::getByIdOrGlobal((int) $req['channels_id'], $company);
        $variantWarehouses->channels()->where('id', $channel->getId())->detach($channel->id);

        return $variant;
    }

    /**
     * update.
     */
    public function updateVariantTranslation(mixed $root, array $req): VariantModel
    {
        $company = auth()->user()->getCurrentCompany();
        $language = Languages::getByCode($req['code']);

        $variant = VariantsRepository::getByIdForWrite((int) $req['id'], $company, auth()->user());
        $variantTranslateDto = VariantTranslateDto::fromMultiple($req['input'], $variant->company);

        foreach ($variantTranslateDto->toArray() as $key => $value) {
            $variant->setTranslation($key, $language->code, $value);
            $variant->save();
        }

        return $variant;
    }

    public function updateVariantAttributeTranslation(mixed $root, array $req): VariantsAttributes
    {
        $company = auth()->user()->getCurrentCompany();
        $language = Languages::getByCode($req['code']);
        $attribute = AttributesRepository::getById((int) $req['attribute_id'], $company);
        $variant = VariantsRepository::getByIdForWrite((int) $req['variant_id'], $company, auth()->user());

        $variantAttribute = $variant->attributeValues('attribute_id', $attribute->getId())->firstOrFail();
        $value = $req['value'];
        $variantAttribute->setTranslation('value', $language->code, $value);
        $variantAttribute->save();

        return $variantAttribute;
    }

    /**
     * Attaching tags doesn't touch the variant row, so Scout's save hook never fires —
     * re-index by hand or the tags never reach the variant document.
     */
    private static function syncTagsAndReindex(VariantModel $variant, array $input): void
    {
        if (! array_key_exists('tags', $input)) {
            return;
        }

        self::syncTags($variant, $input);
        $variant->searchable();
    }
}
