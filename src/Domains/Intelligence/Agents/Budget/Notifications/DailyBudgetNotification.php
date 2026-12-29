<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Budget\Notifications;

use Illuminate\Support\Facades\View;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Agents\Budget\DataTransferObject\BudgetLine;
use Kanvas\Intelligence\Agents\Budget\DataTransferObject\DailySpend;
use Kanvas\Intelligence\Agents\Budget\Enums\BudgetLevelEnum;
use Kanvas\Notifications\Concerns\PushesTitleAndMessageFromData;
use Kanvas\Notifications\Notification;
use Override;

class DailyBudgetNotification extends Notification
{
    use PushesTitleAndMessageFromData;

    private const string VIEW = 'emails.intelligence.daily-budget';

    public function __construct(
        Apps $app,
        Companies $company,
        BudgetLine $line,
        DailySpend $spend,
        BudgetLevelEnum $level
    ) {
        $numbers = $line->toReport();
        $title = $level === BudgetLevelEnum::REACHED
            ? sprintf('%s: agents used all of today\'s budget', $line->name)
            : sprintf('%s: agents used %s of today\'s budget', $line->name, $numbers['used']);

        $data = [
            'app' => $app,
            'company' => $company,
            'title' => $title,
            'message' => sprintf(
                '%s spent of %s. Nothing is stopped: this is a warning only.',
                $numbers['spent'],
                $numbers['daily_budget'],
            ),
            'report' => $spend->toReport(),
        ];

        parent::__construct($company, $data);
        $this->setType('blank');
        $this->setSubject($title);
        $this->setData($data);

        $this->channels = ['mail', 'push'];
    }

    #[Override]
    public function getEmailContent(): string
    {
        return View::make(self::VIEW, $this->getData())->render();
    }
}
