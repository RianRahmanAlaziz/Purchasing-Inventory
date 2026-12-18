<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maintenance_leases', function (Blueprint $table): void {
            $table->id();
            $table->string('lease_no', 80)->unique();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('asset_id')->nullable()
                ->constrained('maintenance_assets')->restrictOnDelete();
            $table->string('location', 255);
            $table->string('provider', 255);
            $table->string('agreement_no', 120)->nullable();
            $table->date('start_date');
            $table->date('end_date');
            $table->char('currency', 3)->default('IDR');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->uuid('idempotency_key')->unique();
            $table->char('fingerprint', 64);
            $table->timestamp('created_at');

            $table->index(['company_id', 'end_date'], 'ml_company_end_idx');
        });

        Schema::create('maintenance_lease_terms', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lease_id')
                ->constrained('maintenance_leases')->restrictOnDelete();
            $table->unsignedInteger('sequence_no');
            $table->date('due_date');
            $table->decimal('amount', 18, 2)->nullable();
            $table->unique(['lease_id', 'sequence_no'], 'mlt_sequence_uq');
            $table->index('due_date', 'mlt_due_idx');
        });

        Schema::create('maintenance_lease_monitor_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('term_id')
                ->constrained('maintenance_lease_terms')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('event_type', 30);
            $table->char('period_month', 7);
            $table->text('note');
            $table->string('recipient', 255)->nullable();
            $table->uuid('idempotency_key')->unique();
            $table->char('fingerprint', 64);
            $table->timestamp('created_at');

            $table->index(['term_id', 'period_month'], 'mlme_term_month_idx');
        });

        Schema::create('maintenance_lease_files', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lease_id')
                ->constrained('maintenance_leases')->restrictOnDelete();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->string('storage_key', 120)->unique();
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->uuid('idempotency_key')->unique();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        foreach (
            [
                'maintenance_lease_files',
                'maintenance_lease_monitor_events',
                'maintenance_lease_terms',
                'maintenance_leases',
            ] as $table
        ) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException(
                    'Rollback ditolak: histori kontrak sewa tersedia.'
                );
            }
        }

        Schema::dropIfExists('maintenance_lease_files');
        Schema::dropIfExists('maintenance_lease_monitor_events');
        Schema::dropIfExists('maintenance_lease_terms');
        Schema::dropIfExists('maintenance_leases');
    }
};
