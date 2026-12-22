<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Texts of the Telegram login alert: "Авторизація успішна" from 2026-11-14, "Вхід в акаунт" since 2026-11-22.
     */
    private const LOGIN_ALERT_TEXTS = ['Вхід в акаунт', 'Авторизація успішна'];

    public function up(): void
    {
        // MySQL commits DDL at once: if backfill() failed on a previous run, the column is already there.
        if (! Schema::hasColumn('users', 'app_first_login_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->timestamp('app_first_login_at')->nullable()->after('updated_at');
            });
        }

        // Filled here, not in a command: the deploy runs only `migrate`.
        $this->backfill();
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('app_first_login_at');
        });
    }

    /**
     * Sets the first app login of members who logged in before the column existed to the earliest remaining trace:
     * a Sanctum token, an FCM token or a Telegram login alert. Only empty values are filled.
     * Public so tests can run it without DDL (ALTER TABLE would commit the test transaction).
     */
    public function backfill(): void
    {
        $tokens = DB::table('personal_access_tokens')
            ->select('tokenable_id as user_id', 'created_at')
            ->where('tokenable_type', (new User)->getMorphClass());

        // updated_at, not created_at: FcmToken::updateToken() re-assigns a device's row to the member who logs in on it
        // and keeps the previous owner's created_at.
        $fcmTokens = DB::table('fcm_tokens')
            ->select('user_id', 'updated_at as created_at')
            ->whereNotNull('user_id');

        // chat_id is an indexed string column, so the numeric telegram_id is cast to keep the index usable.
        $loginAlerts = DB::table('users')
            ->join('telegram_messages', 'telegram_messages.chat_id', '=', DB::raw('CAST(users.telegram_id AS CHAR)'))
            ->select('users.id as user_id', 'telegram_messages.created_at')
            ->where('telegram_messages.direction', 'out')
            ->where(function (Builder $query) {
                foreach (self::LOGIN_ALERT_TEXTS as $text) {
                    $query->orWhere('telegram_messages.text', 'like', "%{$text}%");
                }
            });

        // UNION and GROUP BY make MySQL materialise the derived table, so it may read `users` while `users` is updated.
        $firstLogins = DB::query()
            ->fromSub($tokens->unionAll($fcmTokens)->unionAll($loginAlerts), 'traces')
            ->selectRaw('user_id, MIN(created_at) as first_at')
            ->groupBy('user_id');

        DB::table('users')
            ->joinSub($firstLogins, 'first_logins', 'first_logins.user_id', '=', 'users.id')
            ->whereNull('users.app_first_login_at')
            ->update(['users.app_first_login_at' => DB::raw('first_logins.first_at')]);
    }
};
