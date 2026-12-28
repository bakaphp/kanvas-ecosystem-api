<?php

declare(strict_types=1);

namespace App\Console\Commands\NervousSystem\Agents\Coding;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\MachineComputerService;
use Kanvas\Intelligence\Agents\Models\AgentMachine;

/**
 * The desktop worker is ~96 MB and asks for two macOS permissions, so a machine gets it only when
 * someone turns it on. The machine's agent installs it on its next connect.
 */
class SetupCodingDesktopWorkerCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:coding:desktop-worker
        {--machine= : The kanvas-agent machine id}
        {--off : Stop listing it for the machine (already installed files stay)}';

    protected $description = 'Let agents see and use the apps on a kanvas-agent Mac (NVIDIA NOCA).';

    public function handle(): int
    {
        /** @var AgentMachine|null $machine */
        $machine = AgentMachine::query()->where('id', (int) $this->option('machine'))->first();

        if ($machine === null || ! $machine->isRunner()) {
            $this->error('Pass --machine with the id of a machine enrolled through kanvas-agent.');

            return self::FAILURE;
        }

        $this->overwriteAppService($machine->app);

        if ($this->option('off')) {
            $machine->del(MachineComputerService::ENABLED_KEY);
            $this->info('Desktop worker off for ' . $machine->name . '.');

            return self::SUCCESS;
        }

        $machine->set(MachineComputerService::ENABLED_KEY, 1);
        $this->info('Desktop worker on for ' . $machine->name . '. Its kanvas-agent installs it on its next connect.');
        $this->line('Then, on that Mac: System Settings → Privacy & Security → Screen Recording and Accessibility, '
            . 'both for kanvas-agent.');

        return self::SUCCESS;
    }
}
