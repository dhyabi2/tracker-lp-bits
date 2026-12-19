<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audit2-4: offer names are user-facing identifiers — handleCreate always
 * enforced uniqueness in application code, but handleEdit did not, so a
 * rename could collide with another offer. The unique index makes the
 * invariant structural; the application check stays for the friendly error.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offers', function (Blueprint $table) {
            $table->unique('name', 'offers_name_unique');
        });
    }

    public function down(): void
    {
        Schema::table('offers', function (Blueprint $table) {
            $table->dropUnique('offers_name_unique');
        });
    }
};
