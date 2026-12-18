<?php

namespace App\Eloquent;

use App\Enum\EnumTypeMedia;
use App\Enum\EnumUserRoles;
use App\Http\Controllers\Api\ApiException;
use App\Http\Requests\MentionRequest;
use App\Models\Car;
use App\Models\Mention;
use App\Models\Registration;
use App\Models\User;
use App\Services\Image\ImageWebpService;
use App\Services\Validator\Elements\CarsValidator;
use App\Services\Validator\Elements\UserValidator;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RegistrationEloquent
{
    //    public static function create(Car $car, MentionRequest $request): Mention
    //    {
    //
    //        $owner = auth()->user();
    //
    //        $description = $request->description;
    //
    //
    //        $mention = new Mention();
    //        $mention->owner_id = $owner->id;
    //        $mention->car_id = $car->id;
    //        $mention->description = $description;
    //        $mention->save();
    //
    //        if ($file = $request->file('file')) {
    //            $imageWebp = new ImageWebpService($file);
    //            $imageWebp->convert(EnumImageQuality::HD);
    //            $imageWebp->save($mention, EnumTypeMedia::PHOTO_MENTION);
    //        }
    //
    //        return $mention;
    // }

    public static function delete(Registration $registration): ?bool
    {
        if ($registration->hasMedia(EnumTypeMedia::PROFILE_PICTURE->value)) {
            $registration->getMedia(EnumTypeMedia::PROFILE_PICTURE->value)->each->delete();
        }
        if ($registration->hasMedia(EnumTypeMedia::PHOTO_COLLECTION->value)) {
            $registration->getMedia(EnumTypeMedia::PHOTO_COLLECTION->value)->each->delete();
        }

        return $registration->delete();
    }

    public static function validator(Registration $registration)
    {
        $data = json_decode($registration->json, true);

        $validator = new UserValidator;
        $validator
            ->setNext(new CarsValidator);

        return $validator->validate($data);
    }

    /**
     * Approves the application: creates the member from it and marks it approved.
     *
     * Shared by the app (API) and the Telegram buttons. The row is re-read under a lock, so two
     * admins confirming at the same moment cannot create two accounts: the second one waits and
     * then gets "already approved". Run the validator before calling this.
     *
     * @param  string  $source  where the decision came from, for the log: 'app' or 'telegram'
     * @param  bool  $onlyPending  refuse an inactive (rejected) application too. The app may approve
     *                             a deactivated application, the Telegram buttons may not: there a
     *                             rejection pressed a moment earlier must win.
     *
     * @throws ApiException when the application is already approved (or not pending, see $onlyPending)
     */
    public static function approve(Registration $registration, User $admin, string $source, bool $onlyPending = false): User
    {
        $user = DB::transaction(function () use ($registration, $onlyPending) {
            $locked = Registration::query()->lockForUpdate()->findOrFail($registration->id);

            if ($locked->approve || ($onlyPending && ! $locked->active)) {
                throw new ApiException('Користувач вже створено.', 0, 401);
            }

            $user = self::create($locked);

            $locked->active = false;
            $locked->approve = true;
            $locked->save();

            return $user;
        });

        $registration->refresh();
        self::logDecision($registration, 'approved', $admin, $source, ['member_id' => $user->id]);

        return $user;
    }

    /**
     * Rejects a pending application: the same state as deactivation in the app (inactive, not
     * approved), so it can still be re-activated and is removed by clear:registration later.
     *
     * @return bool false when the application was no longer pending (nothing changed)
     */
    public static function reject(Registration $registration, User $admin, string $source): bool
    {
        $rejected = DB::transaction(function () use ($registration) {
            $locked = Registration::query()->lockForUpdate()->findOrFail($registration->id);

            if (! $locked->active || $locked->approve) {
                return false;
            }

            $locked->active = false;
            $locked->save();

            return true;
        });

        $registration->refresh();

        if ($rejected) {
            self::logDecision($registration, 'rejected', $admin, $source);
        }

        return $rejected;
    }

    /**
     * Deactivates a pending application or re-activates an inactive one (the app's change-active).
     *
     * @throws ApiException when the application is already approved
     */
    public static function toggleActive(Registration $registration, User $admin, string $source): Registration
    {
        DB::transaction(function () use ($registration) {
            $locked = Registration::query()->lockForUpdate()->findOrFail($registration->id);

            if ($locked->approve) {
                throw new ApiException('Користувач вже створено.', 0, 401);
            }

            $locked->active = ! $locked->active;
            $locked->save();
        });

        $registration->refresh();
        self::logDecision($registration, $registration->active ? 'returned' : 'rejected', $admin, $source);

        return $registration;
    }

    private static function logDecision(Registration $registration, string $outcome, User $admin, string $source, array $extra = []): void
    {
        Log::info('Рішення щодо заявки на вступ', [
            'registration_id' => $registration->id,
            'outcome' => $outcome,
            'admin_id' => $admin->id,
            'source' => $source,
        ] + $extra);
    }

    public static function create(Registration $registration)
    {
        $imageUrls = $registration->getMedia(EnumTypeMedia::PHOTO_COLLECTION->value);
        $profileImage = $registration->getMedia(EnumTypeMedia::PROFILE_PICTURE->value)->first();
        $data = json_decode($registration->json, true);
        $carData = $data['car'] ?? $data['cars'][0] ?? null;
        //        dd($car);
        $user = new User;
        $user->name = $data['name'];
        $user->setPhone($data['phone']);
        $user->email = $user->phone.'@email';
        $user->birth_date = $data['birth_date'] ? Carbon::create($data['birth_date'])->format('Y-m-d') : null;
        $user->password = $registration->password;
        $user->telegram_nickname = isset($data['telegram_nickname']) ? str_replace('@', '', $data['telegram_nickname']) : null;
        $user->why_tt = $data['why_tt'] ?? null;
        $user->mail_address = $data['mail_address'] ?? null;
        $user->instagram_nickname = $data['instagram_nickname'];
        $user->occupation_description = $data['occupation_description'];
        $user->is_tt = isset($carData) ? true : false;
        $user->save();

        if (isset($carData)) {
            $user->addRoleEnum(EnumUserRoles::TTOWNER);
        }

        if (isset($data['cities_model'][0])) {
            $user->cities()->sync([$data['cities_model'][0]['id']]);
        }

        if ($profileImage) {
            $user->addMedia($profileImage->getPath())
                ->preservingOriginal()
                ->toMediaCollection(EnumTypeMedia::PROFILE_PICTURE->value);

            // Medialibrary deletes the file at once, so only after the approval is committed:
            // a rolled-back approval must leave the application's photos intact.
            DB::afterCommit(fn () => $profileImage->delete());
        }

        if ($carData) {
            $img = $imageUrls[0] ?? null;
            $car = new Car;
            $car->user_id = $user->id;
            $car->gene_id = $carData['gene']['id'] ?? null;
            $car->color_id = $carData['color']['id'] ?? null;
            $car->model_id = $carData['model']['id'] ?? null;
            $car->vin_code = $carData['vin_code'] ?? null;
            $car->license_plate = formatNormalizePlateNumber($carData['license_plate'] ?? null);
            $car->personalized_license_plate = formatNormalizePlateNumber($carData['personalized_license_plate'] ?? null);

            $car->save();
            if ($img) {
                $car->addMedia($img->getPath())
                    ->preservingOriginal()
                    ->toMediaCollection(EnumTypeMedia::PHOTO_COLLECTION->value);

                DB::afterCommit(fn () => $img->delete());
            }
        }
        //        foreach ($data['cars'] ?? [] as $key => $carData) {
        //
        //            $img = $imageUrls[$key] ?? null;
        //            $car = new Car();
        //            $car->user_id = $user->id;
        //            $car->gene_id = $carData['gene']['id'] ?? null;
        //            $car->color_id = $carData['color']['id'] ?? null;
        //            $car->model_id = $carData['model']['id'] ?? null;
        //            $car->vin_code = $carData['vin_code'] ?? null;
        //            $car->license_plate = formatNormalizePlateNumber($carData['license_plate'] ?? null);
        //            $car->personalized_license_plate = formatNormalizePlateNumber($carData['personalized_license_plate'] ?? null);
        //
        //            $car->save();
        //            if ($img) {
        //                $car->addMedia($img->getPath())
        //                    ->preservingOriginal()
        //                    ->toMediaCollection(EnumTypeMedia::PHOTO_COLLECTION->value);
        //
        //                $img->delete();
        //            }
        //        }

        return $user;
    }
}
