<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Actions;

use Baka\Contracts\AppInterface;
use Illuminate\Support\Carbon;
use Kanvas\Notifications\Models\EmailSuppression;

class LiftEmailSuppressionAction
{
    public function __construct(
        private readonly AppInterface $app,
        private readonly string $email,
    ) {
    }

    public function execute(): bool
    {
        $suppression = EmailSuppression::query()
            ->fromApp($this->app->getId())
            ->where('email', EmailSuppression::normalizeEmail($this->email))
            ->notDeleted()
            ->first();

        if ($suppression === null) {
            return false;
        }

        $suppression->is_deleted = true;
        $suppression->lifted_at = Carbon::now();

        return $suppression->saveOrFail();
    }
}
