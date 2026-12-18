<?php

namespace App\Http\Controllers;

use App\Eloquent\UserEloquent;
use App\Enum\EnumTelegramEvents;
use App\Exports\UserExport;
use App\Http\Controllers\Api\ApiException;
use App\Http\Requests\User\UpdateUserByAdminRequest;
use App\Http\Requests\User\UpdateUserRequest;
use App\Http\Resources\Car\CarResource;
use App\Http\Resources\User\UserResource;
use App\Http\Resources\User\UserWithCarsResource;
use App\Models\User;
use App\Notifications\AdHocMessageNotification;
use App\Notifications\Support\TelegramMessagePayload;
use App\Notifications\Support\TelegramRecipients;
use App\Services\Telegram\MemberDossierSender;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Maatwebsite\Excel\Facades\Excel;

class UserController extends Controller
{
    public function user(Request $request)
    {
        return success(data: ['user' => new UserWithCarsResource($request->user())]);
    }

    public function getUser(User $user, Request $request)
    {
        return success(data: new UserWithCarsResource($user));
    }

    /**
     * Надсилає актуальне досьє учасника в особистий Telegram адміна, що робить запит.
     */
    public function resendDossier(User $user, Request $request)
    {
        try {
            MemberDossierSender::send($user, $request->user());

            return success(message: 'Досьє надіслано вам у Telegram.');
        } catch (ApiException $e) {
            return error($e);
        }
    }

    public function search(Request $request)
    {
        $search = str_replace(' ', '%', trim($request->search ?? ''));
        $query = User::query();
        $query = UserEloquent::search($query, $search);
        $query->orderBy('created_at', 'desc');

        return success(data: UserWithCarsResource::collection($query->paginate(15)));
    }

    public function all(Request $request)
    {
        return success(data: ['users' => UserResource::collection(User::all())]);
    }

    public function deleteAccount(Request $request)
    {
        /** @var User $user */
        $user = $request->user();
        $user->active = false;
        $user->save();

        $user->tokens()->delete();

        return success(message: 'account deleted');
    }

    public function myCars(Request $request)
    {
        /** @var User $user */
        $user = $request->user();

        return success(data: CarResource::collection($user->cars));
    }

    public function update(UpdateUserRequest $request)
    {
        try {
            /** @var User $user */
            $user = $request->user();

            $user->updateCustom($request);

            return success(message: 'Користувача успішно оновлено', data: ['user' => new UserResource($user->refresh())]);

        } catch (ApiException $e) {
            return error($e);
        }
    }

    public function updateById(int $id, UpdateUserByAdminRequest $request)
    {
        try {
            /** @var User $user */
            $user = User::findOrFail($id);

            $user->updateCustom($request);

            if ($request->has('roles')) {
                $user->syncRolesByAdmin((array) $request->validated('roles'));
            }

            return success(message: 'Користувача успішно оновлено', data: ['user' => new UserResource($user)]);

        } catch (ApiException $e) {
            return error($e);
        }
    }

    public function userChangeActive(User $user, UpdateUserRequest $request)
    {
        try {
            if ($request->user()->id === $user->id) {
                throw new ApiException('Власний статус міняти заборонено', 1, 403);
            }

            $user->active = ! $user->active;
            $user->save();

            return success(message: 'Користувача успішно оновлено', data: ['user' => new UserResource($user)]);

        } catch (ApiException $e) {
            return error($e);
        }
    }

    public function export()
    {
        $q = User::query()->with('cars');
        $users = $q->get();

        if ($users->isEmpty()) {
            return response()->json(['message' => 'Empty'], 404);
        }

        $fileName = 'users_'.now()->format('Y-m-d_H-i-s').'.xlsx';
        $relativePath = 'exports/'.$fileName; // относительно storage/app
        Excel::store(new UserExport($users), $relativePath);

        $absolutePath = storage_path('app/private/'.$relativePath);
        //
        Notification::send(
            TelegramRecipients::routes(EnumTelegramEvents::EXPORT_USERS->getIds()),
            new AdHocMessageNotification(new TelegramMessagePayload(text: 'Ось усі користувачі 🧾', document: $absolutePath))
        );

        if (file_exists($absolutePath)) {
            unlink($absolutePath);
        }

        return response()->json([
            'status' => 'ok',
        ]);
    }
}
