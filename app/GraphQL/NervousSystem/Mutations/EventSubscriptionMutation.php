<?php

declare(strict_types=1);

namespace App\GraphQL\NervousSystem\Mutations;

use App\GraphQL\Concerns\ResolvesActingContext;
use Baka\Support\Str;
use Kanvas\NervousSystem\Ledger\Actions\SubscribeAgentToEventAction;
use Kanvas\NervousSystem\Ledger\DataTransferObject\EventSubscription as EventSubscriptionData;
use Kanvas\NervousSystem\Ledger\Models\EventSubscription;

class EventSubscriptionMutation
{
    use ResolvesActingContext;

    public function subscribe(mixed $rootValue, array $request): EventSubscription
    {
        $ctx = $this->actingContext();

        return new SubscribeAgentToEventAction(
            EventSubscriptionData::from(
                $ctx->app,
                $ctx->user,
                $ctx->company,
                $request['input']
            ),
        )->execute();
    }

    public function update(mixed $rootValue, array $request): EventSubscription
    {
        $subscription = $this->subscription($request);
        $input = $request['input'];

        if (array_key_exists('instruction', $input)) {
            $subscription->instruction = Str::trimToNull($input['instruction']);
        }

        if (isset($input['is_active'])) {
            $subscription->is_active = (bool) $input['is_active'];
        }

        $subscription->saveOrFail();

        return $subscription;
    }

    public function delete(mixed $rootValue, array $request): bool
    {
        return (bool) $this->subscription($request)->delete();
    }

    private function subscription(array $request): EventSubscription
    {
        $ctx = $this->actingContext();

        /** @var EventSubscription $subscription */
        $subscription = EventSubscription::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);

        return $subscription;
    }
}
