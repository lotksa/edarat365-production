<?php

use App\Support\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('service_providers')) {
            Schema::create('service_providers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
                $table->string('name');
                $table->string('specialty')->nullable();
                $table->string('contact_email')->nullable();
                $table->string('contact_phone', 40)->nullable();
                $table->boolean('is_active')->default(true);
                $table->string('brand_key', 40)->nullable()->unique();
                $table->json('brand_logos')->nullable();
                $table->json('email_events')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('service_provider_assignments')) {
            Schema::create('service_provider_assignments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('service_provider_id')->constrained()->restrictOnDelete();
                $table->foreignId('association_id')->constrained()->restrictOnDelete();
                $table->boolean('is_active')->default(true);
                $table->json('permissions');
                $table->timestamps();
                $table->unique(['service_provider_id', 'association_id'], 'provider_association_unique');
            });
        }

        if (! Schema::hasTable('service_provider_contracts')) {
            Schema::create('service_provider_contracts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('assignment_id')->constrained('service_provider_assignments', indexName: 'provider_contract_assignment_fk')->restrictOnDelete();
                $table->foreignId('contract_id')->constrained()->restrictOnDelete();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->unique(['assignment_id', 'contract_id'], 'provider_contract_unique');
            });
        }

        if (! Schema::hasTable('provider_services')) {
            Schema::create('provider_services', function (Blueprint $table) {
                $table->id();
                $table->foreignId('assignment_id')->constrained('service_provider_assignments')->restrictOnDelete();
                $table->foreignId('contract_id')->nullable()->constrained()->restrictOnDelete();
                $table->string('name');
                $table->string('category', 40);
                $table->string('billing', 16);
                $table->decimal('price', 12, 2)->nullable();
                $table->string('billing_unit', 16);
                $table->unsignedSmallInteger('response_hours');
                $table->unsignedSmallInteger('target_hours');
                $table->string('frequency')->nullable();
                $table->text('scope');
                $table->text('acceptance');
                $table->text('exclusions')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('provider_work_orders')) {
            Schema::create('provider_work_orders', function (Blueprint $table) {
                $table->id();
                $table->foreignId('assignment_id')->constrained('service_provider_assignments')->restrictOnDelete();
                $table->foreignId('maintenance_request_id')->unique()->constrained()->restrictOnDelete();
                $table->foreignId('provider_service_id')->constrained()->restrictOnDelete();
                $table->foreignId('contract_id')->nullable()->constrained()->restrictOnDelete();
                $table->char('reference', 10)->unique();
                $table->string('billing', 16);
                $table->decimal('price', 12, 2)->nullable();
                $table->timestamp('respond_by');
                $table->timestamp('due_at');
                $table->timestamp('responded_at')->nullable();
                $table->timestamp('escalated_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('provider_visits')) {
            Schema::create('provider_visits', function (Blueprint $table) {
                $table->id();
                $table->foreignId('provider_work_order_id')->constrained()->restrictOnDelete();
                $table->char('reference', 10)->unique();
                $table->timestamp('scheduled_at');
                $table->string('team');
                $table->string('status', 16)->default('scheduled');
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('provider_quotes')) {
            Schema::create('provider_quotes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('provider_work_order_id')->constrained()->restrictOnDelete();
                $table->decimal('amount', 12, 2);
                $table->text('scope');
                $table->string('status', 16)->default('pending');
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->text('decision_note')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('provider_events')) {
            Schema::create('provider_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('provider_work_order_id')->constrained()->restrictOnDelete();
                $table->string('event', 30);
                $table->text('note')->nullable();
                $table->timestamp('read_at')->nullable();
                $table->string('mail_status', 16)->default('disabled');
                $table->string('mail_recipient')->nullable();
                $table->timestamp('mailed_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('provider_number_sequences')) {
            Schema::create('provider_number_sequences', function (Blueprint $table) {
                $table->string('kind', 16);
                $table->unsignedSmallInteger('year');
                $table->unsignedInteger('value');
                $table->primary(['kind', 'year']);
            });
        }

        $now = now();
        DB::table('roles')->insertOrIgnore([
            'key' => 'service_provider',
            'name_ar' => 'مقدم خدمة',
            'name_en' => 'Service provider',
            'is_system' => true,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        foreach (PermissionCatalog::all() as $key => $permission) {
            if ($permission['group_key'] === 'service_providers') {
                DB::table('permissions')->insertOrIgnore($permission + ['key' => $key, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    // Preserve grants, reference sequences, and work history on deployment rollbacks.
    public function down(): void {}
};
