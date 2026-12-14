<?php

declare(strict_types=1);

namespace Kanvas\Workflow\Models;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Workflow\Factories\ActionFactory;
use Kanvas\Workflow\Traits\CatalogedByHandler;

class WorkflowAction extends BaseModel
{
    use CatalogedByHandler;
    use HasFactory;

    protected $table = 'actions';

    protected $guarded = [];

    /**
     * The catalog row of a `#[WorkflowAction]` class, which a receiver or rule points at.
     */
    public static function forClass(string $class): self
    {
        $action = self::query()->where('model_name', $class)->first();

        if (! $action instanceof self) {
            throw new ValidationException(sprintf(
                'The workflow action %s is not registered — run kanvas:workflow-sync-actions.',
                $class
            ));
        }

        return $action;
    }

    protected static function newFactory(): Factory
    {
        return ActionFactory::new();
    }
}
