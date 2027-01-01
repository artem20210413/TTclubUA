<?php

namespace App\Http\Controllers\Api;

use App\Enum\DrawStatus;
use App\Enum\EnumImageQuality;
use App\Enum\EnumTypeMedia;
use App\Http\Controllers\Controller;
use App\Http\Requests\Draw\StoreDrawRequest;
use App\Http\Requests\Draw\UpdateDrawRequest;
use App\Http\Resources\DrawResource;
use App\Http\Resources\PrizeResource;
use App\Models\Draw;
use App\Models\DrawResult;
use Illuminate\Http\Request;
use App\Models\Prize;
use App\Services\Image\ImageWebpService;
use Illuminate\Support\Facades\DB;

class DrawController extends Controller
{
    public function index()
    {
        // Past draws go last: the list is paged, so the app cannot group them itself.
        $draws = Draw::query()
            ->orderByRaw('status IN (?, ?)', [DrawStatus::FINISHED->value, DrawStatus::CANCELLED->value])
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->paginate(15);

        return success(data: DrawResource::collection($draws));
    }

    public function show(Draw $draw)
    {
        $draw->with(['participants.user', 'prizes']);

        return success(data: new DrawResource($draw));
    }

    public function store(StoreDrawRequest $request)
    {
        $draw = Draw::create($request->validated());

        if ($file = $request->file('file')) {
            $imageWebp = new ImageWebpService($file);
            $imageWebp->convert(EnumImageQuality::HD);
            $imageWebp->save($draw, EnumTypeMedia::PHOTO_DRAW);
        }

        return success(data: new DrawResource($draw->refresh()));
    }

    public function update(UpdateDrawRequest $request, Draw $draw)
    {
        $draw->update($request->validated());

        if ($file = $request->file('file')) {
            $imageWebp = new ImageWebpService($file);
            $imageWebp->convert(EnumImageQuality::HD);
            $imageWebp->save($draw, EnumTypeMedia::PHOTO_DRAW);
        }


        return success(data: new DrawResource($draw->refresh()));
    }


    public function rollPrize(Draw $draw, Prize $prize)
    {
        try {

            // Перевірки
            if ($prize->draw_id !== $draw->id) {
                abort(404, 'Приз не належить до цього розіграшу.');
            }
            if ($prize->winner_participant_id) {
                throw new ApiException('Цей приз вже було розіграно.', 100, 400);
            }

            if ($draw->participants->count() === 0) {
                throw new ApiException('Потрібен щонайменше один учасник.', 100, 400);
            }

            $participantsQuery = $draw->participants();

            // Якщо не дозволено вигравати кілька разів, виключаємо переможців
            if (!$draw->allow_multiple_wins) {
                $participantsQuery->where('is_winner', false);
            }

            $participants = $participantsQuery->get();

            if ($participants->isEmpty()) {
                throw new ApiException('Немає доступних учасників для розіграшу.', 100, 400);
            }

            // Створюємо "рулетку" з урахуванням ваги
//            $roulette = [];
//            foreach ($participants as $participant) {
//                for ($i = 0; $i < $participant->weight; $i++) {
//                    $roulette[] = $participant->id;
//                }
//            }
//            $winnerId = $roulette[array_rand($roulette)];

            // Створюємо "рулетку" з урахуванням ваги
            $weightedList = collect();
            foreach ($participants as $p) {
                for ($i = 0; $i < $p->weight; $i++) {
                    $weightedList->push($p);
                }
            }
            // Вибираємо переможця
            $winnerId = $weightedList->random();
            $winner = $participants->find($winnerId);

            DB::transaction(function () use ($prize, $winner, $draw) {
                // Оновлюємо приз
                $prize->update(['winner_participant_id' => $winner->id]);

                // Позначаємо учасника як переможця
                if (!$draw->allow_multiple_wins) {
                    $winner->update(['is_winner' => true]);
                }

                // Логуємо результат
                DrawResult::create([
                    'prize_id' => $prize->id,
                    'participant_id' => $winner->id,
                    'status' => 'confirmed',
                ]);

                // Перевіряємо, чи залишились нерозіграні призи
                $remainingPrizes = $draw->prizes()->whereNull('winner_participant_id')->count();
                if ($remainingPrizes === 0) {
                    $draw->update(['status' => DrawStatus::FINISHED]);
                }
            });

            return success(data: new PrizeResource($prize->fresh()));
        } catch (ApiException $e) {
            return error($e);
        }
    }

    public function resetPrize(Draw $draw, Prize $prize)
    {
        try {

            if ($prize->draw_id !== $draw->id) {
                abort(404, 'Приз не належить до цього розіграшу.');
            }
            if (!$prize->winner_participant_id) {
                throw new ApiException('Приз ще не було розіграно.', 100, 400);
            }

            $participant = $prize->winner;


            // Знімаємо позначку переможця з учасника, якщо потрібно
            if ($participant && !$draw->allow_multiple_wins) {
                // Перевіряємо, чи є у цього учасника інші виграші в цьому розіграші
                $otherWins = $draw->prizes()->where('winner_participant_id', $participant->id)->where('id', '!=', $prize->id)->count();
                if ($otherWins === 0) {
                    $participant->update(['is_winner' => false]);
                }
            }

            // Очищуємо переможця у приза
            $prize->update(['winner_participant_id' => null]);

            // Якщо розіграш був завершений, повертаємо його в активний статус
            if ($draw->status === DrawStatus::FINISHED) {
                $draw->update(['status' => DrawStatus::ACTIVE]);
            }
            return success(data: new PrizeResource($prize->fresh()));
        } catch (ApiException $e) {
            return error($e);
        }
    }

    public function eventDeleteImage(Draw $draw, string $mediaId)
    {
        try {
            $media = $draw->getMedia(EnumTypeMedia::PHOTO_DRAW->value)
                ->where('id', $mediaId)
                ->first();

            if (!$media) {
                throw new ApiException('Фото не знайдено');
            }

            $media->delete();

            return success(data: new DrawResource($draw));
        } catch (ApiException $e) {
            return error($e->getCode());
        }
    }

    public function eventAddImage(Draw $draw, Request $request)
    {
        if ($file = $request->file('file')) {
            $imageWebp = new ImageWebpService($file);
            $imageWebp->convert(EnumImageQuality::HD);
            $imageWebp->save($draw, EnumTypeMedia::PHOTO_DRAW);
        }

        return success(data: new DrawResource($draw));
    }

    public function destroy(Draw $draw)
    {
        $draw->delete();

        return response()->noContent();
    }

}
