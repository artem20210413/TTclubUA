<?php

namespace App\Console\Commands;

use App\Services\Quiz\CarQuizService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class CreateCarQuiz extends Command
{
    protected $signature = 'quiz:create';

    protected $description = 'Створити загадку дня гри «Чия це TT?», якщо її ще немає';

    public function handle(CarQuizService $quizzes): int
    {
        $quiz = $quizzes->createToday();

        if (! $quiz) {
            $message = 'Загадку «Чия це TT?» не створено: немає авто з файлом фото або трьох власників з різними іменами.';
            Log::warning($message);
            $this->error($message);

            return self::FAILURE;
        }

        $date = $quiz->quiz_date->format('d.m.Y');
        $this->info($quiz->wasRecentlyCreated
            ? "Загадку на $date створено (id $quiz->id)."
            : "Загадка на $date вже є (id $quiz->id).");

        return self::SUCCESS;
    }
}
