<?php

declare(strict_types=1);

namespace Tests\GraphQL\Ecosystem;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Integrations\Models\EntityIntegrationHistory;
use Kanvas\Workflow\Integrations\Models\Status;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class CredentialFieldsTest extends TestCase
{
    use DatabaseTransactions;

    private const string VALUE = 'credential-probe-value';

    protected array $connectionsToTransact = [null, 'intelligence', 'crm', 'commerce', 'workflow'];

    /** @var array<int, array{Model, string}> */
    private array $written = [];

    /** Redis does not roll back. */
    protected function tearDown(): void
    {
        foreach ($this->written as [$entity, $name]) {
            $entity->del($name);
        }

        parent::tearDown();
    }

    public static function readers(): array
    {
        return ['member' => [false], 'admin' => [true]];
    }

    #[DataProvider('readers')]
    public function testOnlyAnAdminReadsTheCredentialsOfAnAgent(bool $isAdmin): void
    {
        $agent = Agent::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($this->actAs($isAdmin)->getCurrentCompany()->getId())
            ->create();
        $credentials = ['AGENT_SLACK_BOT_TOKEN', 'CLAUDE_GITHUB_TOKEN', 'mcp_credentials_12', 'whatsapp_session_api_key'];

        foreach ($credentials as $name) {
            $this->write($agent, $name, self::VALUE);
        }

        $this->write($agent, 'slack_channel', 'general');

        $listed = $this->graphQL(
            'query($id: Mixed!) {
                agentsAi(where: { column: ID, operator: EQ, value: $id }) {
                    data { custom_fields(first: 50) { data { name value } } }
                }
            }',
            ['id' => $agent->getId()]
        )->assertGraphQLErrorFree()->json('data.agentsAi.data.0.custom_fields.data');
        $listed = array_column($listed, 'value', 'name');
        [$allFromQuery, $allFromMutation] = $this->read($agent, 'any', 'customFields', 'getAllCustomField');

        foreach ($credentials as $name) {
            $expected = $isAdmin ? self::VALUE : null;

            $this->assertSame($expected, $listed[$name], $name);
            $this->assertSame($expected, $allFromQuery[$name], $name);
            $this->assertSame($expected, $allFromMutation[$name], $name);
            $this->assertSame([$expected, $expected], $this->readOne($agent, $name), $name);
        }

        $this->assertSame('general', $listed['slack_channel']);
        $this->assertSame(['general', 'general'], $this->readOne($agent, 'slack_channel'));
    }

    public function testAFormKeepsTheFieldsInsideIt(): void
    {
        $user = $this->actAs(isAdmin: false);
        $people = People::factory()
            ->withCompanyId($user->getCurrentCompany()->getId())
            ->withUserId($user->getId())
            ->create();
        $form = ['name' => 'Ana', 'token' => 'a1'];
        $this->write($people, 'credit_form', $form);

        $this->assertEquals([$form, $form], $this->readOne($people, 'credit_form'));
    }

    public function testABuyerReadsThePaymentTokenOfTheOrder(): void
    {
        $user = $this->actAs(isAdmin: false);
        $order = Order::factory()
            ->withCompanyId($user->getCurrentCompany()->getId())
            ->withUserId($user->getId())
            ->create();
        $this->write($order, 'access_token', self::VALUE);

        $this->assertSame([self::VALUE, self::VALUE], $this->readOne($order, 'access_token'));
    }

    #[DataProvider('readers')]
    public function testOnlyAnAdminReadsTheCredentialsInTheIntegrationHistory(bool $isAdmin): void
    {
        $company = $this->actAs($isAdmin)->getCurrentCompany();
        $values = [
            'message' => 'Failed',
            'params' => ['client_secret' => self::VALUE],
            'trace' => [['line' => 4, 'args' => [self::VALUE]]],
        ];

        $history = new EntityIntegrationHistory();
        $history->apps_id = app(Apps::class)->getId();
        $history->companies_id = $company->getId();
        $history->entity_namespace = $company::class;
        $history->entity_id = $company->getId();
        $history->status_id = Status::query()->firstOrFail()->getId();
        $history->input = $values;
        $history->response = $values;
        $history->exception = $values;
        $history->saveOrFail();

        $seen = $this->graphQL(
            'query($id: Mixed!) {
                workflowIntegrationsHistory(where: { column: ID, operator: EQ, value: $id }) {
                    data { input response exception }
                }
            }',
            ['id' => $history->getId()]
        )->assertGraphQLErrorFree()->json('data.workflowIntegrationsHistory.data.0');

        $visible = $isAdmin ? $values : ['message' => 'Failed', 'params' => [], 'trace' => [['line' => 4]]];
        $this->assertEquals(['input' => $visible, 'response' => $visible, 'exception' => $visible], $seen);
    }

    private function actAs(bool $isAdmin): Users
    {
        $user = $this->createUser();
        $user->roles()->detach();

        if ($isAdmin) {
            $user->assign(RolesEnums::ADMIN->value);
        }

        $this->actingAs($user, 'api');
        $this->assertSame($isAdmin, $user->isAdmin());

        return $user;
    }

    private function write(Model $entity, string $name, mixed $value): void
    {
        $this->written[] = [$entity, $name];
        $entity->set($name, $value);
    }

    /** @return array{mixed, mixed} the query and the deprecated mutation */
    private function readOne(Model $entity, string $name): array
    {
        return $this->read($entity, $name, 'customField', 'getCustomField');
    }

    /** @return array{mixed, mixed} the query and the deprecated mutation */
    private function read(
        Model $entity,
        string $name,
        string $query,
        string $mutation
    ): array {
        $input = ['name' => $name, 'system_module_uuid' => $entity::class, 'entity_id' => $entity->uuid];

        return [
            $this->graphQL(
                'query($name: String!, $system_module_uuid: String!, $entity_id: String!) {
                    ' . $query . '(name: $name, system_module_uuid: $system_module_uuid, entity_id: $entity_id)
                }',
                $input
            )->assertGraphQLErrorFree()->json('data.' . $query),
            $this->graphQL(
                'mutation($input: CustomFieldInput!) { ' . $mutation . '(input: $input) }',
                ['input' => $input]
            )->assertGraphQLErrorFree()->json('data.' . $mutation),
        ];
    }
}
