<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\VinSolution;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Actions\PushCoBuyerAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Messages\Models\Message;
use Tests\TestCase;

final class PushCoBuyerActionTest extends TestCase
{
    public function testMissingIdKeepsLocalParticipantWithoutRemoteOperations(): void
    {
        foreach ([true, false] as $byPhone) {
            $company = $this->createStub(Companies::class);
            $company->method('get')->willReturn($byPhone ? '1' : null);
            $person = $this->getMockBuilder(People::class)
                ->onlyMethods(['get', 'saveOrFail', 'fireWorkflow'])
                ->getMock();
            $person->id = 2;
            $person->firstname = 'Existing';
            $person->expects($this->once())->method('saveOrFail');
            $person->expects($this->once())->method('fireWorkflow');
            $person->method('get')->willReturn($byPhone ? 0 : null);
            $lead = $this->getMockBuilder(Lead::class)->onlyMethods(['addCoBuyerParticipant'])->getMock();
            $lead->expects($this->once())->method('addCoBuyerParticipant')->with($person);
            $buyer = new People();
            $buyer->id = 1;
            $lead->setRelation('people', $buyer)
                ->setRelation('company', $company)
                ->setRelation('app', app(Apps::class));
            $personal = ['mobile_number' => $byPhone ? ' 5550101 ' : ' ', 'email' => ' test@example.test '];
            $message = $this->createStub(Message::class);
            $message->method('getMessage')->willReturn(['data' => ['form' => compact('personal')]]);
            $action = $this->getMockBuilder(PushCoBuyerAction::class)->setConstructorArgs([$lead, $message])
                ->onlyMethods(['resolvePerson', 'sync'])->getMock();
            $action->expects($this->once())->method('resolvePerson')
                ->with($byPhone ? '5550101' : 'test@example.test', '', $byPhone)->willReturn($person);
            $action->expects($this->never())->method('sync');
            $this->assertNull($action->execute());
            $this->assertSame('Existing', $person->firstname);
            $this->assertSame('missing_contact_id', $action->skipReason);
            $this->assertSame($byPhone ? 'skipped' : 'disabled', $action->verification['status']);
        }
    }

    public function testMissingIdentificationFailedResolutionAndSameBuyerSkip(): void
    {
        $buyer = new People();
        $buyer->id = 3;
        foreach ([[' ', null], ['5550101', null], ['5550101', $buyer]] as [$phone, $person]) {
            $lead = $this->getMockBuilder(Lead::class)->onlyMethods(['addCoBuyerParticipant'])->getMock();
            $lead->expects($this->never())->method('addCoBuyerParticipant');
            $lead->setRelation('people', $buyer);
            $message = $this->createStub(Message::class);
            $message->method('getMessage')->willReturn([
                'data' => ['form' => ['personal' => ['mobile_number' => $phone]]],
            ]);
            $action = $this->getMockBuilder(PushCoBuyerAction::class)->setConstructorArgs([$lead, $message])
                ->onlyMethods(['resolvePerson', 'sync'])->getMock();
            $action->expects(trim($phone) ? $this->once() : $this->never())
                ->method('resolvePerson')->willReturn($person);
            $action->expects($this->never())->method('sync');
            $this->assertNull($action->execute());
            $this->assertSame($person ? 'same_buyer' : 'missing_person', $action->skipReason);
        }
    }
}
