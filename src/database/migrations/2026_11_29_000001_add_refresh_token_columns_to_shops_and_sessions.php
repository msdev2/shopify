<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('shops')) {
            Schema::table('shops', function (Blueprint $table) {
                if (!Schema::hasColumn('shops', 'refresh_token')) {
                    $table->string('refresh_token')->nullable()->after('access_token');
                }
                if (!Schema::hasColumn('shops', 'refresh_token_expires_at')) {
                    $table->dateTime('refresh_token_expires_at')->nullable()->after('expires_at');
                }
            });
        }

        if (Schema::hasTable('sessions')) {
            Schema::table('sessions', function (Blueprint $table) {
                if (!Schema::hasColumn('sessions', 'refresh_token')) {
                    $table->string('refresh_token')->nullable()->after('access_token');
                }
                if (!Schema::hasColumn('sessions', 'refresh_token_expires_at')) {
                    $table->dateTime('refresh_token_expires_at')->nullable()->after('expires_at');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('shops')) {
            Schema::table('shops', function (Blueprint $table) {
                $cols = array_filter(['refresh_token', 'refresh_token_expires_at'], fn ($c) => Schema::hasColumn('shops', $c));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('sessions')) {
            Schema::table('sessions', function (Blueprint $table) {
                $cols = array_filter(['refresh_token', 'refresh_token_expires_at'], fn ($c) => Schema::hasColumn('sessions', $c));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
