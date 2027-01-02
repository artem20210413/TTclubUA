# TT-Club

> Ukrainian version: [README.uk.md](README.uk.md)

Backend for the Ukrainian **Audi TT owners' club**. It serves the club's mobile app (JSON API), a public registration website, and a Telegram bot that lives in the club's chats.

## Features

- **Members & cars**: profiles, roles, cities, members' cars, Excel import and export of members.
- **TT market**: Audi TT listings synced from Autoria twice a day (`external-cars` API). When AUTO.RIA answers 403, the sync stops without retries and the system-errors chat gets an alert that names the reason (the developer package is exhausted, the API key is rejected, or unknown) and links to the cabinet page that fixes it; at most one alert a day per reason.
- **Registration**: public form on the website → admin review → approval into a member account. Admins decide in the app (`POST /api/registration/{id}/approve`, `/change-active`) or right in the welcome chat (see the Telegram bot below). The application reaches the chat through the queue (`SandRegistrationToTg`), so the form answers at once; it needs a running queue worker.
- **"Fa-fa" mentions**: members photograph club cars on the road; the owner gets a push and a post in the club chat. The monthly Telegram tops (`tg:send-stats-mention`) and the rating in the app (`GET /api/mention/stats`, full lists in `/stats/hunters` and `/stats/cars`, `period=month|all`) share one set of rules in `MentionRatingService`: fa-fa to one's own car and members who left the club do not count, the same car with a new owner is another car, equal results share a place (1, 2, 2, 3), the month is the Kyiv one.
- **Finance**: membership fees per season, costs, Monobank jar integration (webhook), season statistics.
- **Club life**: events/calendar, partners and promotions, goods with purchase requests, prize draws, suggestions.
- **Home screen banners**: `GET /api/home-banners` returns the status (`active`, `inactive`, `hidden`) of each block on the app's home screen (`merch`, `partners`, `costs`, `world_map`, `draws`, `bazaar`, `birthdays`, `quiz`); the app hides or dims a block accordingly. Statuses live in the `home_banners` table (`active`, `inactive`, `hidden`, `admin_only`) and are changed directly in the database. `hidden` hides a banner from everyone. Admins and copywriters get `inactive` and `admin_only` banners as `active`, so they can open a page before it opens for everyone else; other members get `inactive` and `hidden` respectively. The app never receives `admin_only`. Blocks come in the order of the `position` column (lower = higher on the screen, then by `id`; default 100); the order is changed in the database too.
- **Birthdays on the home screen**: `GET /api/home/birthdays` (any member) returns `{days: 7, total, items}`: active club members (`is_tt`) whose birthday falls today or within the next 6 days (`Europe/Kyiv`), nearest first, then by name, at most 50. Each item has only `id`, `name`, `profile_image`, `birthday` (`dd.mm`, no year), `days_until` (0 = today), `is_today` and `has_app_login`; no phone, email, address or birth year. The window works across the new year (on 28.12 members born on 02.01 are listed after 30.12), and 29 February is celebrated on 1 March in non-leap years. The Telegram birthday lists use the same selection: `tg:sending-list-of-birthdays 0` (daily at 09:00) = today, `8` (Sundays at 15:00) = 8 days counting today. Contract: `specs/014-home-birthdays/contracts/home-birthdays-api.md`.
- **"Чия це TT?" game**: once a day, at `day_starts_at` from `config/quiz.php` (Kyiv time), the server picks a random club car with a photo (no repeats for 14 days); every member sees the same photo and picks the owner out of three names, one attempt a day. The first correct answer of the day gives 3 points, later ones 1, a mistake 0. `GET /api/car-quiz` returns the quiz (without the owner until the member answers) and the member's month score and streak; `POST /api/car-quiz/{quiz}/answer` checks the answer on the server; `GET /api/car-quiz/stats` returns today's results, tables of the current and last month, all-time records (everyone who played, with places) and own totals. The quiz is created by `quiz:create`, scheduled daily at the same time (if it did not run, by the first request of the day; a failure is reported to the system-errors chat), with a copy of the photo under a random name, because the original URL is returned by the car search together with the owner; copies are deleted after 30 days. The numbers are in `config/quiz.php`. The `quiz` home screen block is `admin_only` until its status is changed in `home_banners`.
- **Telegram bot**:
  - login to the app by a one-time code sent in Telegram (not for deactivated members);
  - a login alert after every login (password or code) with the method, device, IP and time and a "🚫 Це не я — завершити всі сесії" button; after a "Так" confirmation it ends all the member's app sessions (Sanctum tokens) and the pending login code. An admin setting a member's password also ends that member's sessions;
  - linking a Telegram account by sharing your own contact; `/setpassword` and other bot commands;
  - decision buttons for membership applications: right after an application's dossier the welcome chat gets "📝 Заявка #N — Name" with "✅ Прийняти" / "❌ Відхилити". Each needs a "Так" / "Ні" confirmation, and only active members with the `admin` role and a linked Telegram can press them. Approval does exactly what the app's approve does; rejection is the app's deactivation (the application can be re-activated and is removed after 30 days). After a decision the buttons disappear and a line with the outcome, the admin and the time is shown under the text. Decisions made in the app update the same message (re-activation brings the buttons back); its chat and message ids are stored in `registrations.telegram_chat_id` / `telegram_message_id`. Applications submitted before this have no buttons. Contract: `specs/013-registration-tg-buttons/contracts/telegram-decision-buttons.md`;
  - a member's dossier on demand for admins: `POST /api/user/{user}/resend-dossier` (role `admin`) sends the member's current profile, all cars (inactive ones marked) and then the avatar and active cars' photos to the requesting admin's private chat with the bot, never to a group chat. The request waits for Telegram, so a failure reaches the admin as an error (`error` 1 — no linked Telegram, 2 — the bot cannot write to the admin, 3 — not sent, 4 — text sent but photos not); a repeat for the same member within 10 s gets 429. API contract: `specs/012-resend-dossier-tg/contracts/resend-dossier-api.md`;
  - join/leave tracking in the main club chat (activates/deactivates accounts; the log chat also gets the member count before and after), welcome message;
  - daily AI digest of the main chat at 22:00, covering 22:00–22:00 (Google Gemini), birthdays, monthly mention stats, pinned messages;
  - system-error alerts to a dedicated chat, including every failed Telegram send.
- **App sessions** (Sanctum tokens): a session expires after `SANCTUM_INACTIVITY_DAYS` days without use (90 by default; active members are not logged out). Deactivating a member (by an admin, by leaving the main club chat, or deleting the account) ends all their sessions, and a deactivated member's token is rejected on every request (401).
- **First app login**: every member object in the API (`UserResource`, `UserWithCarsResource`, `UserSmallResource`, `UserBirthdayResource`) has `has_app_login` (bool), so admins see on the profile screen whether a member has ever logged in to the app. The first successful login (password or Telegram code) sets `users.app_first_login_at` once, without changing `updated_at` or writing an audit entry; the migration filled it for earlier logins from the earliest remaining trace (Sanctum token, FCM token, Telegram login alert). The date itself is not returned. Spec: `specs/016-app-first-login/`.
- **Push notifications** via Firebase Cloud Messaging.

## Tech stack

| Area | Used |
|---|---|
| Framework | Laravel 11, PHP 8.2+ |
| Auth | Sanctum (API tokens), Jetstream/Fortify, spatie/laravel-permission (roles) |
| Data | MySQL 8, Eloquent, owen-it/laravel-auditing, spatie/laravel-medialibrary |
| Integrations | irazasyed/telegram-bot-sdk, kreait/laravel-firebase, Google Gemini, Monobank, Autoria |
| Front (website) | Blade, Livewire 3, Tailwind, Vite |
| Tests | Pest 3 |

## Getting started (Laravel Sail)

Requirements: Docker.

```bash
cp .env.example .env              # then fill in the values (see below)
composer install                  # or: docker run --rm -v "$(pwd)":/app -w /app laravel/sail-php83-composer composer install
vendor/bin/sail up -d
vendor/bin/sail artisan key:generate
vendor/bin/sail artisan migrate --seed
vendor/bin/sail npm install && vendor/bin/sail npm run build
```

The app is available at http://localhost (MySQL on port 3306). The seeders create roles and permissions, car models/generations, colors, cities, and publication types.

Background work needs two extra processes:

```bash
vendor/bin/sail artisan queue:work      # queue (QUEUE_CONNECTION=database)
vendor/bin/sail artisan schedule:work   # scheduler, see routes/console.php
```

> An older Docker setup is kept in `_docker/`: `cd _docker && ./srv up`, `./srv artisan migrate`, `./srv artisan db:seed`, `./srv npm install`, `./srv npm run build` (nginx on :8080).

## Configuration

Besides the standard Laravel variables (`APP_*`, `DB_*`, `CACHE_STORE`, `QUEUE_CONNECTION`, …):

| Variable | Purpose |
|---|---|
| `TELEGRAM_BOT_TOKEN` | Bot token |
| `TELEGRAM_WEBHOOK_SECRET` | Secret checked in the `X-Telegram-Bot-Api-Secret-Token` header. **Set it in production**; when empty the webhook accepts any request |
| `TELEGRAM_CHAT_TT_CLUB` | Main club chat: join/leave tracking, welcome, digest, mentions |
| `TELEGRAM_CHAT_WELCOME` | Admin log chat: registrations, member changes, birthdays, Monobank jar payments that could not be matched to a member |
| `TELEGRAM_CHAT_SUGGESTIONS`, `TELEGRAM_CHAT_PURCHASE_REQUESTS` | Suggestions and purchase requests |
| `TELEGRAM_CHAT_SYSTEM_ERRORS` | System error alerts |
| `TELEGRAM_CHAT_TEST_BOT_2` | Test chat. With `APP_ENV=local` **all** messages go here instead of real chats |
| `LOGIN_CODE_MAX_ATTEMPTS` | Wrong login-code attempts allowed before the code is revoked (default 5) |
| `SANCTUM_INACTIVITY_DAYS` | An app session (Sanctum token) stops working after this many days without use (default 90, `0` = never); stale tokens are deleted daily by `tokens:prune-inactive` |
| `GEMINI_API_KEY` | Google Gemini: daily digest and monthly mention stats |
| `GEMINI_MODEL` | Model for the monthly mention stats text (default `gemini-helium`) |
| `GEMINI_DIGEST_MODEL`, `GEMINI_DIGEST_THINKING` | Digest model (default `gemini-helium`) and its thinking level (`minimal`/`low`/`medium`/`high`, empty = model default). Compare models without sending: `php artisan tg:send-daily-digest 2026-12-22 --preview --model=gemini-3.6-flash` (`--test` instead of `--preview` sends the result to the test chat) |
| `GEMINI_DIGEST_FALLBACK_MODEL`, `GEMINI_DIGEST_FALLBACK_THINKING` | Used when the main model fails twice (default `gemini-3.5-flash-lite`, `high`) |
| `FIREBASE_CREDENTIALS` | Path to the Firebase service-account JSON (push notifications) |
| `MONOBANK_TOKEN`, `MONOBANK_JAR_ID` | Monobank jar for membership fees |
| `AUTORIA_API_KEY` | Autoria car sync |
| `MOBILE_*` | Universal/App Links for the mobile app (`config/mobile.php`) |

Club rules (minimum season fee, season start month) live in `config/club.php`.

Telegram webhook URL: `https://<host>/api/telegram/webhook`. Register or update it with:

```bash
php artisan tg:set-webhook          # shows the current settings and the new ones, asks for confirmation
php artisan tg:set-webhook --info   # only shows the current settings (getWebhookInfo)
```

The command keeps the current webhook URL (or uses `APP_URL` + `/api/telegram/webhook` when none is set; `--url=` overrides it), sends `TELEGRAM_WEBHOOK_SECRET` as `secret_token` and the update types from `config/telegram.php` (`bots.mybot.allowed_updates`: `message`, `chat_member`, `my_chat_member`, `callback_query`). It refuses to run without the secret and warns when an update type would stop arriving. Run it once after deploying the version with login-alert buttons: until then Telegram does not deliver button presses (`callback_query`). Use it instead of the SDK's `telegram:webhook --setup`, which does not send the secret.

## Tests and code style

```bash
vendor/bin/sail pest                                   # whole suite
vendor/bin/sail pest --filter="name of the test"       # a single test
vendor/bin/sail pint                                   # code style (Laravel preset)
```

- Tests use the `testing` database (created by the Sail MySQL container); migrations are MySQL-only, SQLite is not supported.
- **Before running tests make sure there is no config cache** (`bootstrap/cache/config.php`). Otherwise Laravel ignores `phpunit.xml` and `RefreshDatabase` wipes your dev database. Clear it with `vendor/bin/sail artisan optimize:clear`.
- `phpunit.xml` replaces the bot token and every `TELEGRAM_CHAT_*` with test values, so tests never reach the real bot or club chats even when `.env` holds real ones; tests that send mock `Telegram\Bot\Api` and set the chats they need with `config()`.

## Project structure (what is not standard Laravel)

| Path | What is there |
|---|---|
| `routes/api.php` | The main product surface: API for the mobile app |
| `app/Eloquent/*Eloquent.php` | Static query/command helpers per entity (not models) |
| `app/Helper/ResponseHelpers.php` | `success()` / `error()` — the API response envelope |
| `app/Services/Telegram` | Bot: webhook DTOs, command handlers, chat-event handler |
| `app/Notifications/Channels/TelegramChannel.php` | The only way messages are sent to Telegram; chats are chosen via `App\Enum\EnumTelegramEvents`. A failed send is logged and reported to the system-errors chat; the caller only gets the exception when the payload sets `throwOnFailure` |
| `resources/lang/uk/telegram.php` | Telegram message templates |
| `app/Services/Digest`, `app/Services/Gemini` | Daily AI digest |
| `routes/console.php` | Scheduled tasks |
| `specs/` | Feature specifications (Spec-Kit) |

## Development workflow

- Features go through [Spec-Kit](docs/speckit-stack/README.md): `specs/NNN-feature/` holds the spec, plan and tasks.
- The whole cycle in one command: `/tt-feature <task or path to a .md file>` runs specify → clarify → plan → tasks → analyze → implement, asks questions along the way and asks for confirmation before implementing. Add «без підтверджень» to run it end to end without stops.
- Project principles: `.specify/memory/constitution.md` (simplicity/YAGNI, standard Laravel conventions, Pint-clean code).
- House conventions for endpoints, models, queued jobs and Telegram messages: `.claude/skills/tt-*`. Guidance for Claude Code: `CLAUDE.md`.

## Deploy

`php artisan deploy` on the server: `git pull origin main`, `composer install`, `migrate`, `optimize`. Only the `main` branch is deployed.
