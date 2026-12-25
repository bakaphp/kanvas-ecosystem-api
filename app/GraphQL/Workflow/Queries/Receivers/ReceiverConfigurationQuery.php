<?php

declare(strict_types=1);

namespace App\GraphQL\Workflow\Queries\Receivers;

use App\GraphQL\Workflow\Concerns\HidesSecretValues;
use Kanvas\Workflow\Models\ReceiverWebhook;

class ReceiverConfigurationQuery
{
    use HidesSecretValues;

    public function __invoke(ReceiverWebhook $receiver): mixed
    {
        return $this->visibleValues($receiver->configuration);
    }
}
