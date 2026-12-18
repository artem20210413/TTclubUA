<?php

namespace App\Http\Controllers;

use App\Eloquent\RegistrationEloquent;
use App\Http\Controllers\Api\ApiException;
use App\Http\Resources\User\UserRegistrationResource;
use App\Http\Resources\User\UserWithCarsResource;
use App\Models\Registration;
use App\Notifications\RegistrationDecisionNotification;
use App\Services\Telegram\Sand\RegistrationSandToTo;
use Illuminate\Http\Request;

class RegistrationController extends Controller
{
    public function list(Request $request)
    {
        try {
            $r = Registration::query()->where('active', true)
                ->orderBy('created_at', 'desc')->paginate($request->perPage);

            return success(data: UserRegistrationResource::collection($r));
        } catch (ApiException $e) {
            return error($e);
        }
    }

    public function count(Request $request)
    {
        try {
            $r = Registration::query()->where('active', true);

            return success(data: ['count' => $r->count()]);
        } catch (ApiException $e) {
            return error($e);
        }
    }

    public function validator(Registration $registration)
    {
        try {
            $errors = RegistrationEloquent::validator($registration);

            if (! empty($errors)) {
                return response()->json([
                    'status' => 'error',
                    'messages' => $errors,
                ], 422);
            }

            return response()->json(['status' => 'ok']);

        } catch (ApiException $e) {
            return error($e);
        }
    }

    public function approve(Registration $registration)
    {
        try {

            if ($registration->approve) {
                throw new ApiException('Користувач вже створено.', 0, 401);
            }

            $errors = RegistrationEloquent::validator($registration);

            if (count($errors) > 0) {
                return success(
                    message: 'Створити неможливо',
                    data: [
                        'errors' => $errors,
                    ], status: 400);
            }

            $admin = auth()->user();
            $user = RegistrationEloquent::approve($registration, $admin, 'app');

            RegistrationSandToTo::updateDecision(
                $registration,
                RegistrationDecisionNotification::approvedLine($admin, $user),
                withButtons: false,
            );

            return success(data: new UserWithCarsResource($user));
        } catch (ApiException $e) {
            return error($e);
        }
    }

    public function changeActive(Registration $registration)
    {
        try {
            if ($registration->approve) {
                throw new ApiException('Користувач вже створено.', 0, 401);
            }

            $admin = auth()->user();
            RegistrationEloquent::toggleActive($registration, $admin, 'app');

            RegistrationSandToTo::updateDecision(
                $registration,
                $registration->active
                    ? RegistrationDecisionNotification::returnedLine($admin)
                    : RegistrationDecisionNotification::rejectedLine($admin),
                withButtons: (bool) $registration->active,
            );

            return success(data: new UserRegistrationResource($registration));
        } catch (ApiException $e) {
            return error($e);
        }
    }
}
