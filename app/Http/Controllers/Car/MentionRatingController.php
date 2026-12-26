<?php

namespace App\Http\Controllers\Car;

use App\Http\Controllers\Controller;
use App\Http\Requests\Mention\MentionRatingRequest;
use App\Services\Mention\MentionRatingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;

class MentionRatingController extends Controller
{
    public function __construct(private readonly MentionRatingService $rating) {}

    public function summary(MentionRatingRequest $request): JsonResponse
    {
        return success(data: $this->rating->summary($request->user(), $request->period()));
    }

    public function hunters(MentionRatingRequest $request): JsonResponse
    {
        return success(data: JsonResource::collection($this->rating->huntersPage($request->period())));
    }

    public function cars(MentionRatingRequest $request): JsonResponse
    {
        return success(data: JsonResource::collection($this->rating->carsPage($request->period())));
    }
}
