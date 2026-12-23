# TT-Club

> English version: [README.md](README.md)

Бекенд українського **клубу власників Audi TT**. Обслуговує мобільний застосунок клубу (JSON API), публічний сайт із реєстрацією та Telegram-бота в чатах клубу.

## Можливості

- **Учасники та авто**: профілі, ролі, міста, авто учасників, імпорт і експорт учасників в Excel.
- **Ринок TT**: оголошення Audi TT з Autoria, синхронізація двічі на день (API `external-cars`). Коли AUTO.RIA відповідає 403 (пакет розробника вичерпано або API-ключ відхилено), синхронізація зупиняється без повторів, а в чат системних помилок раз на день приходить сповіщення з кнопкою «Продовжити пакет».
- **Реєстрація**: публічна форма на сайті → перевірка адміном → підтвердження в акаунт учасника. Адміни вирішують у застосунку (`POST /api/registration/{id}/approve`, `/change-active`) або просто в чаті welcome (див. Telegram-бот нижче). Заявка потрапляє в чат через чергу (`SandRegistrationToTg`), тож форма відповідає одразу; потрібен запущений обробник черги.
- **«Фа-фа» (згадки)**: учасники фотографують клубні авто на дорозі; власник отримує пуш, а в чаті клубу з'являється пост.
- **Фінанси**: сезонні внески, витрати, банка Monobank (вебхук), статистика по сезонах.
- **Життя клубу**: події та календар, партнери й акції, товари із заявками на покупку, розіграші, пропозиції.
- **«Я буду» для зустрічей клубу**: учасники відмічаються на зустріч TT Club (`POST`/`DELETE /api/event/{id}/attend`), бачать, хто йде (ім'я та аватар, `GET /api/event/{id}/attendees`), і кількість у календарі; `GET /api/event/{id}` і `GET /api/event/next` (найближча зустріч клубу). Пуші: нагадування тим, хто йде, за 24 і за 2 години (`events:remind-attendees` кожні 15 хвилин) та анонс нової зустрічі клубу всім активним учасникам. Пуші про зустрічі доходять на телефон лише з 08:00 до 22:00 за Києвом (нічні чекають до 08:00).
- **Банери головного екрана**: `GET /api/home-banners` повертає статус (`active`, `inactive`, `hidden`) кожного блоку на головному екрані застосунку (`merch`, `partners`, `costs`, `world_map`, `draws`, `bazaar`, `birthdays`); застосунок за ним ховає блок або робить його неактивним. Статуси зберігаються в таблиці `home_banners` (`active`, `inactive`, `hidden`, `admin_only`) і змінюються напряму в базі. `hidden` ховає банер від усіх. Адміни й копірайтери отримують банери `inactive` і `admin_only` як `active`, щоб відкрити сторінку раніше за інших; решта учасників отримує відповідно `inactive` і `hidden`. Значення `admin_only` застосунок ніколи не отримує.
- **Дні народження на головному екрані**: `GET /api/home/birthdays` (будь-який учасник) повертає `{days: 7, total, items}`: активних учасників клубу (`is_tt`), у яких день народження сьогодні або в наступні 6 днів (`Europe/Kyiv`), найближчі першими, далі за ім'ям, не більше 50. У кожному елементі лише `id`, `name`, `profile_image`, `birthday` (`dd.mm`, без року), `days_until` (0 = сьогодні), `is_today` і `has_app_login`; без телефону, email, адреси й року народження. Вікно працює через Новий рік (28.12 учасники з ДР 02.01 ідуть після 30.12), а 29 лютого в невисокосний рік святкуємо 1 березня. Telegram-списки днів народження використовують ту саму вибірку: `tg:sending-list-of-birthdays 0` (щодня о 09:00) — сьогодні, `8` (щонеділі о 15:00) — 8 днів, рахуючи сьогодні. Контракт: `specs/014-home-birthdays/contracts/home-birthdays-api.md`.
- **Telegram-бот**:
  - вхід у застосунок за одноразовим кодом, що надходить у Telegram (крім деактивованих членів клубу);
  - повідомлення після кожного входу (за паролем чи кодом) зі способом, пристроєм, IP і часом та кнопкою «🚫 Це не я — завершити всі сесії»; після підтвердження «Так» вона завершує всі сесії члена клубу в застосунку (токени Sanctum) і код входу, що очікує. Коли адмін встановлює члену клубу пароль, сесії цього члена теж завершуються;
  - прив'язка Telegram-акаунта через надсилання власного контакту; `/setpassword` та інші команди;
  - кнопки рішення для заявок на вступ: одразу після досьє заявки в чат welcome приходить «📝 Заявка #N — Ім'я» з «✅ Прийняти» / «❌ Відхилити». Кожна дія потребує підтвердження «Так» / «Ні», а натискати можуть лише активні учасники з роллю `admin` і прив'язаним Telegram. Прийняття робить рівно те саме, що approve у застосунку; відхилення — це деактивація із застосунку (заявку можна повернути, через 30 днів її буде видалено). Після рішення кнопки зникають, а під текстом з'являється рядок із результатом, адміном і часом. Рішення в застосунку оновлюють те саме повідомлення (повернення в роботу повертає кнопки); ідентифікатори чату й повідомлення зберігаються в `registrations.telegram_chat_id` / `telegram_message_id`. Заявки, подані раніше, кнопок не мають. Контракт: `specs/013-registration-tg-buttons/contracts/telegram-decision-buttons.uk.md`;
  - досьє члена клубу на вимогу адміна: `POST /api/user/{user}/resend-dossier` (роль `admin`) надсилає актуальний профіль, усі авто (неактивні позначено), а потім аватар і фото активних авто в особистий чат адміна з ботом, ніколи не в груповий чат. Запит чекає на відповідь Telegram, тож збій доходить до адміна як помилка (`error` 1 — не прив'язано Telegram, 2 — бот не може написати адміну, 3 — не надіслано, 4 — текст надіслано, а фото ні); повтор для того самого члена клубу протягом 10 с отримує 429. API-контракт: `specs/012-resend-dossier-tg/contracts/resend-dossier-api.uk.md`;
  - відстеження вступу й виходу в головному чаті клубу (активує або деактивує акаунти), привітання новачків;
  - щоденний AI-дайджест головного чату о 22:00 за добу 22:00–22:00 (Google Gemini), дні народження, щомісячна статистика згадок, закріплення повідомлень;
  - сповіщення про системні помилки в окремий чат, зокрема про кожну невдалу відправку в Telegram.
- **Сесії застосунку** (токени Sanctum): сесія спливає після `SANCTUM_INACTIVITY_DAYS` днів без використання (за замовчуванням 90; активних членів клубу не викидає). Деактивація члена клубу (адміном, виходом із головного чату клубу чи видаленням акаунта) завершує всі його сесії, а токен деактивованого відхиляється на кожному запиті (401).
- **Перший вхід у застосунок**: кожен об'єкт учасника в API (`UserResource`, `UserWithCarsResource`, `UserSmallResource`, `UserBirthdayResource`) має `has_app_login` (bool), тож адмін на екрані профілю бачить, чи заходила людина хоч раз у застосунок. Перший успішний вхід (паролем або кодом із Telegram) один раз ставить `users.app_first_login_at`, не змінюючи `updated_at` і не пишучи в аудит; для давніших входів міграція заповнила її найранішим слідом, що лишився (токен Sanctum, токен FCM, повідомлення Telegram про вхід). Саму дату не віддаємо. Spec: `specs/016-app-first-login/`.
- **Пуш-сповіщення** через Firebase Cloud Messaging.

## Технології

| Сфера | Що використовується |
|---|---|
| Фреймворк | Laravel 11, PHP 8.2+ |
| Авторизація | Sanctum (API-токени), Jetstream/Fortify, spatie/laravel-permission (ролі) |
| Дані | MySQL 8, Eloquent, owen-it/laravel-auditing, spatie/laravel-medialibrary |
| Інтеграції | irazasyed/telegram-bot-sdk, kreait/laravel-firebase, Google Gemini, Monobank, Autoria |
| Фронт (сайт) | Blade, Livewire 3, Tailwind, Vite |
| Тести | Pest 3 |

## Запуск (Laravel Sail)

Потрібен Docker.

```bash
cp .env.example .env              # далі заповніть значення (див. нижче)
composer install                  # або: docker run --rm -v "$(pwd)":/app -w /app laravel/sail-php83-composer composer install
vendor/bin/sail up -d
vendor/bin/sail artisan key:generate
vendor/bin/sail artisan migrate --seed
vendor/bin/sail npm install && vendor/bin/sail npm run build
```

Застосунок буде доступний на http://localhost (MySQL на порту 3306). Сідери створюють ролі й дозволи, моделі та покоління авто, кольори, міста й типи публікацій.

Для фонових задач потрібні ще два процеси:

```bash
vendor/bin/sail artisan queue:work      # черга (QUEUE_CONNECTION=database)
vendor/bin/sail artisan schedule:work   # планувальник, див. routes/console.php
```

> Старе Docker-оточення лежить у `_docker/`: `cd _docker && ./srv up`, `./srv artisan migrate`, `./srv artisan db:seed`, `./srv npm install`, `./srv npm run build` (nginx на :8080).

## Налаштування

Крім стандартних змінних Laravel (`APP_*`, `DB_*`, `CACHE_STORE`, `QUEUE_CONNECTION`, …):

| Змінна | Призначення |
|---|---|
| `TELEGRAM_BOT_TOKEN` | Токен бота |
| `TELEGRAM_WEBHOOK_SECRET` | Секрет, що перевіряється в заголовку `X-Telegram-Bot-Api-Secret-Token`. **Обов'язково задайте на проді**: якщо змінна порожня, вебхук приймає будь-які запити |
| `TELEGRAM_CHAT_TT_CLUB` | Головний чат клубу: вступ/вихід, привітання, дайджест, згадки |
| `TELEGRAM_CHAT_WELCOME` | Адмінський лог-чат: реєстрації, зміни учасників, дні народження, платежі в банку Monobank, які не вдалося прив'язати до учасника |
| `TELEGRAM_CHAT_SUGGESTIONS`, `TELEGRAM_CHAT_PURCHASE_REQUESTS` | Пропозиції та заявки на покупку |
| `TELEGRAM_CHAT_SYSTEM_ERRORS` | Сповіщення про системні помилки |
| `TELEGRAM_CHAT_TEST_BOT_2` | Тестовий чат. При `APP_ENV=local` **усі** повідомлення йдуть сюди замість справжніх чатів |
| `LOGIN_CODE_MAX_ATTEMPTS` | Скільки неправильних спроб ввести код входу дозволено, перш ніж код анулюється (за замовчуванням 5) |
| `EVENT_PUSH_REMINDERS_ENABLED` / `EVENT_PUSH_NEW_EVENT_ENABLED` | Нагадування про зустрічі / анонси нових зустрічей (`config/events.php`, за замовчуванням `true`; `false` + `php artisan optimize`, щоб вимкнути) |
| `SANCTUM_INACTIVITY_DAYS` | Сесія застосунку (токен Sanctum) перестає діяти після стількох днів без використання (за замовчуванням 90, `0` — ніколи); застарілі токени щодня видаляє `tokens:prune-inactive` |
| `GEMINI_API_KEY` | Google Gemini: щоденний дайджест і щомісячна статистика згадок |
| `GEMINI_MODEL` | Модель для тексту щомісячної статистики згадок (типово `gemini-helium`) |
| `GEMINI_DIGEST_MODEL`, `GEMINI_DIGEST_THINKING` | Модель дайджесту (типово `gemini-helium`) і рівень мислення (`minimal`/`low`/`medium`/`high`, порожньо = типовий для моделі). Порівняти моделі без надсилання: `php artisan tg:send-daily-digest 2026-12-22 --preview --model=gemini-3.6-flash` (`--test` замість `--preview` надсилає результат у тестовий чат) |
| `GEMINI_DIGEST_FALLBACK_MODEL`, `GEMINI_DIGEST_FALLBACK_THINKING` | Запасна модель, якщо основна двічі не відповіла (типово `gemini-3.5-flash-lite`, `high`) |
| `FIREBASE_CREDENTIALS` | Шлях до JSON сервісного акаунта Firebase (пуші) |
| `MONOBANK_TOKEN`, `MONOBANK_JAR_ID` | Банка Monobank для внесків |
| `AUTORIA_API_KEY` | Синхронізація оголошень Autoria |
| `MOBILE_*` | Universal/App Links мобільного застосунку (`config/mobile.php`) |

Правила клубу (мінімальний внесок за сезон, місяць початку сезону) — у `config/club.php`.

URL вебхука Telegram: `https://<host>/api/telegram/webhook`. Зареєструвати або оновити його:

```bash
php artisan tg:set-webhook          # показує поточні й нові налаштування, просить підтвердження
php artisan tg:set-webhook --info   # лише показує поточні налаштування (getWebhookInfo)
```

Команда лишає поточний URL вебхука (або бере `APP_URL` + `/api/telegram/webhook`, якщо вебхук ще не задано; `--url=` його перевизначає), передає `TELEGRAM_WEBHOOK_SECRET` як `secret_token` і типи оновлень з `config/telegram.php` (`bots.mybot.allowed_updates`: `message`, `chat_member`, `my_chat_member`, `callback_query`). Без секрету вона не запускається, а якщо якийсь тип оновлень перестане приходити — попереджає. Запустіть її один раз після деплою версії з кнопками в повідомленні про вхід: до цього Telegram не надсилає натискання кнопок (`callback_query`). Використовуйте її замість `telegram:webhook --setup` з SDK, який не передає секрет.

## Тести і стиль коду

```bash
vendor/bin/sail pest                                   # увесь набір
vendor/bin/sail pest --filter="назва тесту"            # один тест
vendor/bin/sail pint                                   # стиль коду (пресет Laravel)
```

- Тести працюють із базою `testing` (її створює MySQL-контейнер Sail). Міграції написані під MySQL, SQLite не підтримується.
- **Перед запуском тестів переконайтеся, що немає кешу конфігу** (`bootstrap/cache/config.php`). Інакше Laravel проігнорує `phpunit.xml`, і `RefreshDatabase` зітре вашу робочу базу. Очистити кеш: `vendor/bin/sail artisan optimize:clear`.
- `phpunit.xml` підміняє токен бота й усі `TELEGRAM_CHAT_*` тестовими значеннями, тож тести ніколи не звертаються до справжнього бота й чатів клубу, навіть коли в `.env` справжні; тести, що надсилають повідомлення, мокають `Telegram\Bot\Api` і задають потрібні чати через `config()`.

## Структура (те, що відрізняється від стандартного Laravel)

| Шлях | Що там |
|---|---|
| `routes/api.php` | Основна частина продукту: API для мобільного застосунку |
| `app/Eloquent/*Eloquent.php` | Статичні хелпери запитів і дій для кожної сутності (не моделі) |
| `app/Helper/ResponseHelpers.php` | `success()` / `error()` — формат відповідей API |
| `app/Services/Telegram` | Бот: DTO вебхука, обробники команд і подій чатів |
| `app/Notifications/Channels/TelegramChannel.php` | Єдиний шлях надсилання в Telegram; чати обираються через `App\Enum\EnumTelegramEvents`. Невдала відправка логується й надходить у чат системних помилок; викликач отримує виняток, лише якщо payload встановлює `throwOnFailure` |
| `resources/lang/uk/telegram.php` | Шаблони повідомлень Telegram |
| `app/Services/Digest`, `app/Services/Gemini` | Щоденний AI-дайджест |
| `routes/console.php` | Задачі за розкладом |
| `specs/` | Специфікації фіч (Spec-Kit) |

## Процес розробки

- Фічі проходять через [Spec-Kit](docs/speckit-stack/README.uk.md): у `specs/NNN-feature/` лежать специфікація, план і задачі.
- Увесь цикл однією командою: `/tt-feature <задача або шлях до .md-файлу>` проходить specify → clarify → plan → tasks → analyze → implement, по дорозі ставить питання і перед реалізацією просить підтвердження. Додайте «без підтверджень», щоб пройти все підряд без зупинок.
- Принципи проєкту: `.specify/memory/constitution.md` (простота/YAGNI, стандартні конвенції Laravel, код без зауважень Pint).
- Домовленості для ендпоінтів, моделей, черг і повідомлень Telegram: `.claude/skills/tt-*`. Інструкції для Claude Code: `CLAUDE.md`.

## Деплой

`php artisan deploy` на сервері: `git pull origin main`, `composer install`, `migrate`, `optimize`. Деплоїться лише гілка `main`.
