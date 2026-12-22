<?php

namespace App\Eloquent;

use App\Http\Controllers\Api\ApiException;
use App\Models\User;
use App\Notifications\ChangeNicknameNotification;
use App\Notifications\Support\TelegramRecipients;
use App\Services\Telegram\Dto\TelegramMessageDto;
use App\Services\Telegram\Dto\TelegramUserDto;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

class UserEloquent
{
    public static function search(Builder $query, string $search): Builder
    {
        if (! $search) {
            return $query;
        }

        $query->where(function ($q) use ($search) {
            $searchLicense = formatNormalizePlateNumber($search);
            $q->where('phone', 'like', "%{$search}%") // Поиск по номеру телефона
                ->orWhere('name', 'like', "%{$search}%") // Поиск по имени
                ->orWhere('telegram_nickname', 'like', "%{$search}%") // Поиск по нику в ТГ
                ->orWhereHas('cars', function ($carQuery) use ($search) { // Поиск по авто
                    $carQuery = CarEloquent::search($carQuery, $search);
                });
        });

        return $query;
    }

    /**
     * Active TT members whose birthday is celebrated within $days days counting today
     * (1 = today only), nearest first, then by name. 29 Feb is celebrated on 1 Mar in non-leap years.
     *
     * @return Collection<int, User>
     */
    public static function getBirthdayPeople(int $days): Collection
    {
        $today = Carbon::today();

        // An explicit list of month-days instead of BETWEEN keeps windows across 31 Dec → 1 Jan working.
        $monthDays = [];
        for ($offset = 0; $offset < $days; $offset++) {
            $date = $today->copy()->addDays($offset);
            $monthDays[] = $date->format('m-d');
            if ($date->format('m-d') === '03-01' && ! $date->isLeapYear()) {
                $monthDays[] = '02-29';
            }
        }

        if ($monthDays === []) {
            return new Collection;
        }

        return User::query()
            ->where('active', true)
            ->where('is_tt', true)
            ->whereIn(DB::raw("DATE_FORMAT(birth_date, '%m-%d')"), $monthDays)
            ->orderBy('name')
            ->get()
            // Stable sort: members with the same birthday keep the name order from the query.
            ->sortBy(fn (User $user) => $user->daysUntilBirthday($today))
            ->values();
    }

    public static function getNewMembersLastNDays(int $days): Collection
    {
        $fromDate = Carbon::today()->subDays($days);

        return User::query()
            ->where('created_at', '>=', $fromDate)->where('active', 1)
            ->orderBy('created_at', 'desc')
            ->get();
    }

    public static function countUsersWithCars(): int
    {
        return User::whereHas('cars')->count();
    }

    /**
     * @param  int  $UserTgId
     * @param  array|null  $contact
     *
     * @throws ApiException
     */
    public static function updateByTg(TelegramMessageDto $messageDto): ?User
    {
        $user = User::query()->where('telegram_id', $messageDto->getFrom()->getId())->first();
        if ($user) {
            $newNickname = $messageDto->getFrom()->getUsername();

            if ($user->telegram_nickname !== $newNickname) {
                $user->telegram_nickname = $newNickname;
                $user->save();
                //                self::sendInfoByChangeNickname($messageDto, $user->telegram_nickname, $newNickname);
            }

            return $user;
        }
        if (! $messageDto->getContact()) {
            return null;
        }

        // Приймаємо лише власний контакт відправника. Telegram дозволяє переслати будь-який
        // контакт (наприклад, з телефонної книги), і без цієї перевірки можна було б
        // перезаписати telegram_id / нік чужого акаунта, знаючи лише номер телефону.
        $contactUserId = $messageDto->getContactUserId();
        $fromId = $messageDto->getFrom()?->getId();

        if (empty($contactUserId) || empty($fromId) || $contactUserId !== $fromId) {
            Log::warning('Спроба прив\'язки чужого контакту в Telegram', [
                'from_id' => $fromId,
                'contact_user_id' => $contactUserId,
            ]);

            throw new ApiException('❗ Надішліть, будь ласка, власний номер телефону кнопкою «Надіслати номер».');
        }

        $phone = str_replace('+', '', (string) $messageDto->getContactPhone());
        $user = User::query()->where('phone', $phone)->first();

        if (! $user) {
            throw new ApiException("❗ Ми не знайшли ваш акаунт. Переконайтесь, що ви зареєстровані. Номер '$phone'");
        }

        $user->telegram_id = $contactUserId;
        //        if ($messageDto->getFrom()->getFirstName() !== null)
        $user->telegram_nickname = $messageDto->getFrom()->getUsername();
        $user->phone_verified_at = Carbon::now();
        $user->save();

        return $user;
    }

    public static function searchUser(TelegramUserDto $telegramUserDto): ?User
    {
        return User::query()->where('telegram_id', $telegramUserDto->getId())->first();
    }

    private static function sendInfoByChangeNickname(TelegramMessageDto $messageDto, ?string $oldNickname, ?string $newNickname)
    {
        try {
            Notification::send(
                TelegramRecipients::routes([$messageDto->getFrom()->getId()]),
                new ChangeNicknameNotification($oldNickname, $newNickname)
            );
        } catch (\Throwable $e) {
            Log::error($e->getMessage());
        }
    }
}
