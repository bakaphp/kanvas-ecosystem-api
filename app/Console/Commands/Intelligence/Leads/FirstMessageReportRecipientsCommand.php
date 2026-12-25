<?php

declare(strict_types=1);

namespace App\Console\Commands\Intelligence\Leads;

use Baka\Support\Arr;
use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Enums\ConfigurationEnum;

class FirstMessageReportRecipientsCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:intelligence:first-message-report-recipients
                            {app_id : The app}
                            {--company_id= : Only this dealer\'s leads; without it, every dealer}
                            {--add=* : Email to add}
                            {--remove=* : Email to remove}';

    protected $description = 'List, add or remove who gets the first message report by email';

    public function handle(): int
    {
        $app = Apps::getById((int) $this->argument('app_id'));
        $this->overwriteAppService($app);

        $owner = $this->option('company_id') ? Companies::getById((int) $this->option('company_id')) : $app;
        $add = $this->emails('add');
        $remove = $this->emails('remove');
        $invalid = array_filter(
            $add,
            static fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) === false
        );

        if ($invalid !== []) {
            $this->error('Not an email address: ' . implode(', ', $invalid) . '. Nothing was changed.');

            return self::FAILURE;
        }

        $key = ConfigurationEnum::FIRST_MESSAGE_REPORT_RECIPIENTS->value;
        $recipients = array_map('strtolower', Arr::fromSettingList($owner->get($key)));

        if ($add !== [] || $remove !== []) {
            $recipients = array_values(array_diff(array_unique([...$recipients, ...$add]), $remove));
            $owner->set($key, $recipients);
        }

        $this->info($owner instanceof Companies ? 'Dealer: ' . $owner->name : 'Every dealer of ' . $app->name);
        $this->line($recipients === [] ? 'No recipients.' : implode(PHP_EOL, $recipients));

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function emails(string $option): array
    {
        return array_map('strtolower', Arr::fromSettingList(implode(',', $this->option($option))));
    }
}
