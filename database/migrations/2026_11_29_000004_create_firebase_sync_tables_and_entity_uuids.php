<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (!Schema::hasTable('firebase_sync_outbox')) {
            Schema::create('firebase_sync_outbox', function (Blueprint $table) {
                $table->id();
                $table->string('event_id', 36)->unique();
                $table->string('pharmacy_id', 64)->index();
                $table->string('branch_id', 64)->index();
                $table->string('event_type', 64)->index();
                $table->string('aggregate_type', 64);
                $table->string('aggregate_uuid', 36)->index();
                $table->string('document_path', 255);
                $table->longText('payload');
                $table->unsignedInteger('version')->default(1);
                $table->string('status', 30)->default('pending')->index(); // pending, processing, synced, retry, failed, conflict
                $table->unsignedInteger('attempts')->default(0);
                $table->unsignedInteger('max_attempts')->default(10);
                $table->timestamp('next_retry_at')->nullable()->index();
                $table->timestamp('locked_at')->nullable()->index();
                $table->string('locked_by', 64)->nullable();
                $table->timestamp('synced_at')->nullable();
                $table->text('last_error')->nullable();
                $table->timestamps();

                $table->index(['status', 'next_retry_at'], 'fb_outbox_status_retry_idx');
                $table->index(['pharmacy_id', 'status'], 'fb_outbox_pharmacy_status_idx');
            });
        }

        if (!Schema::hasTable('firebase_sync_logs')) {
            Schema::create('firebase_sync_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('outbox_id')->constrained('firebase_sync_outbox')->cascadeOnDelete();
                $table->string('event_id', 36)->index();
                $table->string('pharmacy_id', 64)->index();
                $table->string('status', 30); // success, retry, failed, conflict
                $table->integer('http_status')->nullable();
                $table->text('message')->nullable();
                $table->integer('duration_ms')->nullable();
                $table->timestamp('created_at')->useCurrent();
            });
        }

        $tables = [
            'medicines',
            'medicine_batches',
            'stock_movements',
            'sales',
            'purchase_invoices',
            'suppliers',
            'customers',
        ];

        foreach ($tables as $tableName) {
            if (Schema::hasTable($tableName) && !Schema::hasColumn($tableName, 'uuid')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->string('uuid', 36)->nullable()->unique()->after('id');
                });

                DB::table($tableName)
                    ->whereNull('uuid')
                    ->orderBy('id')
                    ->chunkById(100, function ($rows) use ($tableName) {
                        foreach ($rows as $row) {
                            DB::table($tableName)
                                ->where('id', $row->id)
                                ->update(['uuid' => (string) Str::uuid()]);
                        }
                    });
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('firebase_sync_logs');
        Schema::dropIfExists('firebase_sync_outbox');

        $tables = [
            'medicines',
            'medicine_batches',
            'stock_movements',
            'sales',
            'purchase_invoices',
            'suppliers',
            'customers',
        ];

        foreach ($tables as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'uuid')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropUnique(['uuid']);
                    $table->dropColumn('uuid');
                });
            }
        }
    }
};

