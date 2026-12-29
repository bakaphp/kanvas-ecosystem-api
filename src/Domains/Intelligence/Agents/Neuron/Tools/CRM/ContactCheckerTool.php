<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Tools\ContactCheckerTool as ContactCheck;
use Kanvas\Social\Messages\Models\Message;
use NeuronAI\Tools\Tool;

#[AgentTool(name: 'Contact Checker', category: 'crm')]
class ContactCheckerTool extends Tool
{
    protected string $name = 'check_contact_status';

    protected ?string $description = 'Analyze if the lead has already been contacted based on a note or message, returning contact status and confidence.';

    private readonly ContactCheck $check;

    public function __construct(Message $message)
    {
        $this->check = new ContactCheck($message);
    }

    public function __invoke(): array
    {
        return $this->check->execute();
    }
}
