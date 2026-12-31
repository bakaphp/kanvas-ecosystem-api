<?php

declare(strict_types=1);

namespace App\GraphQL\Listeners;

use GraphQL\Language\AST\DirectiveNode;
use GraphQL\Language\AST\FieldDefinitionNode;
use GraphQL\Language\AST\NodeList;
use GraphQL\Language\Parser;
use Nuwave\Lighthouse\Events\ManipulateAST;
use Nuwave\Lighthouse\Schema\AST\ASTHelper;
use Nuwave\Lighthouse\Schema\RootType;

/**
 * Puts `@logsAdminAction` on every mutation behind `@guardByAppKey`, so a new one is logged by default.
 */
class LogAppKeyMutationsListener
{
    /**
     * Mutations the machines behind an app key run all day; a row for each would bury the rest.
     */
    public const array NOT_LOGGED = [
        'createCities',
        'updateCities',
        'deleteCities',
        'createCountry',
        'updateCountry',
        'deleteCountry',
        'createState',
        'updateState',
        'deleteState',
        'runVoiceAgentTool',
        'captureVoiceLead',
        'recordVoiceTranscript',
        'recordRequestedCallStatus',
        'publicAgentChat',
        'generateCheckoutSession',
        'sendOrderEmail',
        'orderChangeCustomer',
    ];

    public function handle(ManipulateAST $event): void
    {
        foreach ($event->documentAST->types[RootType::MUTATION]->fields ?? [] as $field) {
            if ($this->shouldLog($field)) {
                $field->directives = $this->withLogAfterGuard($field->directives);
            }
        }
    }

    private function shouldLog(FieldDefinitionNode $field): bool
    {
        return ASTHelper::hasDirective($field, 'guardByAppKey')
            && ! ASTHelper::hasDirective($field, 'logsAdminAction')
            && ! in_array($field->name->value, self::NOT_LOGGED, true);
    }

    /**
     * Directives run in order: callers the guard turns away are not worth a row, while a refusal by
     * anything after it is.
     *
     * @param NodeList<DirectiveNode> $directives
     *
     * @return NodeList<DirectiveNode>
     */
    private function withLogAfterGuard(NodeList $directives): NodeList
    {
        $ordered = [];

        foreach ($directives as $directive) {
            $ordered[] = $directive;

            if ($directive->name->value === 'guardByAppKey') {
                $ordered[] = Parser::directive('@logsAdminAction');
            }
        }

        return new NodeList($ordered);
    }
}
