<?php

declare(strict_types=1);

namespace App\GraphQL\Guild\Subscriptions;

use App\GraphQL\Concerns\ChecksSubscriberCompany;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Schema\Types\GraphQLSubscription;
use Nuwave\Lighthouse\Subscriptions\Subscriber;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

class ImporterJobSubscription extends GraphQLSubscription
{
    use ChecksSubscriberCompany;

    public function authorize(Subscriber $subscriber, Request $request): bool
    {
        return true;
    }

    public function filter(Subscriber $subscriber, mixed $root): bool
    {
        return is_array($root)
            && (string) ($root['jobUuid'] ?? '') === (string) ($subscriber->args['jobUuid'] ?? '')
            && $this->subscriberSeesCompany(
                $subscriber,
                Apps::find($root['apps_id'] ?? 0),
                Companies::find($root['companies_id'] ?? 0)
            );
    }

    public function resolve(
        mixed $root,
        array $args,
        GraphQLContext $context,
        ResolveInfo $resolveInfo
    ): array {
        return Arr::except($root, ['apps_id', 'companies_id']);
    }
}
