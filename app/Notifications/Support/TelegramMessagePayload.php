<?php

namespace App\Notifications\Support;

class TelegramMessagePayload
{
    /**
     * @param  array<string, string>  $buttons  Inline keyboard as [label => url]
     * @param  string[]  $mediaGroup  Local paths or URLs sent via sendMediaGroup
     * @param  bool  $pin  When true, TelegramChannel dispatches PinTelegramMessageJob for the
     *                     sent message (opt-in per notification; most callers leave this false).
     * @param  ?\Illuminate\Support\Carbon  $pinUntil  When to unpin (null = pin indefinitely).
     * @param  bool  $throwOnFailure  When true, TelegramChannel rethrows a send error after logging it
     *                                and alerting the system-errors chat (opt-in; the default keeps the
     *                                caller's happy path, which is what most notifications want).
     *                                The first failed chat stops the send, so later recipients of the
     *                                same Notification::send() get nothing: use it with one recipient.
     * @param  ?int  $editMessageId  When set, TelegramChannel edits this message in the recipient chat
     *                               (editMessageText with text, parseMode and replyMarkup) instead of
     *                               sending a new one. Without replyMarkup Telegram removes the message's
     *                               buttons. Only text messages can be edited this way.
     */
    public function __construct(
        public readonly ?string $text = null,
        public readonly array $buttons = [],
        public readonly ?string $photo = null,
        public readonly ?string $document = null,
        public readonly array $mediaGroup = [],
        public readonly bool $disableWebPagePreview = false,
        public readonly string $parseMode = 'HTML',
        public readonly ?array $replyMarkup = null,
        public readonly bool $pin = false,
        public readonly ?\Illuminate\Support\Carbon $pinUntil = null,
        public readonly bool $throwOnFailure = false,
        public readonly ?int $editMessageId = null,
    ) {}
}
