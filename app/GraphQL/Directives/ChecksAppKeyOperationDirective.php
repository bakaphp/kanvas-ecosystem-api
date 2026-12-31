<?php

declare(strict_types=1);

namespace App\GraphQL\Directives;

use Baka\Support\IPInfo;
use Baka\Support\Str;
use Kanvas\Apps\Actions\CheckAppKeyOperationAction;
use Kanvas\Apps\Enums\AppKeyOperationResultEnum;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Auth\AppAccessToken;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;
use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Schema\Directives\BaseDirective;
use Nuwave\Lighthouse\Schema\RootType;
use Nuwave\Lighthouse\Schema\Values\FieldValue;
use Nuwave\Lighthouse\Support\Contracts\FieldMiddleware;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;
use Override;

class ChecksAppKeyOperationDirective extends BaseDirective implements FieldMiddleware
{
    #[Override]
    public static function definition(): string
    {
        return /** @lang GraphQL */ <<<'GRAPHQL'
"""
Holds an app key to its list of operations: anything else runs with the caller's own login, without
the key, or not at all. Applied to every query and mutation from `lighthouse.field_middleware`; there
is no need to write it in a schema.
"""
directive @checksAppKeyOperation on FIELD_DEFINITION
GRAPHQL;
    }

    #[Override]
    public function handleField(FieldValue $fieldValue): void
    {
        if (! RootType::isRootType($fieldValue->getParentName())) {
            return;
        }

        $fieldValue->wrapResolver(
            fn (callable $resolver) => function (
                mixed $root,
                array $args,
                GraphQLContext $context,
                ResolveInfo $resolveInfo
            ) use ($resolver): mixed {
                $this->check($context, $resolveInfo->fieldName);

                return $resolver($root, $args, $context, $resolveInfo);
            }
        );
    }

    private function check(GraphQLContext $context, string $operation): void
    {
        // An access token is a signed-in person at the console, not the key being used on its own.
        if (! app()->bound(AppKey::class) || app()->bound(AppAccessToken::class)) {
            return;
        }

        $appKey = app(AppKey::class);

        if ($appKey->hasOpenOperations()) {
            return;
        }

        $request = request();

        // With no bearer token the user is the key's owner, put there by the middleware.
        $signedIn = ! empty($request->bearerToken()) && $context->user() !== null;

        $result = new CheckAppKeyOperationAction(
            appKey: $appKey,
            operation: $operation,
            signedIn: $signedIn,
            ip: mb_substr(Str::trimToNull(IPInfo::getClientIp($request)) ?? 'unknown', 0, 45),
            userAgent: $request->userAgent(),
        )->execute();

        if ($result === AppKeyOperationResultEnum::ALLOWED) {
            return;
        }

        if ($result === AppKeyOperationResultEnum::REFUSED) {
            throw new AuthorizationException("This app key cannot be used for {$operation}.");
        }

        // For the rest of the request, so that nothing resolved later runs with the key by accident:
        // a listed operation that comes after this one runs without it too.
        app()->offsetUnset(AppKey::class);
    }
}
