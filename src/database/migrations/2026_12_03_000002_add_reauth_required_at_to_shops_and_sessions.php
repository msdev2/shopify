<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('shops') && !Schema::hasColumn('shops', 'reauth_required_at')) {
            Schema::table('shops', function (Blueprint $table) {
                $after = Schema::hasColumn('shops', 'refresh_token_expires_at')
                    ? 'refresh_token_expires_at'
                    : 'expires_at';
                $table->dateTime('reauth_required_at')->nullable()->after($after);
            });
        }

        if (Schema::hasTable('sessions') && !Schema::hasColumn('sessions', 'reauth_required_at')) {
            Schema::table('sessions', function (Blueprint $table) {
                $after = Schema::hasColumn('sessions', 'refresh_token_expires_at')
                    ? 'refresh_token_expires_at'
                    : 'expires_at';
                $table->dateTime('reauth_required_at')->nullable()->after($after);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('shops') && Schema::hasColumn('shops', 'reauth_required_at')) {
            Schema::table('shops', function (Blueprint $table) {
                $table->dropColumn('reauth_required_at');
            });
        }

        if (Schema::hasTable('sessions') && Schema::hasColumn('sessions', 'reauth_required_at')) {
            Schema::table('sessions', function (Blueprint $table) {
                $table->dropColumn('reauth_required_at');
            });
        }
    }
};
