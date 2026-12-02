<?php

declare(strict_types=1);

namespace Tests\Scribe\Payments\Concerns;

use Kanvas\Scribe\Payments\Enums\ConfigurationEnum;

/**
 * Runs a test on the default write-off limit and gives the company its own back afterwards. Company settings
 * write through Redis, which DatabaseTransactions never rolls back.
 */
trait ResetsWriteOffLimit
{
    private mixed $originalWriteOffLimit = null;

    protected function afterScribeSetUp(): void
    {
        $this->originalWriteOffLimit = $this->company->get(ConfigurationEnum::WRITE_OFF_LIMIT->value);
        $this->company->del(ConfigurationEnum::WRITE_OFF_LIMIT->value);
    }

    protected function tearDown(): void
    {
        $this->originalWriteOffLimit === null
            ? $this->company->del(ConfigurationEnum::WRITE_OFF_LIMIT->value)
            : $this->company->set(ConfigurationEnum::WRITE_OFF_LIMIT->value, $this->originalWriteOffLimit);

        parent::tearDown();
    }
}
