<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        // 1. Add idempotency_key and terminal_id to sales for multi-client LAN safety
        if (Schema::hasTable('sales')) {
            Schema::table('sales', function (Blueprint $table) {
                if (!Schema::hasColumn('sales', 'idempotency_key')) {
                    $table->string('idempotency_key', 64)->nullable()->unique()->after('invoice_number');
                }
                if (!Schema::hasColumn('sales', 'terminal_id')) {
                    $table->string('terminal_id', 64)->nullable()->after('idempotency_key');
                }
            });
        }

        // 2. Add terminal_id to hold_invoices
        if (Schema::hasTable('hold_invoices')) {
            Schema::table('hold_invoices', function (Blueprint $table) {
                if (!Schema::hasColumn('hold_invoices', 'terminal_id')) {
                    $table->string('terminal_id', 64)->nullable()->after('reference_number');
                }
            });
        }

        // 3. Add idempotency_key and terminal_id to purchase_invoices
        if (Schema::hasTable('purchase_invoices')) {
            Schema::table('purchase_invoices', function (Blueprint $table) {
                if (!Schema::hasColumn('purchase_invoices', 'idempotency_key')) {
                    $table->string('idempotency_key', 64)->nullable()->unique()->after('invoice_number');
                }
                if (!Schema::hasColumn('purchase_invoices', 'terminal_id')) {
                    $table->string('terminal_id', 64)->nullable()->after('idempotency_key');
                }
            });
        }

        // 4. MariaDB / MySQL compatibility: widen patient_tokens.status from rigid ENUM to VARCHAR(30)
        //    so 'in_consultation', 'held', and 'skipped' statuses work identically to PostgreSQL.
        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true) && Schema::hasTable('patient_tokens')) {
            DB::statement("ALTER TABLE patient_tokens MODIFY COLUMN status VARCHAR(30) NOT NULL DEFAULT 'waiting'");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sales')) {
            Schema::table('sales', function (Blueprint $table) {
                if (Schema::hasColumn('sales', 'idempotency_key')) {
                    $table->dropUnique(['idempotency_key']);
                    $table->dropColumn('idempotency_key');
                }
                if (Schema::hasColumn('sales', 'terminal_id')) {
                    $table->dropColumn('terminal_id');
                }
            });
        }

        if (Schema::hasTable('hold_invoices')) {
            Schema::table('hold_invoices', function (Blueprint $table) {
                if (Schema::hasColumn('hold_invoices', 'terminal_id')) {
                    $table->dropColumn('terminal_id');
                }
            });
        }

        if (Schema::hasTable('purchase_invoices')) {
            Schema::table('purchase_invoices', function (Blueprint $table) {
                if (Schema::hasColumn('purchase_invoices', 'idempotency_key')) {
                    $table->dropUnique(['idempotency_key']);
                    $table->dropColumn('idempotency_key');
                }
                if (Schema::hasColumn('purchase_invoices', 'terminal_id')) {
                    $table->dropColumn('terminal_id');
                }
            });
        }
    }
};

