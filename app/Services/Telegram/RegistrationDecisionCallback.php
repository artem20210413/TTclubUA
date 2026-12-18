<?php

namespace App\Services\Telegram;

use App\Eloquent\RegistrationEloquent;
use App\Enum\EnumUserRoles;
use App\Http\Controllers\Api\ApiException;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\RegistrationDecisionNotification as Decision;
use App\Services\Telegram\Dto\TelegramCallbackQueryDto;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Telegram\Bot\Api;

/**
 * Обробляє кнопки «Прийняти / Відхилити» під заявкою на вступ (callback_data `reg:<крок>:<id>`).
 *
 * Викликається з TelegramCallbackHandler, який відповідає на натискання й перехоплює винятки.
 * Як і він, звертається до Telegram\Bot\Api напряму: редагування натиснутого повідомлення — це
 * відповідь на вхідне оновлення в тому самому чаті, а не нове повідомлення.
 */
class RegistrationDecisionCallback
{
    private const PATTERN = '/^reg:(approve|reject|approve-yes|reject-yes|back):(\d+)$/';

    public function __construct(private readonly Api $telegram) {}

    public static function handles(?string $data): bool
    {
        return $data !== null && str_starts_with($data, Decision::PREFIX.':');
    }

    /**
     * @return string|null текст короткої підказки для answerCallbackQuery
     */
    public function handle(TelegramCallbackQueryDto $callbackQuery): ?string
    {
        if (! preg_match(self::PATTERN, (string) $callbackQuery->getData(), $matches)) {
            return null;
        }

        [, $step, $registrationId] = $matches;

        // Хто діє — лише за from.id, який задає Telegram; id у кнопці лише вибирає заявку.
        $admin = $this->findAdmin($callbackQuery->getFromId());

        if (! $admin) {
            return __('telegram.registration_decision.not_admin');
        }

        // The webhook carries no login. Act as the admin who pressed, so the audit log (its author
        // comes from Auth::user()) signs the member and car created on approval with their name,
        // as it does for an approval in the app. Only for this request: nothing goes to a session.
        Auth::setUser($admin);

        $registration = Registration::query()->find((int) $registrationId);

        if (! $registration) {
            $this->editKeyboard($callbackQuery, ['inline_keyboard' => []]);

            return __('telegram.registration_decision.not_found');
        }

        if (! $this->isPending($registration)) {
            return $this->showCurrentStatus($callbackQuery, $registration);
        }

        return match ($step) {
            Decision::APPROVE, Decision::REJECT => $this->askConfirmation($callbackQuery, $registration, $step),
            Decision::BACK => $this->back($callbackQuery, $registration),
            Decision::APPROVE_YES => $this->approve($callbackQuery, $registration, $admin),
            Decision::REJECT_YES => $this->reject($callbackQuery, $registration, $admin),
        };
    }

    private function isPending(Registration $registration): bool
    {
        return $registration->active && ! $registration->approve;
    }

    /**
     * Заявку вже вирішено (у застосунку чи іншим адміном). Кнопки прибираємо, лише якщо вони ще є:
     * інакше рішення вже показано в повідомленні, і його детальний рядок затирати не можна.
     */
    private function showCurrentStatus(TelegramCallbackQueryDto $callbackQuery, Registration $registration): string
    {
        $statusLine = Decision::currentStatusLine($registration);

        if ($callbackQuery->messageHasButtons()) {
            $this->editText($callbackQuery, Decision::text($registration, $statusLine));
        }

        return $this->plain($statusLine);
    }

    private function findAdmin(?int $fromId): ?User
    {
        if ($fromId === null) {
            return null;
        }

        return User::query()
            ->where('telegram_id', $fromId)
            ->where('active', true)
            ->get()
            ->first(fn (User $user) => $user->hasRoleEnum(EnumUserRoles::ADMIN));
    }

    private function askConfirmation(TelegramCallbackQueryDto $callbackQuery, Registration $registration, string $step): string
    {
        $this->editKeyboard($callbackQuery, Decision::confirmKeyboard($step, $registration->id));

        $key = $step === Decision::APPROVE ? 'confirm_approve' : 'confirm_reject';

        return TelegramBotHelpers::renderTemplate('registration_decision.'.$key, ['{id}' => $registration->id]);
    }

    private function back(TelegramCallbackQueryDto $callbackQuery, Registration $registration): string
    {
        $this->editKeyboard($callbackQuery, Decision::decisionKeyboard($registration->id));

        return __('telegram.registration_decision.cancelled');
    }

    private function approve(TelegramCallbackQueryDto $callbackQuery, Registration $registration, User $admin): ?string
    {
        $errors = RegistrationEloquent::validator($registration);

        if (! empty($errors)) {
            // Валідатор міг упасти тому, що інший адмін саме прийняв заявку (телефон уже зайнятий).
            if (! $this->isPending($registration->refresh())) {
                return $this->showCurrentStatus($callbackQuery, $registration);
            }

            $this->editKeyboard($callbackQuery, Decision::decisionKeyboard($registration->id));

            return TelegramBotHelpers::renderTemplate('registration_decision.invalid', [
                '{errors}' => implode(' ', $errors),
            ]);
        }

        try {
            $member = RegistrationEloquent::approve($registration, $admin, 'telegram', onlyPending: true);
        } catch (ApiException) {
            // Інший адмін вирішив заявку, поки ми чекали на блокування; повідомлення оновить він.
            return $this->plain(Decision::currentStatusLine($registration->refresh()));
        }

        return $this->showOutcome($callbackQuery, $registration, Decision::approvedLine($admin, $member), 'approved_toast');
    }

    private function reject(TelegramCallbackQueryDto $callbackQuery, Registration $registration, User $admin): ?string
    {
        if (! RegistrationEloquent::reject($registration, $admin, 'telegram')) {
            return $this->plain(Decision::currentStatusLine($registration));
        }

        return $this->showOutcome($callbackQuery, $registration, Decision::rejectedLine($admin), 'rejected_toast');
    }

    /**
     * Рішення вже збережено: помилка Telegram його не скасовує, тоді результат видно хоча б у підказці.
     */
    private function showOutcome(TelegramCallbackQueryDto $callbackQuery, Registration $registration, string $statusLine, string $toastKey): string
    {
        if (! $this->editText($callbackQuery, Decision::text($registration, $statusLine))) {
            return $this->plain($statusLine);
        }

        return __('telegram.registration_decision.'.$toastKey);
    }

    /**
     * Без reply_markup Telegram прибирає кнопки з повідомлення.
     *
     * @return bool false, якщо Telegram не прийняв редагування (помилку записано в лог)
     */
    private function editText(TelegramCallbackQueryDto $callbackQuery, string $text): bool
    {
        try {
            $this->telegram->editMessageText([
                'chat_id' => $callbackQuery->getChatId(),
                'message_id' => $callbackQuery->getMessageId(),
                'text' => $text,
                'parse_mode' => 'HTML',
            ]);
        } catch (\Throwable $e) {
            Log::error('Telegram editMessageText для заявки: '.$e->getMessage(), [
                'data' => $callbackQuery->getData(),
            ]);

            return false;
        }

        return true;
    }

    private function editKeyboard(TelegramCallbackQueryDto $callbackQuery, array $keyboard): void
    {
        try {
            $this->telegram->editMessageReplyMarkup([
                'chat_id' => $callbackQuery->getChatId(),
                'message_id' => $callbackQuery->getMessageId(),
                'reply_markup' => json_encode($keyboard),
            ]);
        } catch (\Throwable $e) {
            // Подвійне натискання: такі самі кнопки вже стоять, змінювати нічого.
            if (! str_contains($e->getMessage(), 'message is not modified')) {
                throw $e;
            }
        }
    }

    /** Підказка answerCallbackQuery — простий текст, без HTML. */
    private function plain(string $html): string
    {
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
