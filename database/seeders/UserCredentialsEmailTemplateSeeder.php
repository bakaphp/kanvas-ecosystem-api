<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Kanvas\Notifications\Templates\UserCredentials;

class UserCredentialsEmailTemplateSeeder extends Seeder
{
    public function run(): void
    {
        UserCredentials::ensureTemplate();
    }
}
