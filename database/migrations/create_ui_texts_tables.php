<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The UI texts, images, files and icons (YSiteKit\UiTexts) - for a new site; a table that exists is left as it is. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ui_texts')) {
            Schema::create('ui_texts', function (Blueprint $table) {
                $table->id();
                $table->string('context')->default('default');
                $table->string('key');
                $table->longText('value')->nullable();
                $table->enum('type', ['text', 'html'])->default('text');
                $table->string('language')->default(config('app.locale'));
                $table->timestamps();
                $table->unique(['context', 'key', 'language']);
            });
        }

        if (! Schema::hasTable('ui_images')) {
            Schema::create('ui_images', function (Blueprint $table) {
                $table->id();
                $table->string('context')->default('default');
                $table->string('key');
                $table->foreignId('media_file_id')->nullable()->constrained()->nullOnDelete();
                $table->unsignedInteger('recommended_width')->nullable();
                $table->unsignedInteger('recommended_height')->nullable();
                $table->unsignedInteger('default_recommended_width')->nullable();
                $table->string('language')->default(config('app.locale'));
                $table->timestamps();
                $table->unique(['context', 'key', 'language']);
            });
        }

        if (! Schema::hasTable('ui_files')) {
            Schema::create('ui_files', function (Blueprint $table) {
                $table->id();
                $table->string('context')->default('default');
                $table->string('key');
                $table->foreignId('media_file_id')->nullable()->constrained()->nullOnDelete();
                $table->string('language')->default(config('app.locale'));
                $table->timestamps();
                $table->unique(['context', 'key', 'language']);
            });
        }

        if (! Schema::hasTable('ui_icons')) {
            Schema::create('ui_icons', function (Blueprint $table) {
                $table->id();
                $table->string('context');
                $table->string('key', 100);
                $table->string('name', 100);
                $table->string('weight', 10);
                $table->timestamps();
                $table->unique(['context', 'key']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ui_icons');
        Schema::dropIfExists('ui_files');
        Schema::dropIfExists('ui_images');
        Schema::dropIfExists('ui_texts');
    }
};
