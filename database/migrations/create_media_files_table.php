<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The media library (YSiteKit\Media\MediaFile) - for a new site; one that has the table keeps its own. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('media_files')) {
            return;
        }

        Schema::create('media_files', function (Blueprint $table) {
            $table->id();
            $table->string('note')->nullable();
            $table->string('filename');
            $table->string('original_name');
            $table->string('mime_type');
            $table->string('extension', 20)->nullable();
            $table->string('path');
            $table->string('disk')->default('public');
            $table->string('sha256', 64)->nullable()->index();
            $table->string('original_sha256', 64)->nullable()->index();
            $table->string('source_sha256', 64)->nullable()->index();
            $table->string('status', 20)->default('created')->index();
            $table->text('processing_error')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->json('variants')->nullable();
            $table->unsignedTinyInteger('focal_x')->nullable();
            $table->unsignedTinyInteger('focal_y')->nullable();
            $table->unsignedBigInteger('size');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->nullableMorphs('mediable');
            // What the picture shows, per language (the site's model translates it).
            $table->json('alt')->nullable();
            $table->boolean('is_admin_only')->default(false)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_files');
    }
};
