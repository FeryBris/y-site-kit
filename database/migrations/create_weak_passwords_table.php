<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use YSiteKit\Passwords\WeakPassword;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weak_passwords', function (Blueprint $table) {
            $table->id();
            $table->string('password')->unique();
            $table->timestamps();
        });

        WeakPassword::seedDefaults();
    }

    public function down(): void
    {
        Schema::dropIfExists('weak_passwords');
    }
};
