<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('car_quizzes', function (Blueprint $table) {
            $table->id();
            $table->date('quiz_date')->unique();
            $table->foreignId('car_id')->nullable()->constrained('cars')->nullOnDelete();
            // The right answer is kept apart from the car: the car may get another owner during the day.
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('option_user_ids');
            $table->foreignId('first_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('car_quiz_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('car_quiz_id')->constrained('car_quizzes')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('selected_user_id');
            $table->boolean('is_correct');
            $table->unsignedTinyInteger('points')->default(0);
            $table->timestamp('answered_at');
            $table->timestamps();

            $table->unique(['car_quiz_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('car_quiz_answers');
        Schema::dropIfExists('car_quizzes');
    }
};
