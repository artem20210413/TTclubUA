<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\ApiException;
use App\Http\Requests\CarQuiz\AnswerCarQuizRequest;
use App\Http\Resources\CarQuiz\CarQuizResource;
use App\Models\CarQuiz;
use App\Models\User;
use App\Services\Quiz\CarQuizService;
use App\Services\Quiz\CarQuizStatsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CarQuizController extends Controller
{
    public function __construct(
        private readonly CarQuizService $quizzes,
        private readonly CarQuizStatsService $stats,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return $this->quizResponse($this->quizzes->find($this->quizzes->today()), $request->user());
    }

    public function answer(AnswerCarQuizRequest $request, CarQuiz $quiz): JsonResponse
    {
        try {
            $this->quizzes->answer($quiz, $request->user(), $request->integer('user_id'));
            $this->stats->forgetRecords();

            return $this->quizResponse($quiz->refresh(), $request->user());
        } catch (ApiException $e) {
            return error($e);
        }
    }

    public function stats(Request $request): JsonResponse
    {
        return success(data: $this->stats->stats($request->user()));
    }

    private function quizResponse(?CarQuiz $quiz, User $user): JsonResponse
    {
        return success(data: [
            'quiz' => $quiz ? new CarQuizResource($quiz) : null,
            'me' => $this->stats->me($user),
        ]);
    }
}
