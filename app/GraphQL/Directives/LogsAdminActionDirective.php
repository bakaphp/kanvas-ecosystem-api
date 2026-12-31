<?php

declare(strict_types=1);

namespace App\GraphQL\Directives;

use Baka\Support\IPInfo;
use Baka\Support\Str;
use GraphQL\Language\AST\TypeExtensionNode;
use GraphQL\Type\Definition\Argument;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\NonNull;
use Kanvas\Apps\Enums\AdminCredentialEnum;
use Kanvas\Apps\Models\AdminActionLog;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\Apps;
use Kanvas\Apps\Support\LoggableArguments;
use Kanvas\Auth\AppAccessToken;
use Kanvas\Auth\Exceptions\AuthenticationException;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;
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

Mutations behind `@guardByAppKey` get it from LogAppKeyMutationsListener. On a type, write it before the
guard (`@logsAdminAction @guard`): the last directive of a type runs first, and callers the guard turns
away are not worth a row.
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
                    $this->save($entry, $this->reason($e));

                    throw $e;
                }

                $this->save($entry, $this->reportsFailure($result) ? 'Answered that it did not work' : null);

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
            'arguments' => LoggableArguments::from($args, $this->inputsOf($resolveInfo)),
            'ip' => mb_substr(Str::trimToNull(IPInfo::getClientIp($request)) ?? 'unknown', 0, 45),
            'user_agent' => Str::trimToNull(mb_substr((string) $request->userAgent(), 0, 255)),
            'created_at' => now(),
        ];
    }

    /**
     * A record that cannot be written is reported and never fails the mutation it describes.
     *
     * @param array<string, mixed> $entry
     */
    private function save(array $entry, ?string $error): void
    {
        rescue(fn () => AdminActionLog::create([
            ...$entry,
            'succeeded' => $error === null,
            'error' => $error,
        ]));
    }

    /**
     * @return array<int, string>
     */
    private function inputsOf(ResolveInfo $resolveInfo): array
    {
        return array_values(array_map(
            fn (Argument $argument): string => $argument->name,
            array_filter(
                $resolveInfo->fieldDefinition->args,
                fn (Argument $argument): bool => $argument->getType() instanceof InputObjectType
                    || ($argument->getType() instanceof NonNull
                        && $argument->getType()->getWrappedType() instanceof InputObjectType)
            )
        ));
    }

    private function reportsFailure(mixed $result): bool
    {
        if (! is_array($result)) {
            return $result === false;
        }

        return in_array(false, [$result['success'] ?? null, $result['sent'] ?? null], true);
    }

    /**
     * Other messages can quote what was sent, a line of a config file included, so only their class is kept.
     */
    private function reason(Throwable $error): string
    {
        $quotesNothing = $error instanceof AuthorizationException || $error instanceof AuthenticationException;

        return $quotesNothing ? mb_substr($error->getMessage(), 0, 255) : $error::class;
    }
}
