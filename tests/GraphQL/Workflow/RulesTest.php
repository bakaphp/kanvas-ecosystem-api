<?php

declare(strict_types=1);

namespace Tests\GraphQL\Workflow;

use Kanvas\Apps\Models\Apps;
use Kanvas\Enums\AppEnums;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Rules\Models\Action;
use Kanvas\Workflow\Rules\Models\Rule;
use Kanvas\Workflow\Rules\Models\RuleType;
use Tests\TestCase;
use Throwable;

class RulesTest extends TestCase
{
    private function getAppKeyHeader(): array
    {
        $app = app(Apps::class);

        return [
            AppEnums::KANVAS_APP_KEY_HEADER->getValue() => $app->keys()->first()->client_secret_id,
        ];
    }

    private function getRuleType(): RuleType
    {
        try {
            return RuleType::getByName(WorkflowEnum::CREATED->value);
        } catch (Throwable) {
            return RuleType::factory()->create();
        }
    }

    private function getSystemModuleId(): int
    {
        return SystemModulesRepository::getByModelName(Lead::class)->getId();
    }

    private function getWorkflowAction(): Action
    {
        return Action::first() ?? Action::factory()->create();
    }

    public function testGetRules(): void
    {
        Rule::factory()->create();

        $this->graphQL('
            query {
                rules {
                    data {
                        id
                        name
                        description
                        pattern
                        is_async
                        type {
                            id
                            name
                        }
                        conditions {
                            id
                            attribute_name
                            operator
                            value
                        }
                        workflowActions {
                            id
                            weight
                        }
                        apps_id
                        created_at
                        updated_at
                    }
                }
            }')
            ->assertSuccessful()
            ->assertJsonStructure(['data' => ['rules' => ['data' => [['id', 'name', 'created_at', 'updated_at']]]]]);
    }

    public function testGetRulesWithNullUpdatedAt(): void
    {
        $rule = Rule::factory()->create();
        Rule::query()->whereKey($rule->getId())->toBase()->update(['updated_at' => null]);

        $this->graphQL('
            query ($where: QueryRulesWhereWhereConditions) {
                rules(where: $where) {
                    data {
                        id
                        updated_at
                    }
                }
            }', [
            'where' => [
                'column' => 'ID',
                'operator' => 'EQ',
                'value' => $rule->getId(),
            ],
        ])
            ->assertSuccessful()
            ->assertJsonMissingPath('errors')
            ->assertJsonPath('data.rules.data.0.id', (string) $rule->getId())
            ->assertJsonPath('data.rules.data.0.updated_at', null);
    }

    public function testGetRuleTypes(): void
    {
        $this->graphQL('
            query {
                ruleTypes {
                    data {
                        id
                        name
                    }
                }
            }')
            ->assertSuccessful()
            ->assertJsonStructure(['data' => ['ruleTypes' => ['data' => [['id', 'name']]]]]);
    }

    public function testCreateRule(): void
    {
        $ruleType = $this->getRuleType();
        $systemModuleId = $this->getSystemModuleId();
        $action = $this->getWorkflowAction();

        $input = [
            'name' => 'Test Rule ' . fake()->uuid(),
            'description' => 'Test rule description',
            'rules_types_id' => (string) $ruleType->getId(),
            'systems_modules_id' => (string) $systemModuleId,
            'pattern' => '1',
            'params' => ['key' => 'value'],
            'is_async' => false,
            'conditions' => [
                [
                    'attribute_name' => 'status',
                    'operator' => 'EQUAL',
                    'value' => 'active',
                ],
            ],
            'actions' => [
                [
                    'action_id' => (string) $action->getId(),
                    'weight' => 0,
                ],
            ],
        ];

        $response = $this->graphQL('
            mutation($input: CreateRuleInput!) {
                createRule(input: $input) {
                    id
                    name
                    description
                    pattern
                    is_async
                    type {
                        id
                        name
                    }
                    conditions {
                        id
                        attribute_name
                        operator
                        value
                    }
                    workflowActions {
                        id
                        weight
                    }
                }
            }
        ', ['input' => $input], [], $this->getAppKeyHeader());

        $response->assertSuccessful()
            ->assertGraphQLErrorFree();

        $data = $response->json('data.createRule');
        $this->assertNotNull($data, 'createRule returned null — check GraphQL errors');
        $this->assertEquals($input['name'], $data['name']);
        $this->assertEquals($input['description'], $data['description']);
        $this->assertEquals('1', $data['pattern']);
        $this->assertNotEmpty($data['conditions']);
        $this->assertEquals('==', $data['conditions'][0]['operator']);
        $this->assertNotEmpty($data['workflowActions']);
    }

    public function testCreateRuleAutoGeneratesPattern(): void
    {
        $ruleType = $this->getRuleType();
        $systemModuleId = $this->getSystemModuleId();

        $input = [
            'name' => 'Auto Pattern Rule ' . fake()->uuid(),
            'description' => 'Rule with auto-generated pattern',
            'rules_types_id' => (string) $ruleType->getId(),
            'systems_modules_id' => (string) $systemModuleId,
            'conditions' => [
                [
                    'attribute_name' => 'status',
                    'operator' => 'EQUAL',
                    'value' => 'active',
                ],
                [
                    'attribute_name' => 'type',
                    'operator' => 'NOT_EQUAL',
                    'value' => 'draft',
                ],
            ],
        ];

        $response = $this->graphQL('
            mutation($input: CreateRuleInput!) {
                createRule(input: $input) {
                    id
                    name
                    pattern
                    conditions {
                        id
                        attribute_name
                        operator
                    }
                }
            }
        ', ['input' => $input], [], $this->getAppKeyHeader());

        $response->assertSuccessful()
            ->assertGraphQLErrorFree();

        $data = $response->json('data.createRule');
        $this->assertNotNull($data, 'createRule returned null — check GraphQL errors');
        $this->assertEquals('1 AND 2', $data['pattern']);
        $this->assertCount(2, $data['conditions']);
    }

    public function testCreateRuleWithCustomPattern(): void
    {
        $ruleType = $this->getRuleType();
        $systemModuleId = $this->getSystemModuleId();

        $input = [
            'name' => 'Custom Pattern Rule ' . fake()->uuid(),
            'rules_types_id' => (string) $ruleType->getId(),
            'systems_modules_id' => (string) $systemModuleId,
            'pattern' => '1 OR 2',
            'conditions' => [
                [
                    'attribute_name' => 'status',
                    'operator' => 'EQUAL',
                    'value' => 'active',
                ],
                [
                    'attribute_name' => 'priority',
                    'operator' => 'GREATER_THAN',
                    'value' => '5',
                ],
            ],
        ];

        $response = $this->graphQL('
            mutation($input: CreateRuleInput!) {
                createRule(input: $input) {
                    id
                    pattern
                    conditions {
                        id
                        operator
                    }
                }
            }
        ', ['input' => $input], [], $this->getAppKeyHeader());

        $response->assertSuccessful()
            ->assertGraphQLErrorFree();

        $data = $response->json('data.createRule');
        $this->assertNotNull($data, 'createRule returned null — check GraphQL errors');
        $this->assertEquals('1 OR 2', $data['pattern']);
    }

    public function testCreateRuleWithInvalidPatternFails(): void
    {
        $ruleType = $this->getRuleType();
        $systemModuleId = $this->getSystemModuleId();

        $input = [
            'name' => 'Invalid Pattern Rule ' . fake()->uuid(),
            'rules_types_id' => (string) $ruleType->getId(),
            'systems_modules_id' => (string) $systemModuleId,
            'pattern' => '1 AND 2 AND 3',
            'conditions' => [
                [
                    'attribute_name' => 'status',
                    'operator' => 'EQUAL',
                    'value' => 'active',
                ],
            ],
        ];

        $response = $this->graphQL('
            mutation($input: CreateRuleInput!) {
                createRule(input: $input) {
                    id
                    pattern
                }
            }
        ', ['input' => $input], [], $this->getAppKeyHeader());

        $response->assertGraphQLValidationError('pattern', 'Pattern must reference exactly conditions 1, got: 1, 2, 3');
    }

    public function testCreateRuleWithMissingEqualityValueComparesAgainstEmptyString(): void
    {
        $response = $this->graphQL('
            mutation($input: CreateRuleInput!) {
                createRule(input: $input) {
                    id
                    conditions {
                        value
                    }
                }
            }
        ', ['input' => [
            'name' => 'Empty Value Rule ' . fake()->uuid(),
            'rules_types_id' => (string) $this->getRuleType()->getId(),
            'systems_modules_id' => (string) $this->getSystemModuleId(),
            'conditions' => [
                [
                    'attribute_name' => "(message.getMessage()['data']['pdf_file_name'] ?? '')",
                    'operator' => 'EQUAL',
                    'value' => '',
                ],
            ],
        ]], [], $this->getAppKeyHeader());

        $response->assertGraphQLErrorFree();
        $this->assertSame('', $response->json('data.createRule.conditions.0.value'));

        $rule = Rule::getById((int) $response->json('data.createRule.id'));
        $this->assertSame(
            "(message.getMessage()['data']['pdf_file_name'] ?? '') == ''",
            $rule->getExpressionCondition()['expression']
        );
    }

    public function testCreateRuleWithMissingComparisonValueFails(): void
    {
        $name = 'Missing Value Rule ' . fake()->uuid();

        $response = $this->graphQL('
            mutation($input: CreateRuleInput!) {
                createRule(input: $input) {
                    id
                }
            }
        ', ['input' => [
            'name' => $name,
            'rules_types_id' => (string) $this->getRuleType()->getId(),
            'systems_modules_id' => (string) $this->getSystemModuleId(),
            'conditions' => [
                [
                    'attribute_name' => 'total',
                    'operator' => 'GREATER_THAN',
                ],
            ],
        ]], [], $this->getAppKeyHeader());

        $response->assertGraphQLValidationError('conditions.0.value', 'Condition 1 needs a value for the ">" operator');
        $this->assertFalse(Rule::query()->where('name', $name)->exists());
    }

    public function testUpdateRuleWithMissingInValueKeepsConditions(): void
    {
        $rule = Rule::factory()->create();
        $rule->getRulesConditions()->create([
            'attribute_name' => 'status',
            'operator' => '==',
            'value' => 'active',
            'is_deleted' => 0,
        ]);

        $response = $this->graphQL('
            mutation($id: ID!, $input: UpdateRuleInput!) {
                updateRule(id: $id, input: $input) {
                    id
                }
            }
        ', [
            'id' => $rule->getId(),
            'input' => [
                'conditions' => [
                    [
                        'attribute_name' => 'type',
                        'operator' => 'IN',
                        'value' => null,
                    ],
                ],
            ],
        ], [], $this->getAppKeyHeader());

        $response->assertGraphQLValidationError('conditions.0.value', 'Condition 1 needs a value for the "in" operator');
        $this->assertSame('active', $rule->getRulesConditions()->first()->value);
    }

    public function testUpdateRule(): void
    {
        $rule = Rule::factory()->create();

        $input = [
            'name' => 'Updated Rule ' . fake()->uuid(),
            'description' => 'Updated description',
            'conditions' => [
                [
                    'attribute_name' => 'type',
                    'operator' => 'NOT_EQUAL',
                    'value' => 'draft',
                ],
            ],
        ];

        $response = $this->graphQL('
            mutation($id: ID!, $input: UpdateRuleInput!) {
                updateRule(id: $id, input: $input) {
                    id
                    name
                    description
                    pattern
                    conditions {
                        id
                        attribute_name
                        operator
                        value
                    }
                }
            }
        ', [
            'id' => $rule->getId(),
            'input' => $input,
        ], [], $this->getAppKeyHeader());

        $response->assertSuccessful();

        $data = $response->json('data.updateRule');
        $this->assertEquals($input['name'], $data['name']);
        $this->assertEquals($input['description'], $data['description']);
        $this->assertEquals('1', $data['pattern']);
        $this->assertNotEmpty($data['conditions']);
        $this->assertEquals('type', $data['conditions'][0]['attribute_name']);
        $this->assertEquals('!=', $data['conditions'][0]['operator']);
    }

    public function testUpdateGlobalRulePreservesCompaniesId(): void
    {
        $rule = Rule::factory()->create();
        $this->assertEquals(0, $rule->companies_id);

        $response = $this->graphQL('
            mutation($id: ID!, $input: UpdateRuleInput!) {
                updateRule(id: $id, input: $input) {
                    id
                    name
                }
            }
        ', [
            'id' => $rule->getId(),
            'input' => ['name' => 'Updated Global Rule ' . fake()->uuid()],
        ], [], $this->getAppKeyHeader());

        $response->assertSuccessful()->assertGraphQLErrorFree();

        $updatedRule = Rule::find($rule->getId());
        $this->assertEquals(0, $updatedRule->companies_id);
    }

    public function testDeleteRule(): void
    {
        $rule = Rule::factory()->create();

        $response = $this->graphQL('
            mutation($id: ID!) {
                deleteRule(id: $id)
            }
        ', ['id' => $rule->getId()], [], $this->getAppKeyHeader());

        $response->assertSuccessful()
            ->assertJson(['data' => ['deleteRule' => true]]);

        $deletedRule = Rule::find($rule->getId());
        $this->assertEquals(1, $deletedRule->is_deleted);
    }

    public function testTypesenseSchemaIdIsString(): void
    {
        $schema = new Rule()->typesenseCollectionSchema();
        $idField = collect($schema['fields'])->firstWhere('name', 'id');
        $this->assertNotNull($idField);
        $this->assertSame('string', $idField['type'], 'Typesense requires the document id field to be a string');
    }
}
