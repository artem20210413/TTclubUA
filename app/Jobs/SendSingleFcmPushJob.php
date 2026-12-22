<?php

namespace App\Jobs;

use App\Enum\NotificationsPushType;
use App\Models\Event;
use App\Models\FcmToken;
use App\Services\Fcm\FcmService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendSingleFcmPushJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3; // Спроби при помилці (наприклад, мережевий збій)

    // A push delayed to the morning whose device token was deleted overnight is dropped quietly.
    public bool $deleteWhenMissingModels = true;

    public function __construct(
        protected FcmToken $fcmToken,
        protected string $title,
        protected string $body,
        protected NotificationsPushType $type,
        protected array $data = [],
        protected ?int $userId = null,
    ) {}

    public function handle(): void
    {
        // An event push may wait until the morning: re-check that it is still wanted (specs/015-event-attend).
        if (! $this->stillDeliverable()) {
            return;
        }

        // Викликаємо сервіс для одного конкретного токена
        FcmService::sendPush(
            $this->fcmToken,
            $this->title,
            $this->body,
            $this->type,
            $this->data
        );
    }

    /**
     * The token loaded back from the database is fresh: skip it when the member turned pushes off or the
     * device now belongs to another account, and skip an event push whose meeting is gone or inactive.
     */
    private function stillDeliverable(): bool
    {
        if (! $this->fcmToken->active) {
            return false;
        }

        if ($this->userId !== null && (int) $this->fcmToken->user_id !== $this->userId) {
            return false;
        }

        if ($this->type === NotificationsPushType::EVENT && isset($this->data['event_id'])) {
            return Event::query()->whereKey($this->data['event_id'])->where('active', true)->exists();
        }

        return true;
    }
}
