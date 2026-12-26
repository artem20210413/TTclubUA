<?php

namespace App\Console\Commands;

use App\Enum\EnumTelegramEvents;
use App\Notifications\AdHocMessageNotification;
use App\Notifications\Support\TelegramMessagePayload;
use App\Notifications\Support\TelegramRecipients;
use App\Services\Quiz\CarQuizService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

class CreateCarQuiz extends Command
{
    protected $signature = 'quiz:create';

    protected $description = 'Створити загадку дня гри «Чия це TT?», якщо її ще немає';

    public function handle(CarQuizService $quizzes): int
    {
        try {
            $quiz = $quizzes->current();
        } catch (\Throwable $e) {
            report($e);

            return $this->failed($e->getMessage());
        }

        if (! $quiz) {
            return $this->failed('немає авто з файлом фото або трьох власників з різними іменами.');
        }

        $date = $quiz->quiz_date->format('d.m.Y');
        $this->info($quiz->wasRecentlyCreated
            ? "Загадку на $date створено (id $quiz->id)."
            : "Загадка на $date вже є (id $quiz->id).");

        return self::SUCCESS;
    }

    private function failed(string $reason): int
    {
        $message = "Загадку «Чия це TT?» не створено: $reason";
        Log::warning($message);
        $this->error($message);

        try {
            Notification::send(
                TelegramRecipients::routes(EnumTelegramEvents::SYSTEM_ERRORS->getIds()),
                new AdHocMessageNotification(new TelegramMessagePayload(
                    text: '⚠️ '.htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                )),
            );
        } catch (\Throwable $e) {
            Log::error('Не вдалося сповістити чат системних помилок: '.$e->getMessage());
        }

        return self::FAILURE;
    }
}
