<?php

declare(strict_types=1);

namespace Kanvas\Companies\Actions;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Companies\Models\Companies;

class RecordCompanySettingChangeAction
{
    public const string LOG_NAME = 'company-setting-change';

    public function __construct(
        private readonly Companies $company,
        private readonly string $key,
        private readonly mixed $previousValue,
        private readonly mixed $currentValue,
        private readonly ?Model $causer = null
    ) {
    }

    public function execute(): void
    {
        $previousValue = Str::jsonToArray($this->previousValue);
        $currentValue = Str::jsonToArray($this->currentValue);

        if ($previousValue === $currentValue) {
            return;
        }

        $isSecret = Companies::isEncryptedValue($this->previousValue)
            || Companies::isEncryptedValue($this->currentValue);

        $event = match (true) {
            $this->previousValue === null => 'created',
            $this->currentValue === null => 'deleted',
            default => 'updated',
        };

        activity(self::LOG_NAME)
            ->performedOn($this->company)
            ->causedBy($this->causer)
            ->event($event)
            ->withChanges($isSecret ? [] : [
                'old' => [$this->key => $previousValue],
                'attributes' => [$this->key => $currentValue],
            ])
            ->withProperties(['key' => $this->key, 'encrypted' => $isSecret])
            ->log('company setting ' . $event);
    }
}
