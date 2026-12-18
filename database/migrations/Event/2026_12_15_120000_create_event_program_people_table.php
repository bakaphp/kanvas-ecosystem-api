<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    protected $connection = 'event';

    public function up(): void
    {
        Schema::connection('event')->create('event_program_people', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('apps_id');
            $table->unsignedBigInteger('companies_id');
            $table->unsignedBigInteger('program_id');
            $table->unsignedBigInteger('people_id');
            $table->unsignedSmallInteger('registered_count')->default(0);
            $table->date('completes_on')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->timestamps();

            $table->unique(['program_id', 'people_id'], 'event_program_people_unique');
            $table->index(['people_id', 'apps_id', 'companies_id'], 'event_program_people_person_index');
            $table->index(['program_id', 'registered_count'], 'event_program_people_count_index');
        });
    }

    public function down(): void
    {
        Schema::connection('event')->dropIfExists('event_program_people');
    }
};
