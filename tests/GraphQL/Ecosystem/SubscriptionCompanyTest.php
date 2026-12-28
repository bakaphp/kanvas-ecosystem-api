<?php

declare(strict_types=1);

namespace Tests\GraphQL\Ecosystem;

use App\GraphQL\Guild\Subscriptions\ImporterJobSubscription;
use App\GraphQL\Guild\Subscriptions\LeadUpdatedSubscription;
use App\GraphQL\Intelligence\Subscriptions\AgentRuntime\AgentTelemetrySubscription;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Users\Models\Users;
use Mockery;
use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Subscriptions\Subscriber;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;
use ReflectionClass;
use Tests\TestCase;

final class SubscriptionCompanyTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = [null, 'ecosystem'];

    private Users $member;
    private Users $outsider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->member = $this->createUser();
        $this->outsider = $this->createUser();
    }

    public function testALeadUpdateReachesOnlyItsCompanyAndItsSubscribers(): void
    {
        $lead = new Lead();
        $lead->forceFill([
            'id' => 5,
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->member->getCurrentCompany()->getId(),
        ]);
        $subscription = new LeadUpdatedSubscription();

        $this->assertTrue($subscription->filter($this->subscriber($this->member, ['id' => '5']), $lead));
        $this->assertFalse($subscription->filter($this->subscriber($this->member, ['id' => '6']), $lead));
        $this->assertFalse($subscription->filter($this->subscriber($this->outsider, ['id' => '5']), $lead));
        $this->assertFalse($subscription->filter($this->subscriber(null, ['id' => '5']), $lead));
    }

    public function testAnImportReachesOnlyItsCompany(): void
    {
        $import = [
            'jobUuid' => 'job-1',
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->member->getCurrentCompany()->getId(),
        ];
        $subscription = new ImporterJobSubscription();

        $this->assertTrue($subscription->filter($this->subscriber($this->member, ['jobUuid' => 'job-1']), $import));
        $this->assertFalse($subscription->filter($this->subscriber($this->member, ['jobUuid' => 'job-2']), $import));
        $this->assertFalse($subscription->filter($this->subscriber($this->outsider, ['jobUuid' => 'job-1']), $import));
        $this->assertSame(['jobUuid' => 'job-1'], $subscription->resolve(
            $import,
            [],
            Mockery::mock(GraphQLContext::class),
            Mockery::mock(ResolveInfo::class),
        ));
    }

    public function testTelemetryOfAnUnknownDeploymentReachesNobody(): void
    {
        $subscriber = $this->subscriber($this->member, ['deployment_id' => '999999999']);

        $this->assertFalse(new AgentTelemetrySubscription()->filter($subscriber, ['deployment_id' => 999999999]));
    }

    /**
     * @param array<string, mixed> $args
     */
    private function subscriber(?Users $user, array $args): Subscriber
    {
        $context = Mockery::mock(GraphQLContext::class);
        $context->shouldReceive('user')->andReturn($user);
        $subscriber = new ReflectionClass(Subscriber::class)->newInstanceWithoutConstructor();
        $subscriber->context = $context;
        $subscriber->args = $args;

        return $subscriber;
    }
}
