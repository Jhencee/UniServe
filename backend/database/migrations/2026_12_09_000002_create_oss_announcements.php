<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('oss_announcements')) return;

        Schema::create('oss_announcements', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->string('title', 180);
            $table->longText('content');
            $table->string('image_path', 255)->nullable();
            $table->string('status', 20)->default('draft');
            $table->boolean('is_pinned')->default(false);
            $table->dateTime('publish_at');
            $table->dateTime('expires_at')->nullable();
            $table->string('created_by', 80);
            $table->string('published_by', 80)->nullable();
            $table->string('updated_by', 80)->nullable();
            $table->timestamps();
            $table->index(['status', 'publish_at', 'expires_at'], 'oss_ann_public_idx');
            $table->index(['is_pinned', 'publish_at'], 'oss_ann_pinned_idx');
            $table->index(['created_by', 'created_at'], 'oss_ann_owner_idx');
            $table->index(['published_by'], 'oss_ann_publisher_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('oss_announcements');
    }
};
