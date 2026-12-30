<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

return new class () extends Migration {
    public function up(): void
    {
        // Only byte-for-byte stock copies are ours to replace; edited rows and company versions keep their layout.
        DB::table('email_templates')
            ->where('name', 'scribe-sow')
            ->where('engine', 'twig')
            ->where('is_deleted', 0)
            ->whereRaw('SHA2(template, 256) = ?', ['b960dea20a58959f62b8c776415c7376ac7044f99ff2615f3e7e4bcaaff9eec6'])
            ->update([
                'template' => File::get(resource_path('views/pdf/scribe-sow.twig')),
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Keep the redesign; reverting must not overwrite later template edits.
    }
};
