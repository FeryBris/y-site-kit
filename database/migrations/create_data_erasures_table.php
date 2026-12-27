<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_erasures', function (Blueprint $table) {
            $table->id();
            $table->string('reason', 20);
            $table->timestamp('requested_at')->nullable();
            $table->foreignId('erased_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('summary');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_erasures');
    }
};
