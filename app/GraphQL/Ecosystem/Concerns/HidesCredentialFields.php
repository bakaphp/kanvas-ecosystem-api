<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Concerns;

use App\GraphQL\Concerns\ResolvesActingContext;
use Baka\Contracts\HashTableInterface;
use Baka\Support\SecretSetting;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Souk\Orders\Models\Order;

trait HidesCredentialFields
{
    use ResolvesActingContext;

    protected function readableField(Model $entity, string $name): mixed
    {
        return match (true) {
            $entity instanceof HashTableInterface => $entity->getReadableSetting($name),
            method_exists($entity, 'get') => $this->visibleField($entity::class, $name, $entity->get($name)),
            default => null,
        };
    }

    protected function readableFields(Model $entity): array
    {
        if ($entity instanceof HashTableInterface) {
            return $entity->getReadableSettings();
        }

        $fields = method_exists($entity, 'getAll') ? $entity->getAll() : [];

        foreach ($fields as $name => $value) {
            $fields[$name] = $this->visibleField($entity::class, (string) $name, $value);
        }

        return $fields;
    }

    /**
     * An order's token is its buyer's, whose app needs it to finish the payment.
     */
    protected function visibleField(string $modelName, string $name, mixed $value): mixed
    {
        $isHidden = $modelName !== Order::class
            && SecretSetting::isCredentialField($name, $value)
            && ! $this->mayReadCredentials();

        return $isHidden ? null : $value;
    }
}
