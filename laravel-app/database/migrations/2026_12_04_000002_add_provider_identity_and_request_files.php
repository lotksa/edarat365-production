<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('service_providers', 'brand_color')) {
            Schema::table('service_providers', function (Blueprint $table) {
                $table->char('brand_color', 7)->nullable();
            });
        }
        if (! Schema::hasColumn('provider_work_orders', 'source')) {
            Schema::table('provider_work_orders', function (Blueprint $table) {
                $table->string('source', 16)->nullable();
            });
        }
        if (! Schema::hasColumn('provider_work_orders', 'service_scope')) {
            Schema::table('provider_work_orders', function (Blueprint $table) {
                $table->text('service_scope')->nullable();
            });
        }
        if (! Schema::hasTable('provider_request_files')) {
            Schema::create('provider_request_files', function (Blueprint $table) {
                $table->id();
                $table->foreignId('provider_work_order_id')->constrained()->restrictOnDelete();
                $table->string('name');
                $table->string('path');
                $table->unsignedInteger('size');
                $table->timestamps();
            });
        }
    }

    public function down(): void {}
};
