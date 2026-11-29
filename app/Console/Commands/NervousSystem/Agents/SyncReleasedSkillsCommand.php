<?php

declare(strict_types=1);

namespace App\Console\Commands\NervousSystem\Agents;

use App\Console\Commands\Concerns\IteratesTargetApps;
use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Exceptions\ValidationException;
use Kanvas\NervousSystem\Capability\Actions\InstallReleasedSkillAction;

/**
 * Catalog only: a new skill reaches an existing company's agent when someone assigns it, while a
 * changed skill reaches every agent that already holds it.
 */
class SyncReleasedSkillsCommand extends Command
{
    use IteratesTargetApps;
    use KanvasJobsTrait;

    protected $signature = 'kanvas:nervous-system:sync-skills {--app= : Only this app id}';

    protected $description = 'Install or update the released agent skills (resources/agent-skills) in each app\'s skill catalog.';

    public function handle(): int
    {
        $names = InstallReleasedSkillAction::releasedNames();
        if ($names === []) {
            $this->info('No released skills to sync.');

            return self::SUCCESS;
        }

        $failed = 0;
        foreach ($this->targetApps() as $app) {
            $this->overwriteAppService($app);

            foreach ($names as $name) {
                $action = new InstallReleasedSkillAction($app, $name);

                try {
                    $action->execute();
                    $this->line(sprintf('app %d  %-40s %s', $app->getId(), $name, $action->outcome()->value));
                } catch (ValidationException $e) {
                    $failed++;
                    $this->error(sprintf('app %d  %s: %s', $app->getId(), $name, $e->getMessage()));
                }
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
