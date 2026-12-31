<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The search-stats module: each normalised query's searches per day (no user data). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('search_stats')) {
            return;
        }

        Schema::create('search_stats', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->string('query', 100);
            $table->unsignedInteger('searches')->default(0);
            $table->unsignedInteger('no_results')->default(0);
            $table->unsignedInteger('results')->default(0);
            $table->unique(['date', 'query']);
            $table->index('query');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('search_stats');
    }
};
