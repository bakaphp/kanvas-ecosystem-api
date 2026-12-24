<?php

declare(strict_types=1);

namespace App\GraphQL\Guild\Subscriptions;

use App\GraphQL\Concerns\ChecksSubscriberCompany;
use Illuminate\Http\Request;
use Kanvas\Guild\Leads\Models\Lead;
use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Schema\Types\GraphQLSubscription;
use Nuwave\Lighthouse\Subscriptions\Subscriber;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

class LeadUpdatedSubscription extends GraphQLSubscription
{
    use ChecksSubscriberCompany;

    public function authorize(Subscriber $subscriber, Request $request): bool
    {
        return true;
    }

    public function filter(Subscriber $subscriber, mixed $root): bool
    {
        return $root instanceof Lead
            && (string) $root->getId() === (string) ($subscriber->args['id'] ?? '')
            && $this->subscriberSeesCompany($subscriber, $root->app, $root->company);
    }

    public function resolve(
        mixed $root,
        array $args,
        GraphQLContext $context,
        ResolveInfo $resolveInfo
    ): Lead {
        return $root;
    }
}
