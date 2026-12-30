<?php

declare(strict_types=1);

namespace Tests\Stubs\Intelligence;

use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsAdminForTool;
use NeuronAI\Tools\Tool;

class GuardedToolStub extends Tool
{
    use GuardsAdminForTool;

    protected string $name = 'guarded_stub';
    protected ?string $description = 'Needs an admin';

    public function __invoke(): string
    {
        return 'ok';
    }

    public function allowed(): bool
    {
        return $this->requireAdminOrError() === null;
    }
}
