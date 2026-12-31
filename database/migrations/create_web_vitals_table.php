<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The web-vitals module: a day's counts per page, device, metric and bucket (no visitor data). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('web_vitals')) {
            return;
        }

        Schema::create('web_vitals', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->string('page', 150);
            $table->string('device', 10);
            $table->string('metric', 4);
            $table->unsignedTinyInteger('bucket');
            $table->unsignedInteger('hits')->default(0);
            $table->unique(['date', 'page', 'device', 'metric', 'bucket']);
            $table->index(['page', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('web_vitals');
    }
};
