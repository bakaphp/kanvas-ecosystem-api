<?php

declare(strict_types=1);

namespace Database\Seeders;

use Kanvas\Communication\Channels\Email\EmailComposer;
use Override;

class CommunicationEmailTemplateSeeder extends GlobalEmailTemplateSeeder
{
    #[Override]
    protected function templates(): array
    {
        return EmailComposer::GLOBAL_TEMPLATES;
    }
}
