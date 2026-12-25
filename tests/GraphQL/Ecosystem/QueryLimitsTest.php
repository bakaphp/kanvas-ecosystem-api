<?php

declare(strict_types=1);

namespace Tests\GraphQL\Ecosystem;

use GraphQL\Type\Introspection;
use Tests\TestCase;

final class QueryLimitsTest extends TestCase
{
    public function testAQueryThatNestsTooDeepIsRefused(): void
    {
        $query = '{ products(first: 1) { data { '
            . str_repeat('variants { product { ', 8) . 'id' . str_repeat(' } }', 8) . ' } } }';

        $this->assertStringContainsString('Max query depth', (string) $this->graphQL($query)->json('errors.0.message'));
    }

    public function testAPageAboveTheLimitIsRefused(): void
    {
        $this->assertStringContainsString(
            'Maximum number of 2000',
            (string) $this->graphQL('{ products(first: 2001) { data { id } } }')->json('errors.0.message')
        );
        $this->graphQL('{ systemModules: roles(first: 2000) { data { id } } }')->assertGraphQLErrorFree();
    }

    public function testSchemaToolsStillWork(): void
    {
        $this->graphQL(Introspection::getIntrospectionQuery())->assertGraphQLErrorFree();
    }
}
