<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Desk-user self-service: optional one-to-one link users.extension_id → ipphone.id.
     */
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }
        if (! Schema::hasColumn('users', 'extension_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('extension_id')->nullable()->after('endpoint');
            });
        }

        try {
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS users_extension_id_unique ON users(extension_id) WHERE extension_id IS NOT NULL');
        } catch (\Throwable) {
            // SQLite unique index may already exist from the package apply script.
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'extension_id')) {
            return;
        }
        try {
            DB::statement('DROP INDEX IF EXISTS users_extension_id_unique');
        } catch (\Throwable) {
            // ignore
        }
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('extension_id');
        });
    }
};
