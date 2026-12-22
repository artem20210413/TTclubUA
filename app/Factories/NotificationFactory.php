<?php

namespace App\Factories;

use App\Enum\NotificationsPushType;
use App\Models\Event;
use App\Models\Mention;
use App\Models\User;
use Carbon\CarbonInterface;

class NotificationFactory
{
    /**
     * Формування сповіщення про "Фа-Фа" (Mention)
     */
    public static function mentionCreated(Mention $mention): array
    {
        $caughtUser = $mention->caughtUser;

        return [
            'user_id' => $mention->caught_user_id,
            'title' => 'Тебе зловили! 📸',
            'body' => "{$caughtUser->name} помітив твою ТТшку - {$mention->car->getGeneralLicensePlate()}.",
            'type' => NotificationsPushType::FA_FA,
            'data' => [
                'mention_id' => $mention->id,
                'car_id' => $mention->car_id,
                // Хто привітав: застосунок відкриває його профіль по тапу на пуш.
                'sender_id' => $mention->owner_id,
            ],
        ];
    }

    /**
     * Формування сповіщення про нове повідомлення (приклад)
     */
    public static function newMessage(User $user, $senderName, $chatId): array
    {
        return [
            'user_id' => $user->id,
            'title' => 'Новое сообщение 💬',
            'body' => "Пользователь $senderName прислал вам сообщение.",
            'type' => NotificationsPushType::MESSAGE,
            'data' => [
                'chat_id' => $chatId,
            ],
        ];
    }

    /**
     * A new TT Club meeting for one member (specs/015-event-attend, FR-010, FR-015).
     */
    public static function eventCreated(Event $event, int $userId, CarbonInterface $deliverAt): array
    {
        return self::eventPush($event, $userId, 'new_event', $deliverAt);
    }

    /**
     * A reminder before a meeting: $kind is reminder_day (24 h) or reminder_hour (2 h) (FR-009, FR-015).
     */
    public static function eventReminder(Event $event, int $userId, string $kind, CarbonInterface $deliverAt): array
    {
        return self::eventPush($event, $userId, $kind, $deliverAt);
    }

    private static function eventPush(Event $event, int $userId, string $kind, CarbonInterface $deliverAt): array
    {
        $params = self::eventTextParams($event, $deliverAt);

        return [
            'user_id' => $userId,
            'title' => __("events.push.{$kind}.title"),
            'body' => __("events.push.{$kind}.body", $params),
            'type' => NotificationsPushType::EVENT,
            'data' => [
                'event_id' => $event->id,
                'kind' => $kind,
            ],
        ];
    }

    /**
     * The day word is counted from when the push reaches the phone, so a reminder delayed to the
     * morning still says «сьогодні» correctly.
     *
     * @return array<string, string>
     */
    private static function eventTextParams(Event $event, CarbonInterface $deliverAt): array
    {
        $date = $event->event_date;

        $day = match (true) {
            $date->isSameDay($deliverAt) => __('events.day.today'),
            $date->isSameDay($deliverAt->copy()->addDay()) => __('events.day.tomorrow'),
            default => $date->format('d.m'),
        };

        return [
            'title' => $event->title,
            'day' => $day,
            'time' => $date->format('H:i'),
            'place' => $event->place ? __('events.place_suffix', ['place' => $event->place]) : '',
        ];
    }
}
