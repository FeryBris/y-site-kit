<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use YSiteKit\PageViews\ShortIp;

/** Short addresses in the page views (ShortIp): the visitor hash the counts read. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('page_views') && ! Schema::hasColumn('page_views', 'visitor')) {
            Schema::table('page_views', function (Blueprint $table) {
                $table->string('visitor', 32)->nullable()->after('ip')->index();
            });
        }

        ShortIp::forgetColumn('page_views');
    }

    public function down(): void
    {
        if (Schema::hasTable('page_views') && Schema::hasColumn('page_views', 'visitor')) {
            Schema::table('page_views', function (Blueprint $table) {
                $table->dropIndex(['visitor']);
                $table->dropColumn('visitor');
            });
        }

        ShortIp::forgetColumn('page_views');
    }
};
