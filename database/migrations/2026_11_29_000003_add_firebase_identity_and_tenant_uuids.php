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
        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table) {
                if (!Schema::hasColumn('users', 'uuid')) {
                    $table->string('uuid', 36)->nullable()->unique()->after('id');
                }
                if (!Schema::hasColumn('users', 'firebase_uid')) {
                    $table->string('firebase_uid', 128)->nullable()->unique()->after('uuid');
                }
                if (!Schema::hasColumn('users', 'firebase_linked_at')) {
                    $table->timestamp('firebase_linked_at')->nullable()->after('firebase_uid');
                }
                if (!Schema::hasColumn('users', 'pharmacy_id')) {
                    $table->string('pharmacy_id', 64)->nullable()->after('firebase_linked_at');
                }
                if (!Schema::hasColumn('users', 'branch_id')) {
                    $table->string('branch_id', 64)->nullable()->after('pharmacy_id');
                }
            });

            // Backfill stable UUIDs for existing users without touching IDs or passwords
            DB::table('users')
                ->whereNull('uuid')
                ->orderBy('id')
                ->chunkById(100, function ($users) {
                    foreach ($users as $user) {
                        DB::table('users')
                            ->where('id', $user->id)
                            ->update(['uuid' => (string) Str::uuid()]);
                    }
                });
        }

        if (Schema::hasTable('account_profiles')) {
            Schema::table('account_profiles', function (Blueprint $table) {
                if (!Schema::hasColumn('account_profiles', 'pharmacy_uuid')) {
                    $table->string('pharmacy_uuid', 36)->nullable()->after('id');
                }
                if (!Schema::hasColumn('account_profiles', 'branch_uuid')) {
                    $table->string('branch_uuid', 36)->nullable()->after('pharmacy_uuid');
                }
            });

            DB::table('account_profiles')
                ->whereNull('pharmacy_uuid')
                ->orderBy('id')
                ->each(function ($profile) {
                    DB::table('account_profiles')
                        ->where('id', $profile->id)
                        ->update([
                            'pharmacy_uuid' => (string) Str::uuid(),
                            'branch_uuid' => (string) Str::uuid(),
                        ]);
                });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table) {
                if (Schema::hasColumn('users', 'branch_id')) {
                    $table->dropColumn('branch_id');
                }
                if (Schema::hasColumn('users', 'pharmacy_id')) {
                    $table->dropColumn('pharmacy_id');
                }
                if (Schema::hasColumn('users', 'firebase_linked_at')) {
                    $table->dropColumn('firebase_linked_at');
                }
                if (Schema::hasColumn('users', 'firebase_uid')) {
                    $table->dropUnique(['firebase_uid']);
                    $table->dropColumn('firebase_uid');
                }
                if (Schema::hasColumn('users', 'uuid')) {
                    $table->dropUnique(['uuid']);
                    $table->dropColumn('uuid');
                }
            });
        }

        if (Schema::hasTable('account_profiles')) {
            Schema::table('account_profiles', function (Blueprint $table) {
                if (Schema::hasColumn('account_profiles', 'branch_uuid')) {
                    $table->dropColumn('branch_uuid');
                }
                if (Schema::hasColumn('account_profiles', 'pharmacy_uuid')) {
                    $table->dropColumn('pharmacy_uuid');
                }
            });
        }
    }
};

