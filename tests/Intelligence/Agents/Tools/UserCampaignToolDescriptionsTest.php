<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Tools;

use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\AddPeopleToCampaignTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\CancelCampaignTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\CreateLeadCampaignTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\CreatePeopleCampaignTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\CreateUserCampaignTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\GetBatchHistoryTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\ResendCampaignToUserTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\SendBatchMessageTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\SendEmailTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\SendPersonEmailTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\UpdateUserCampaignTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\System\SendEmailToUserTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Templates\CreateTemplateTool;
use NeuronAI\Tools\ToolInterface;
use ReflectionClass;
use Tests\TestCase;

final class UserCampaignToolDescriptionsTest extends TestCase
{
    private const string NAMING_VERBS = 'get|search|find|create|update|set|add|send|list|upload|cancel|resend|read';

    public function testAnAgentGrantedOnlyTheCampaignToolsIsNeverToldAboutAToolItLacks(): void
    {
        $tools = $this->campaignTools();

        $this->assertSame([], $this->danglingNames($tools));
    }

    public function testNoOlderSendToolPointsAtAUserCampaignTool(): void
    {
        $userCampaignNames = array_map(
            fn (ToolInterface $tool): string => $tool->getName(),
            [
                new CreateUserCampaignTool(),
                new UpdateUserCampaignTool(),
                new CancelCampaignTool(),
                new ResendCampaignToUserTool(),
            ]
        );

        $dangling = $this->danglingNames($this->olderSendTools());

        $this->assertSame([], array_values(array_intersect($dangling, $userCampaignNames)));
    }

    public function testEachDescriptionOpensWithItsAudienceAndSaysWhatItIsNotFor(): void
    {
        $user = new CreateUserCampaignTool()->getDescription();

        $this->assertStringStartsWith('Send ONE email campaign to the app\'s own registered users', $user);
        $this->assertStringContainsString('Not for CRM contacts, leads or staff', $user);
        $this->assertStringContainsString('ask which before calling', $user);
        $this->assertStringContainsString('registered users or CRM contacts', $user);

        foreach ([new CreateLeadCampaignTool(), new CreatePeopleCampaignTool(), new SendBatchMessageTool()] as $tool) {
            $this->assertStringStartsWith(
                'CRM records only; people who registered in the app are not reached by this.',
                $tool->getDescription()
            );
        }

        $this->assertStringContainsString(
            'NOT for emailing the app\'s registered users or customers',
            new SendEmailToUserTool()->getDescription()
        );
    }

    public function testTheNewDescriptionsStayLiteralSoTheCatalogSyncReadsThem(): void
    {
        foreach ([
            CreateUserCampaignTool::class,
            UpdateUserCampaignTool::class,
            CancelCampaignTool::class,
            ResendCampaignToUserTool::class,
        ] as $class) {
            $defaults = new ReflectionClass($class)->getDefaultProperties();

            $this->assertIsString($defaults['description']);
            $this->assertNotSame('', $defaults['description']);
        }
    }

    public function testTheTemplateToolSaysWhatACampaignTemplateNeeds(): void
    {
        $description = new CreateTemplateTool()->getDescription();

        $this->assertStringContainsString('{{ unsubscribe_url }}', $description);
        $this->assertStringContainsString('{{ recipient.firstname }}', $description);
    }

    private function campaignTools(): array
    {
        return [
            new CreateUserCampaignTool(),
            new UpdateUserCampaignTool(),
            new CancelCampaignTool(),
            new ResendCampaignToUserTool(),
            new GetBatchHistoryTool(),
        ];
    }

    private function olderSendTools(): array
    {
        return [
            new SendEmailToUserTool(),
            new SendPersonEmailTool(),
            new SendEmailTool(),
            new SendBatchMessageTool(),
            new CreateLeadCampaignTool(),
            new CreatePeopleCampaignTool(),
            new AddPeopleToCampaignTool(),
        ];
    }

    private function danglingNames(array $tools): array
    {
        $held = array_map(fn (ToolInterface $tool): string => $tool->getName(), $tools);
        $prose = '';

        foreach ($tools as $tool) {
            $prose .= ' ' . $tool->getDescription();

            foreach ($tool->getProperties() as $property) {
                $prose .= ' ' . $property->getDescription();
            }
        }

        preg_match_all('/\b(?:' . self::NAMING_VERBS . ')_[a-z0-9_]+\b/', $prose, $mentioned);

        return array_values(array_diff(array_unique($mentioned[0]), $held));
    }
}
