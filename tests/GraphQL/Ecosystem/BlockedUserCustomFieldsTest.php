<?php

declare(strict_types=1);

namespace Tests\GraphQL\Ecosystem;

use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\Enums\AppSettingsEnums;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * A field in `blocked_user_custom_fields` (an entitlement an agent routes on) is written by the server
 * only, through every mutation a user can reach. Serial: it rewrites an app setting every process reads.
 */
#[Group('serial')]
final class BlockedUserCustomFieldsTest extends TestCase
{
    private const string BLOCKED = 'max_entitlement';

    private mixed $previous = null;

    protected function setUp(): void
    {
        parent::setUp();

        $app = app(Apps::class);
        $this->previous = $app->get(AppSettingsEnums::BLOCKED_USER_CUSTOM_FIELDS->getValue());
        $app->set(AppSettingsEnums::BLOCKED_USER_CUSTOM_FIELDS->getValue(), [self::BLOCKED]);
        auth()->user()->del(self::BLOCKED);
    }

    protected function tearDown(): void
    {
        $app = app(Apps::class);
        $key = AppSettingsEnums::BLOCKED_USER_CUSTOM_FIELDS->getValue();
        $this->previous === null ? $app->del($key) : $app->set($key, $this->previous);

        parent::tearDown();
    }

    public function testAUserCannotSetABlockedFieldOnThemselves(): void
    {
        $response = $this->setOwnField(self::BLOCKED, ['active' => true]);

        $this->assertNotNull($response->json('errors'));
        $this->assertNull(auth()->user()->get(self::BLOCKED));
    }

    public function testAnUnblockedFieldIsStillSet(): void
    {
        $name = 'free_usage_' . uniqid();

        $this->setOwnField($name, ['snaps' => 1])->assertJson(['data' => ['setCustomField' => true]]);

        $this->assertSame(['snaps' => 1], auth()->user()->get($name));
    }

    private function setOwnField(string $name, array $value): TestResponse
    {
        return $this->graphQL('
            mutation ($input: CustomFieldInput!) {
                setCustomField(input: $input)
            }
        ', [
            'input' => [
                'name' => $name,
                'data' => $value,
                'system_module_uuid' => get_class(auth()->user()),
                'entity_id' => auth()->user()->uuid,
            ],
        ]);
    }
}
