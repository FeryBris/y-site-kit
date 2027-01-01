<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The feature-switches module: the superadmin's on / off for a feature, while it differs from config/features.php. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('feature_switches')) {
            return;
        }

        Schema::create('feature_switches', function (Blueprint $table) {
            $table->id();
            $table->string('key', 64)->unique();
            $table->boolean('enabled');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feature_switches');
    }
};
