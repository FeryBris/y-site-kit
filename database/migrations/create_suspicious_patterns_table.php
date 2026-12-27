<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use YSiteKit\Threats\SuspiciousPattern;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suspicious_patterns', function (Blueprint $table) {
            $table->id();
            // Matched anywhere in a missing page's address, any case.
            $table->string('pattern')->unique();
            $table->string('note')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        SuspiciousPattern::seedDefaults();
    }

    public function down(): void
    {
        Schema::dropIfExists('suspicious_patterns');
    }
};
