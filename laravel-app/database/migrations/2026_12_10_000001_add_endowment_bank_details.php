<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('associations', 'bank_name')) {
            Schema::table('associations', function (Blueprint $table) {
                $table->string('bank_name')->nullable();
            });
        }

        if (! Schema::hasColumn('associations', 'iban')) {
            Schema::table('associations', function (Blueprint $table) {
                $table->text('iban')->nullable();
            });
        }
    }

    public function down(): void
    {
        // Retain saved bank details on code rollback.
    }
};
