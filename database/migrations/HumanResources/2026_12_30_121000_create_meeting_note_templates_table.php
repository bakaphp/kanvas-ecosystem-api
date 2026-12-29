<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    protected $connection = 'hr';

    public function up(): void
    {
        Schema::connection('hr')->table('meetings', function (Blueprint $table) {
            // A template slug, built-in or the company's. Null follows the company's default.
            $table->string('template', 64)->nullable()->after('title');
        });

        Schema::connection('hr')->create('meeting_note_templates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('apps_id');
            $table->unsignedBigInteger('companies_id');
            $table->unsignedBigInteger('users_id');
            $table->string('slug', 64);
            $table->string('name', 255);
            // Null on a row that only makes a built-in template the company's default: the built-in text stays.
            $table->text('guidance')->nullable();
            $table->boolean('is_default')->default(false);
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['apps_id', 'companies_id', 'slug'], 'meeting_note_templates_slug_unique');
        });
    }

    public function down(): void
    {
        Schema::connection('hr')->dropIfExists('meeting_note_templates');

        Schema::connection('hr')->table('meetings', function (Blueprint $table) {
            $table->dropColumn('template');
        });
    }
};
