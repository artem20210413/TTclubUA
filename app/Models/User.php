<?php

namespace App\Models;

use App\Enum\EnumTypeMedia;
use App\Enum\EnumUserRoles;
use App\Http\Controllers\Api\ApiException;
use App\Http\Requests\User\UpdateUserRequest;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Jetstream\HasProfilePhoto;
use Laravel\Sanctum\HasApiTokens;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\Permission\Traits\HasRoles;

/**
 * Class User
 *
 * @property int $id
 * @property string $name
 * @property string|null $telegram_nickname
 * @property int|null $telegram_id
 * @property string|null $instagram_nickname
 * @property string $phone
 * @property string $email
 * @property \Illuminate\Support\Carbon|null $birth_date
 * @property \Illuminate\Support\Carbon|null $club_entry_date
 * @property string|null $occupation_description
 * @property string|null $why_tt
 * @property string|null $mail_address
 * @property \Illuminate\Support\Carbon|null $phone_verified_at
 * @property \Illuminate\Support\Carbon|null $email_verified_at
 * @property \Illuminate\Support\Carbon|null $approve_verified_at
 * @property int $active
 * @property int $is_tt
 * @property string $password
 * @property string|null $profile_photo_path
 * @property \Illuminate\Support\Carbon $created_at
 * @property \Illuminate\Support\Carbon $updated_at
 * @property \Illuminate\Support\Carbon|null $app_first_login_at Перший вхід у застосунок (для тих, хто входив до появи поля, — найраніший відомий слід входу)
 * @property City $cities
 * @property-read \Illuminate\Database\Eloquent\Collection|Session[] $sessions
 * @property-read \Illuminate\Database\Eloquent\Collection|Car[] $cars
 */
class User extends Authenticatable implements AuditableContract, HasMedia
{
    use HasApiTokens;

    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory;

    use HasProfilePhoto;
    use HasRoles;
    use InteractsWithMedia;
    use Notifiable;
    use \OwenIt\Auditing\Auditable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'telegram_nickname',
        'instagram_nickname',
        'phone',
        'email',
        'birth_date',
        'occupation_description',
        'password',
        'profile_photo_path',
        'active',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'birth_date' => 'date',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var array<int, string>
     */
    protected $appends = [
        'profile_photo_url',
    ];

    // Если вам нужно преобразовать дату в формат Carbon:
    protected $dates = [
        'birth_date',
        'phone_verified_at',
        'email_verified_at',
        'approve_verified_at',
        'created_at',
        'updated_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_tt' => 'boolean',
            'app_first_login_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Deactivation (admin toggle, leaving the club chat, deleting the account) ends every
        // session at once, whichever code path saved it.
        static::updated(function (User $user) {
            if ($user->wasChanged('active') && ! $user->active) {
                $user->tokens()->delete();
            }
        });
    }

    public function getLoginCodeCacheKey(): string
    {
        return 'login_code:user:'.$this->id;
    }

    public function cities(): BelongsToMany
    {
        return $this->belongsToMany(City::class);
    }

    public function cars(): HasMany
    {
        return $this->hasMany(Car::class, 'user_id', 'id');
    }

    public function setPassword(string $password): void
    {
        $this->password = Hash::make($password);
    }

    public function setPhone(string $phone): void
    {
        $this->phone = formatPhoneNumber($phone);
    }

    /**
     * @throws ApiException
     */
    public static function findOrFail(int $id): User
    {
        $user = User::find($id);

        if (! $user) {
            throw new ApiException('Користувача не існує', 0, 400);
        }

        return $user;
    }

    public function finances()
    {
        return $this->hasMany(Finance::class);
    }

    public function updateCustom(UpdateUserRequest $request): User
    {
        $this->name = $request->input('name', $this->name); // Если поле пустое, сохраняем старое значение
        $this->email = $request->input('email', $this->email); // Аналогично для других полей
        $this->phone = $request->input('phone', $this->phone);
        $this->telegram_nickname = $request->input('telegram_nickname', $this->telegram_nickname);
        $this->instagram_nickname = $request->input('instagram_nickname', $this->instagram_nickname);
        $this->birth_date = Carbon::parse($request->input('birth_date', $this->birth_date));
        //        $this->club_entry_date = Carbon::parse($request->input('club_entry_date', $this->club_entry_date));
        $this->occupation_description = $request->input('occupation_description', $this->occupation_description);

        $this->save();

        if ($request->filled('cities')) {
            $this->cities()->sync($request->cities);
        }

        return $this;
    }

    /**
     * Замінити ролі користувача. Викликати лише з адмінського оновлення (UpdateUserByAdminRequest).
     * Адмін не може зняти роль admin сам із себе.
     *
     * @param  array<int, string>  $roles
     */
    public function syncRolesByAdmin(array $roles): self
    {
        if ($this->id === auth()->id() && $this->hasRole(EnumUserRoles::ADMIN->value)
            && ! in_array(EnumUserRoles::ADMIN->value, $roles, true)) {
            $roles[] = EnumUserRoles::ADMIN->value;
        }

        $this->syncRoles($roles);

        return $this;
    }

    public function dropProfileImages(): void
    {
        if ($this->hasMedia(EnumTypeMedia::PROFILE_PICTURE->value)) {
            $this->getMedia(EnumTypeMedia::PROFILE_PICTURE->value)->each->delete();
        }
    }

    // Если вам нужно отображать день рождения в стандартном формате
    public function getBirthDateFormattedAttribute(): string
    {
        return $this->birth_date instanceof Carbon
            ? $this->birth_date->format('d.m.Y')
            : '---';  // Возвращаем '---', если birth_date не является объектом Carbon
    }

    public function getShortInfo(): string
    {
        return "{$this->birth_date} {$this->name} - @{$this->telegram_nickname} ({$this->phone})";

    }

    /**
     * Date of the next birthday celebration, $today included. Pass the same $today to related
     * calls so a request crossing midnight does not mix two dates.
     */
    public function nextBirthday(?Carbon $today = null): ?Carbon
    {
        if (! $this->birth_date) {
            return null;
        }

        $today ??= Carbon::today();
        // Carbon::create overflows 29 Feb to 1 Mar in non-leap years: that is the celebration day then.
        $next = Carbon::create($today->year, $this->birth_date->month, $this->birth_date->day);

        return $next->lt($today)
            ? Carbon::create($today->year + 1, $this->birth_date->month, $this->birth_date->day)
            : $next;
    }

    /**
     * Whole days from $today until the next birthday celebration, 0 = today.
     */
    public function daysUntilBirthday(?Carbon $today = null): ?int
    {
        $today ??= Carbon::today();
        $next = $this->nextBirthday($today);

        return $next ? (int) $today->diffInDays($next) : null;
    }

    public static function findByPhone(string $phone): ?self
    {
        // пример: убираем пробелы, скобки, дефисы
        $normalized = formatPhoneNumber($phone);

        return static::where('phone', $normalized)->first();
    }

    /**
     * Сгенерировать и сохранить код в кеш на 10 минут.
     */
    public function generateAndStoreLoginCode(int $time = 10, int $length = 4): string
    {

        $code = str_pad((string) random_int(0, 10 ** $length - 1), $length, '0', STR_PAD_LEFT);

        Cache::put(
            $this->getLoginCodeCacheKey(),
            $code,
            now()->addMinutes($time) // TTL кода
        );

        // Новий код — новий лічильник невдалих спроб (живе стільки ж, скільки код).
        Cache::put($this->getLoginCodeAttemptsCacheKey(), 0, now()->addMinutes($time));

        return $code;
    }

    public function clearCode()
    {
        Cache::delete($this->getLoginCodeCacheKey());
        Cache::delete($this->getLoginCodeAttemptsCacheKey());
    }

    public function getLoginCodeAttemptsCacheKey(): string
    {
        return 'login_code_attempts:user:'.$this->id;
    }

    /**
     * Кількість невдалих спроб ввести поточний код.
     */
    public function getLoginCodeFailedAttempts(): int
    {
        return (int) Cache::get($this->getLoginCodeAttemptsCacheKey(), 0);
    }

    public function incrementLoginCodeFailedAttempts(): int
    {
        return (int) Cache::increment($this->getLoginCodeAttemptsCacheKey());
    }

    /**
     * Получить код из кеша (если понадобится потом).
     */
    public function getLoginCodeFromCache(): ?string
    {
        return Cache::get($this->getLoginCodeCacheKey());
    }

    /**
     * Records the first app login once; later logins keep the first moment.
     * A base-query update with whereNull: atomic under concurrent logins, and it neither touches updated_at
     * nor fires model events, so no audit row is written for a login.
     */
    public function markAppLogin(): void
    {
        if ($this->app_first_login_at !== null) {
            return;
        }

        $now = now();
        $query = static::query()->whereKey($this->getKey());

        $updated = (clone $query)->whereNull('app_first_login_at')->toBase()->update(['app_first_login_at' => $now]);

        // 0 rows: another login has already set it — keep the stored moment.
        $this->app_first_login_at = $updated ? $now : $query->value('app_first_login_at');
        $this->syncOriginalAttribute('app_first_login_at');
    }

    public function hasAppLogin(): bool
    {
        return $this->app_first_login_at !== null;
    }

    /**
     * Перевірити, чи має користувач певну роль.
     */
    public function hasRoleEnum(EnumUserRoles $role): bool
    {
        return $this->hasRole($role->value);
    }

    /**
     * Додати додаткову роль (не видаляючи старі).
     */
    public function addRoleEnum(EnumUserRoles $role): self
    {
        $this->assignRole($role->value);

        return $this;
    }

    /**
     * Видалити роль.
     */
    public function removeRoleEnum(EnumUserRoles $role): self
    {
        $this->removeRole($role->value);

        return $this;
    }

    /**
     * Отримати суму поповнень за поточний сезон (з 1 вересня)
     */
    public function getSeasonPaymentsSum(): float
    {
        $startMonth = config('club.season_start_month', 9);
        // Визначаємо 1 вересня поточного або минулого року
        $seasonStart = Carbon::create(now()->month < $startMonth ? now()->year - 1 : now()->year, $startMonth, 1)->startOfDay();

        return (float) $this->finances()
            ->where('created_at', '>=', $seasonStart)
            ->sum('amount');
    }

    /**
     * Чи оплачено членство у поточному сезоні (сума >= 500 грн)
     */
    public function isSeasonPaid(): bool
    {
        return true;
        if (! $this->hasRoleEnum(EnumUserRoles::TTOWNER)) {
            return true;
        }
        if ($this->hasRoleEnum(EnumUserRoles::PRIVILEGED)) {
            return true;
        }

        return $this->getSeasonPaymentsSum() >= config('club.min_payment', 500);
    }

    public function fcmTokens()
    {
        return $this->hasMany(FcmToken::class)->where('active', true);
    }

    /**
     * Отримати масив суто токенів для відправки пуша
     */
    public function routeNotificationForFcm()
    {
        return $this->fcmTokens->pluck('token')->toArray();
    }

    public function routeNotificationForTelegram(): ?string
    {
        return $this->telegram_id ? (string) $this->telegram_id : null;
    }

    /**
     * Установить явный статус активности
     *
     * @param  bool  $status  (true - активировать, false - деактивировать)
     */
    public function setAsActive(bool $status): void
    {
        $this->active = $status;
        $this->save();
    }
}
