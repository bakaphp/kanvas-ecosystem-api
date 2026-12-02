<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An organization that is also a company on the platform (a B2B client with its own portal account): the
 * company it is. Read both ways, so the index leads with the owner's tenant.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('crm')->table('organizations', function (Blueprint $table) {
            $table->unsignedBigInteger('linked_companies_id')->nullable()->default(null)->after('companies_id');
            $table->index(['apps_id', 'companies_id', 'linked_companies_id'], 'ix_organizations_linked_company');
        });
    }

    public function down(): void
    {
        Schema::connection('crm')->table('organizations', function (Blueprint $table) {
            $table->dropIndex('ix_organizations_linked_company');
            $table->dropColumn('linked_companies_id');
        });
    }
};
