<?php

declare(strict_types=1);

namespace App\GraphQL\Workflow\Queries\Receivers;

use App\GraphQL\Workflow\Concerns\HidesSecretValues;
use Kanvas\Workflow\Models\ReceiverWebhookCall;

class ReceiverCallHeadersQuery
{
    use HidesSecretValues;

    public function __invoke(ReceiverWebhookCall $call): mixed
    {
        return $this->visibleValues($call->headers);
    }
}
