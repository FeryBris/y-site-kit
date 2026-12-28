<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_logs', function (Blueprint $table) {
            $table->id();
            $table->string('notifiable_type')->nullable();
            $table->unsignedBigInteger('notifiable_id')->nullable();
            $table->string('to')->nullable();
            $table->string('notification_class');
            $table->string('channel')->default('mail');
            $table->string('subject')->nullable();
            $table->string('request_id', 64)->nullable()->index();
            $table->timestamp('sent_at')->useCurrent();
            $table->timestamps();
            $table->index(['notifiable_type', 'notifiable_id', 'notification_class'], 'email_logs_notifiable_notification_idx');
            $table->index(['notifiable_type', 'notifiable_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_logs');
    }
};
