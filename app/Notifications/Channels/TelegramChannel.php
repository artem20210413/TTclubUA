<?php

namespace App\Notifications\Channels;

use App\Eloquent\TelegramLoggerEloquent;
use App\Enum\EnumTelegramEvents;
use App\Jobs\PinTelegramMessageJob;
use App\Notifications\AdHocMessageNotification;
use App\Notifications\Support\TelegramMessagePayload;
use App\Notifications\Support\TelegramRecipients;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Telegram\Bot\Api;
use Telegram\Bot\FileUpload\InputFile;

class TelegramChannel
{
    public function __construct(private readonly Api $telegram) {}

    /**
     * @return mixed The Telegram API response (null when nothing was sent or the send failed).
     *               Laravel hands it to the NotificationSent event, e.g. to remember a message id.
     */
    public function send(mixed $notifiable, Notification $notification): mixed
    {
        $chatId = $notifiable->routeNotificationFor('telegram', $notification);

        if (empty($chatId)) {
            return null;
        }

        if (! method_exists($notification, 'toTelegram')) {
            return null;
        }

        /** @var TelegramMessagePayload $payload */
        $payload = $notification->toTelegram($notifiable);

        if (! $payload->text && ! $payload->photo && ! $payload->document && empty($payload->mediaGroup)) {
            return null;
        }

        $params = $this->buildParams($chatId, $payload);

        try {
            if ($payload->editMessageId !== null) {
                $response = $this->telegram->editMessageText($params);
            } elseif (! empty($payload->mediaGroup)) {
                $response = $this->telegram->sendMediaGroup($params);
            } elseif ($payload->photo) {
                $response = $this->telegram->sendPhoto($params);
            } elseif ($payload->document) {
                $response = $this->telegram->sendDocument($params);
            } else {
                $response = $this->telegram->sendMessage($params);

                if ($payload->pin) {
                    PinTelegramMessageJob::dispatch($chatId, $response->message_id, $payload->pinUntil);
                }
            }

            TelegramLoggerEloquent::createOut($params);

            return $response;
        } catch (\Throwable $e) {
            Log::error('Telegram send error: '.$e->getMessage(), [
                'chat_id' => $chatId,
                'notification' => $notification::class,
            ]);

            TelegramLoggerEloquent::createOut($params);

            $this->alertSystemErrors($chatId, $notification::class, $e);

            // Callers that must report the failure themselves (e.g. an admin waiting for the
            // result) opt in; every other caller keeps going as if the send had succeeded.
            if ($payload->throwOnFailure) {
                throw $e;
            }

            return null;
        }
    }

    /**
     * Best-effort alert to the system-errors chat for any failed Telegram send, of any
     * notification type. Never throws itself, and skips the error chat to avoid recursion.
     */
    private function alertSystemErrors(string|int $failedChatId, string $notificationClass, \Throwable $e): void
    {
        // Recursion guard: if the error chat itself is the one that just failed, the
        // recipient list below won't include it again (dedup happens per-chat there).
        if ((string) $failedChatId === (string) (EnumTelegramEvents::SYSTEM_ERRORS->getIds()[0] ?? '')) {
            return;
        }

        // Exception text is arbitrary and could contain '<'/'>'/'&' that would break
        // Telegram's HTML parser, so escape it before it goes into an HTML-mode message.
        $safeMessage = htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $message = "⚠️ Помилка відправки Telegram ({$notificationClass}) у чат {$failedChatId}: {$safeMessage}";

        try {
            // The facade, not the Notification base class imported above for the send() signature.
            NotificationFacade::send(
                TelegramRecipients::routes(EnumTelegramEvents::SYSTEM_ERRORS->getIds()),
                new AdHocMessageNotification(new TelegramMessagePayload(text: $message)),
            );
        } catch (\Throwable $alertError) {
            Log::error('Не вдалося сповістити чат системних помилок: '.$alertError->getMessage());
        }
    }

    private function buildParams(string|int $chatId, TelegramMessagePayload $payload): array
    {
        if ($payload->editMessageId !== null) {
            $params = [
                'chat_id' => $chatId,
                'message_id' => $payload->editMessageId,
                'text' => $payload->text,
                'parse_mode' => $payload->parseMode,
                'disable_web_page_preview' => $payload->disableWebPagePreview,
            ];

            // Without reply_markup Telegram drops the message's inline keyboard.
            if ($payload->replyMarkup !== null) {
                $params['reply_markup'] = json_encode($payload->replyMarkup);
            }

            return $params;
        }

        if (! empty($payload->mediaGroup)) {
            $media = [];
            $params = ['chat_id' => $chatId];

            foreach ($payload->mediaGroup as $index => $path) {
                $attachmentName = 'photo'.$index;
                $mediaItem = ['type' => 'photo'];

                if (filter_var($path, FILTER_VALIDATE_URL)) {
                    $mediaItem['media'] = $path;
                } else {
                    $mediaItem['media'] = 'attach://'.$attachmentName;
                    $params[$attachmentName] = InputFile::create($path);
                }

                if ($index === 0 && $payload->text) {
                    $mediaItem['caption'] = $payload->text;
                    $mediaItem['parse_mode'] = $payload->parseMode;
                }

                $media[] = $mediaItem;
            }

            $params['media'] = json_encode($media);

            return $params;
        }

        if ($payload->photo) {
            return [
                'chat_id' => $chatId,
                'photo' => filter_var($payload->photo, FILTER_VALIDATE_URL)
                    ? $payload->photo
                    : InputFile::create($payload->photo),
                'caption' => $payload->text ?? '',
                'parse_mode' => $payload->parseMode,
            ];
        }

        if ($payload->document) {
            return [
                'chat_id' => $chatId,
                'document' => fopen($payload->document, 'r'),
                'caption' => $payload->text ?? '',
                'parse_mode' => $payload->parseMode,
            ];
        }

        $params = [
            'chat_id' => $chatId,
            'text' => $payload->text,
            'parse_mode' => $payload->parseMode,
            'disable_web_page_preview' => $payload->disableWebPagePreview,
        ];

        if ($payload->replyMarkup !== null) {
            $params['reply_markup'] = json_encode($payload->replyMarkup);
        } elseif (! empty($payload->buttons)) {
            $inlineKeyboard = [];
            foreach ($payload->buttons as $text => $url) {
                $inlineKeyboard[] = [['text' => $text, 'url' => $url]];
            }
            $params['reply_markup'] = json_encode(['inline_keyboard' => $inlineKeyboard]);
        }

        return $params;
    }
}
