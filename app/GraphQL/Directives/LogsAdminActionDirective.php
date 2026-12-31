<?php

declare(strict_types=1);

namespace App\GraphQL\Directives;

use Baka\Support\IPInfo;
use Baka\Support\Str;
use GraphQL\Error\ClientAware;
use GraphQL\Language\AST\TypeExtensionNode;
use Kanvas\Apps\Enums\AdminCredentialEnum;
use Kanvas\Apps\Models\AdminActionLog;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\Apps;
use Kanvas\Apps\Support\LoggableArguments;
use Kanvas\Auth\AppAccessToken;
use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Schema\AST\ASTHelper;
use Nuwave\Lighthouse\Schema\AST\DocumentAST;
use Nuwave\Lighthouse\Schema\Directives\BaseDirective;
use Nuwave\Lighthouse\Schema\Values\FieldValue;
use Nuwave\Lighthouse\Support\Contracts\FieldMiddleware;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;
use Nuwave\Lighthouse\Support\Contracts\TypeExtensionManipulator;
use Override;
use Throwable;

class LogsAdminActionDirective extends BaseDirective implements FieldMiddleware, TypeExtensionManipulator
{
    #[Override]
    public static function definition(): string
    {
        return /** @lang GraphQL */ <<<'GRAPHQL'
"""
Keeps a record of who ran this mutation, with which credential, from where, and whether it worked.

On a type, write it before the guard (`@logsAdminAction @guardByAppKey`): the last directive of a type
runs first, and callers the guard turns away are not worth a row.
"""
directive @logsAdminAction on FIELD_DEFINITION | OBJECT
GRAPHQL;
    }

    #[Override]
    public function manipulateTypeExtension(DocumentAST &$documentAST, TypeExtensionNode &$typeExtension): void
    {
        ASTHelper::addDirectiveToFields($this->directiveNode, $typeExtension);
    }

    #[Override]
    public function handleField(FieldValue $fieldValue): void
    {
        $fieldValue->wrapResolver(
            fn (callable $resolver) => function (
                mixed $root,
                array $args,
                GraphQLContext $context,
                ResolveInfo $resolveInfo
            ) use ($resolver): mixed {
                // Taken before the mutation runs, which may sign the person out or switch the app.
                $entry = $this->describe($args, $context, $resolveInfo);

                try {
                    $result = $resolver($root, $args, $context, $resolveInfo);
                } catch (Throwable $e) {
                    $this->save($entry, $e);

                    throw $e;
                }

                $this->save($entry);

                return $result;
            }
        );
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function describe(array $args, GraphQLContext $context, ResolveInfo $resolveInfo): array
    {
        $request = request();
        $appKey = app()->bound(AppKey::class) ? app(AppKey::class) : null;
        $userAgent = Str::trimToNull($request->userAgent());

        return [
            'apps_id' => app(Apps::class)->getId(),
            'users_id' => $context->user()?->getAuthIdentifier(),
            'client_id' => $appKey?->client_id,
            'credential' => match (true) {
                app()->bound(AppAccessToken::class) => AdminCredentialEnum::ACCESS_TOKEN,
                $appKey !== null => AdminCredentialEnum::APP_KEY,
                default => AdminCredentialEnum::LOGIN,
            },
            'action' => $resolveInfo->fieldName,
            'arguments' => LoggableArguments::from($args),
            'ip' => mb_substr(Str::trimToNull(IPInfo::getClientIp($request)) ?? 'unknown', 0, 45),
            'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 255),
            'created_at' => now(),
        ];
    }

    /**
     * A record that cannot be written is reported and never fails the mutation it describes.
     *
     * @param array<string, mixed> $entry
     */
    private function save(array $entry, ?Throwable $error = null): void
    {
        rescue(fn () => AdminActionLog::create([
            ...$entry,
            'succeeded' => $error === null,
            'error' => $error === null ? null : $this->reason($error),
        ]));
    }

    /**
     * Only a message the caller was shown anyway; any other can quote a query or a credential.
     */
    private function reason(Throwable $error): string
    {
        return mb_substr(
            $error instanceof ClientAware && $error->isClientSafe() ? $error->getMessage() : $error::class,
            0,
            255
        );
    }
}
