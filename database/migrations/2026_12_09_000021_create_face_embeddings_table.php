<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('face_embeddings')) {
            Schema::create('face_embeddings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('face_image_id')->nullable()->constrained('face_images')->nullOnDelete();
                $table->json('embedding');
                $table->string('model_version', 64)->index();
                $table->string('source', 32)->default('mobile');
                $table->float('quality_score')->nullable();
                $table->boolean('is_active')->default(true)->index();
                $table->timestamp('enrolled_at')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'model_version', 'is_active'], 'face_emb_user_model_active_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('face_embeddings');
    }
};
