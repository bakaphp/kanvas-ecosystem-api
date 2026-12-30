<?php

declare(strict_types=1);

namespace App\GraphQL\Intelligence\Subscriptions\AgentRuntime;

use App\GraphQL\Concerns\ChecksSubscriberCompany;
use Illuminate\Http\Request;
use Kanvas\Intelligence\Agents\Models\AgentDeployment;
use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Schema\Types\GraphQLSubscription;
use Nuwave\Lighthouse\Subscriptions\Subscriber;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

class AgentTelemetrySubscription extends GraphQLSubscription
{
    use ChecksSubscriberCompany;

    public function authorize(Subscriber $subscriber, Request $request): bool
    {
        return true;
    }

    public function filter(Subscriber $subscriber, mixed $root): bool
    {
        $deploymentId = $subscriber->args['deployment_id'] ?? null;

        if ($deploymentId === null || (string) ($root['deployment_id'] ?? '') !== (string) $deploymentId) {
            return false;
        }

        $deployment = AgentDeployment::find($deploymentId);

        return $this->subscriberSeesCompany($subscriber, $deployment?->app, $deployment?->company);
    }

    public function resolve(
        mixed $root,
        array $args,
        GraphQLContext $context,
        ResolveInfo $resolveInfo
    ): mixed {
        return $root;
    }
}
