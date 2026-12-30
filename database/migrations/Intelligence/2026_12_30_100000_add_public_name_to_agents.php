<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The name customers and users hear (on calls, in messages). `name` stays the admin's label;
 * an empty public name means the agent goes by `name`.
 */
return new class () extends Migration {
    protected $connection = 'intelligence';

    public function up(): void
    {
        Schema::connection('intelligence')->table('agents', function (Blueprint $table): void {
            $table->string('public_name', 255)->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::connection('intelligence')->table('agents', function (Blueprint $table): void {
            $table->dropColumn('public_name');
        });
    }
};
