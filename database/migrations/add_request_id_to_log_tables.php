<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The request each error, sent e-mail and audit entry came from, so an
 * error's page can show what else that request did. Only the tables the
 * site has (each comes with its module); new sites get the column from
 * the create migrations, so this is a no-op there.
 */
return new class extends Migration
{
    private const TABLES = ['error_logs', 'email_logs', 'audit_logs'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'request_id')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->string('request_id', 64)->nullable()->index();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasColumn($table, 'request_id')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->dropIndex(['request_id']);
                    $blueprint->dropColumn('request_id');
                });
            }
        }
    }
};
