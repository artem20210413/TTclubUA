<?php

namespace App\Notifications;

use App\Models\Registration;
use App\Models\User;
use App\Notifications\Channels\TelegramChannel;
use App\Notifications\Support\TelegramMessagePayload;
use App\Services\Telegram\TelegramBotHelpers;
use Illuminate\Notifications\Notification;

/**
 * The message with the "Прийняти / Відхилити" buttons that follows an application's dossier.
 *
 * A separate message because Telegram cannot attach buttons to a photo album. Sent once for a new
 * application (its ids are then stored by RememberRegistrationDecisionMessage) and re-sent in edit
 * mode when a decision is made in the app. The static helpers are also used by
 * RegistrationDecisionCallback, so both paths render exactly the same text and keyboards.
 */
class RegistrationDecisionNotification extends Notification
{
    public const PREFIX = 'reg';

    public const APPROVE = 'approve';

    public const REJECT = 'reject';

    public const APPROVE_YES = 'approve-yes';

    public const REJECT_YES = 'reject-yes';

    public const BACK = 'back';

    public function __construct(
        public readonly Registration $registration,
        private readonly ?string $statusLine = null,
        private readonly bool $withButtons = true,
        private readonly ?int $editMessageId = null,
    ) {}

    public function via(mixed $notifiable): array
    {
        return [TelegramChannel::class];
    }

    public function toTelegram(mixed $notifiable): TelegramMessagePayload
    {
        return new TelegramMessagePayload(
            text: self::text($this->registration, $this->statusLine),
            replyMarkup: $this->withButtons ? self::decisionKeyboard($this->registration->id) : null,
            editMessageId: $this->editMessageId,
        );
    }

    public function isEdit(): bool
    {
        return $this->editMessageId !== null;
    }

    /** "📝 Заявка #N — Name", plus the latest decision line under it when there is one. */
    public static function text(Registration $registration, ?string $statusLine = null): string
    {
        $text = TelegramBotHelpers::renderTemplate('registration_decision.text', [
            '{id}' => $registration->id,
            '{name}' => self::escape($registration->name),
        ]);

        return $statusLine === null ? $text : $text."\n\n".$statusLine;
    }

    public static function callbackData(string $step, int $registrationId): string
    {
        return self::PREFIX.':'.$step.':'.$registrationId;
    }

    public static function decisionKeyboard(int $registrationId): array
    {
        return ['inline_keyboard' => [[
            self::button('button_approve', self::APPROVE, $registrationId),
            self::button('button_reject', self::REJECT, $registrationId),
        ]]];
    }

    /** @param  string  $step  self::APPROVE or self::REJECT */
    public static function confirmKeyboard(string $step, int $registrationId): array
    {
        $yes = $step === self::APPROVE
            ? self::button('button_approve_yes', self::APPROVE_YES, $registrationId)
            : self::button('button_reject_yes', self::REJECT_YES, $registrationId);

        return ['inline_keyboard' => [[
            $yes,
            self::button('button_back', self::BACK, $registrationId),
        ]]];
    }

    public static function approvedLine(User $admin, User $member): string
    {
        return TelegramBotHelpers::renderTemplate('registration_decision.approved', [
            '{admin}' => self::escape($admin->name),
            '{time}' => now()->format('d.m.Y H:i'),
            '{member_id}' => $member->id,
        ]);
    }

    public static function rejectedLine(User $admin): string
    {
        return TelegramBotHelpers::renderTemplate('registration_decision.rejected', [
            '{admin}' => self::escape($admin->name),
            '{time}' => now()->format('d.m.Y H:i'),
        ]);
    }

    public static function returnedLine(User $admin): string
    {
        return TelegramBotHelpers::renderTemplate('registration_decision.returned', [
            '{admin}' => self::escape($admin->name),
            '{time}' => now()->format('d.m.Y H:i'),
        ]);
    }

    /** The line for an application decided elsewhere, when we no longer know who decided. */
    public static function currentStatusLine(Registration $registration): string
    {
        return __($registration->approve
            ? 'telegram.registration_decision.already_approved'
            : 'telegram.registration_decision.already_rejected');
    }

    private static function button(string $labelKey, string $step, int $registrationId): array
    {
        return [
            'text' => __('telegram.registration_decision.'.$labelKey),
            'callback_data' => self::callbackData($step, $registrationId),
        ];
    }

    private static function escape(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
