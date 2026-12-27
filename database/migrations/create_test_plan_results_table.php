<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('test_plan_results', function (Blueprint $table) {
            $table->id();
            $table->string('case_key');
            $table->string('status', 16)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['case_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('test_plan_results');
    }
};
