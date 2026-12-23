# TODO

Fixes and technical debt found by code reviews and audits. Feature ideas live in
[`ideas.md`](ideas.md). Every item is done in its own branch from `main` (`fix/…`); when it is
done, set the status and add the branch.

**Statuses:** ⬜ to do · 🚧 in progress · 🟡 done in `dev`, not on `main` yet · ✅ on production · ❌ won't do

---

## Code review 2026-12-16

Reviewed: the backend (branch `main`, which is on production) and the mobile app
`TTclubUA_Flutter` (branch `release_1.4.4.36`). Nothing was changed or pushed during the review.
**Both repositories are public**, so anything in the code is visible to anyone.

### Order of work

1. Roles (CR-01) — today.
2. Merge `dev` into `main` and deploy (CR-03).
3. Monobank (CR-02) and revoking tokens on deactivation (CR-04).
4. Profile photo (CR-05), test endpoints (CR-07), login code (CR-06).
5. Member data privacy (CR-09), file validation (CR-10), secure token storage and 401 handling in the app (CR-M01, CR-M02).

### Summary

| ID | Item | Priority | Status | Branch |
|---|---|---|---|---|
| [CR-01](#cr-01--any-member-can-make-themselves-admin) | Any member can make themselves admin | 🔴 critical | 🟡 in `dev` | `fix/user-roles-escalation` |
| [CR-02](#cr-02--monobank-payments-can-be-forged) | Monobank payments can be forged | 🔴 critical | ⬜ | — |
| [CR-03](#cr-03--fixes-from-dev-are-not-on-production) | Fixes from `dev` are not on production | 🔴 critical | ⬜ | — |
| [CR-04](#cr-04--a-deactivated-member-stays-in-the-app) | A deactivated member stays in the app | 🔴 critical | 🟡 in `dev` | `fix/deactivated-user-sessions` |
| [CR-05](#cr-05--anyone-can-change-anyones-profile-photo) | Anyone can change anyone's profile photo | 🟠 high | ⬜ | — |
| [CR-06](#cr-06--telegram-login-code-can-be-brute-forced) | Telegram login code can be brute-forced | 🟠 high | ⬜ | — |
| [CR-07](#cr-07--open-test-endpoints) | Open test endpoints | 🟠 high | ⬜ | — |
| [CR-08](#cr-08--telegram-webhook-passes-everything-without-a-secret) | Telegram webhook passes everything without a secret | 🟠 high | ⬜ | — |
| [CR-09](#cr-09--members-personal-data-is-visible-to-every-member) | Members' personal data is visible to every member | 🟠 high | ⬜ | — |
| [CR-10](#cr-10--uploads-are-not-checked-to-be-images) | Uploads are not checked to be images | 🟡 medium | ⬜ | — |
| [CR-11](#cr-11--public-registration-form-has-no-rate-limit-or-captcha) | Public registration form has no rate limit or captcha | 🟡 medium | ⬜ | — |
| [CR-12](#cr-12--app_key-in-envexample) | `APP_KEY` in `.env.example` | 🟡 medium | ⬜ | — |
| [CR-13](#cr-13--per_page-is-not-limited) | `per_page` is not limited | 🟡 medium | ⬜ | — |
| [CR-14](#cr-14--prompt-injection-into-the-daily-digest) | Prompt injection into the daily digest | 🟢 low | 🚧 | `017-digest-quality` |
| [CR-15](#cr-15--sendcode-reveals-whether-a-phone-is-in-the-club) | `sendCode` reveals whether a phone is in the club | 🟢 low | ⬜ | — |
| [CR-16](#cr-16--registration-approve-and-change-active-answer-401-instead-of-409) | Registration `approve` / `change-active` answer 401 instead of 409 | 🟡 medium | ⬜ | — |
| [CR-17](#cr-17--fa-fa-push-names-the-wrong-member) | "Фа-фа" push names the wrong member | 🟡 medium | ⬜ | — |
| [CR-M](#mobile-app-ttclubua_flutter) | Mobile app (10 items) | — | ⬜ | — |
| [CR-Q](#backend-code-quality) | Backend code quality (6 items) | — | ⬜ | — |

---

### CR-01 — Any member can make themselves admin

**Status:** 🟡 done in `dev` (`fix/user-roles-escalation`, commit `fd3f1ba`), not on `main` yet — see CR-03.

`POST /api/user` is open to every logged-in member, `UpdateUserRequest` accepted a `roles` field and
`User::updateCustom()` called `syncRoles`. A request with `{"roles":["admin"]}` gave full access.

- [x] Remove `roles` from updating your own profile.
- [x] Change roles only through the admin `updateById` with its own FormRequest (`UpdateUserByAdminRequest`).
- [x] Test (`UserRoleEscalationTest`).

### CR-02 — Monobank payments can be forged

**Status:** ⬜ to do

- The webhook `/api/webhook/monobank` does not check that the request comes from Monobank.
- The jar ID is hard-coded in the public repo (`EnumMonoAccount`).
- `/api/finance/jar-monobank?userId=N` (and web `/redirect-jar-monobank`) is open without auth and returns the payment hash for anyone.
- The hash is predictable: sha256 of jarId, userId and the time, with no secret.

So anyone can "credit" a contribution of any amount to any member. The rest of the Monobank logic is
right (idempotency by `statement_id`, `lockForUpdate`, one-time hashes, alerts on unmatched
payments); only the source check is missing.

- [ ] Secret in the webhook URL, checked with `hash_equals`.
- [ ] Before crediting, confirm the operation through the Monobank API (`/personal/statement`) by id and amount.
- [ ] Put `jar-monobank` behind `auth:sanctum` and take the user from the token, not from `userId`.
- [ ] Generate the hash with `Str::random(40)`.
- [ ] Tests: forged webhook is rejected; `jar-monobank` without a token gets 401.

### CR-03 — Fixes from `dev` are not on production

**Status:** ⬜ to do

On `main` anyone can edit someone else's car and change or delete its photos
(`POST /api/car/{id}`, `/collections`), and `/api/login` has no attempt limit. Both are fixed in
`dev` (`fix/car-ownership`, `fix/login-throttle`).

- [ ] Merge `dev` into `main` and deploy (`php artisan deploy`).
- [ ] Ships together: CR-01 (`fix/user-roles-escalation`) and CR-04 (`fix/deactivated-user-sessions`).
- [ ] After deploy: deactivated members with a live session are logged out at once; anyone who has not opened the app for 90+ days logs in again. Optional env `SANCTUM_INACTIVITY_DAYS` (default 90); the new scheduled `tokens:prune-inactive` runs daily at 03:25.

### CR-04 — A deactivated member stays in the app

**Status:** 🟡 done in `dev` (`fix/deactivated-user-sessions`, commit `943d933`), not on `main` yet — see CR-03.

`userChangeActive` did not delete tokens, `auth:sanctum` did not check `active`, and tokens never
expired (`sanctum.expiration = null`).

- [x] Delete all tokens on deactivation (`User::booted()`).
- [x] Reject a deactivated member's token on every `auth:sanctum` route.
- [x] Token lifetime: expires after `SANCTUM_INACTIVITY_DAYS` (90) days without use; `tokens:prune-inactive` deletes stale ones.
- [x] Test (`UserSessionLifetimeTest`).

### CR-05 — Anyone can change anyone's profile photo

**Status:** ⬜ to do

`POST /api/user/{user}/profile-picture` has no role check.

- [ ] Add `role:admin`.
- [ ] Test: a regular member gets 403.

### CR-06 — Telegram login code can be brute-forced

**Status:** ⬜ to do

The code is 4 digits, 5 attempts per code, a new code every 15 s from one IP (`params.throttle`
only looks at the query string, while the phone is in the body). From several IPs the code can
realistically be guessed.

- [ ] 6-digit code.
- [ ] Rate limit by phone number (not only by IP).
- [ ] An overall counter of failed attempts per member (not only per code).

### CR-07 — Open test endpoints

**Status:** ⬜ to do

`GET /api/telegram/test` is open and sends a message to the test chat; `GET /api/test` is open too.

- [ ] Remove them, or put them behind `auth:sanctum` + `role:admin`.

### CR-08 — Telegram webhook passes everything without a secret

**Status:** ⬜ to do

`VerifyTelegramWebhook` lets every request through when the secret is not set ("fallback for dev").

- [ ] On production (`APP_ENV=production`) reject requests when the secret is empty.

### CR-09 — Members' personal data is visible to every member

**Status:** ⬜ to do

`/api/user/all`, `/user/search` and `/user/{user}` return to every member the phone, email, birth
date and gift address of everyone, inactive members included.

- [ ] A separate "public" profile resource with only what other members need.
- [ ] Full data only for the member themselves and for admins.
- [ ] Decide whether inactive members should be listed at all.

### CR-10 — Uploads are not checked to be images

**Status:** ⬜ to do

File uploads only check the size, without `image`/`mimes`. A non-image gives 500.

- [ ] Add `image` / `mimes:` rules to every upload FormRequest.

### CR-11 — Public registration form has no rate limit or captcha

**Status:** ⬜ to do

Each application on `/register` processes up to two photos of 20 MB each.

- [ ] Rate limit on `POST /register`.
- [ ] Captcha (or at least a honeypot).

### CR-12 — `APP_KEY` in `.env.example`

**Status:** ⬜ to do

- [ ] Replace it with an empty `APP_KEY=` in `.env.example`.
- [ ] If the production key was ever taken from there, generate a new one (mind encrypted data and sessions).

### CR-13 — `per_page` is not limited

**Status:** ⬜ to do

List endpoints take `per_page` as is, so a client can ask for a huge page.

- [ ] Cap `per_page` (for example `integer|min:1|max:100`) in every list endpoint.

### CR-14 — Prompt injection into the daily digest

**Status:** 🚧 done in branch `017-digest-quality`, not in `dev` yet

The Gemini digest takes text from the chat, so a member can slip in an instruction and the bot will
publish something on behalf of the club.

- [x] Mark chat messages as data in the prompt; check the output (length, links, mentions) before publishing.

### CR-15 — `sendCode` reveals whether a phone is in the club

**Status:** ⬜ to do · low risk

`sendCode` answers differently for "no such phone" and "no Telegram", so anyone can check whether a
person is a club member.

- [ ] One neutral answer for both cases.

---

### Found after the review (2026-12-17)

### CR-16 — Registration `approve` and `change-active` answer 401 instead of 409

**Status:** ⬜ to do

`POST /api/registration/{id}/approve` and `/change-active` throw
`ApiException('Користувач вже створено.', 0, 401)` when the application is already approved
(`RegistrationController`). 401 means "not logged in", so the app has to except these paths from its
401 handling (and will have to again once CR-M02 logs out centrally).

- [ ] Answer 409 Conflict.
- [ ] Then remove the exception for these paths from the app's 401 handling.

### CR-17 — "Фа-фа" push names the wrong member

**Status:** ⬜ to do

`NotificationFactory::mentionCreated` puts the recipient's own name (`$caughtUser->name`) into the
push body ("… помітив твою ТТшку") instead of the member who spotted the car (`$mention->owner->name`).
`data.sender_id` (`$mention->owner_id`) is already right in `dev` (commit `a97f267`).

- [ ] Use `$mention->owner->name` in the body.
- [ ] Test on the push text.

---

### Mobile app (`TTclubUA_Flutter`)

These items belong to the Flutter repository; they are listed here so the whole review stays in one
place. The working list is in the Flutter repo: `docs/todo.md` + `docs/todo.uk.md` (branch
`release_1.4.4.38`).

- [ ] **CR-M01** Store the token in `flutter_secure_storage` instead of `SharedPreferences`.
- [ ] **CR-M02** One central 401 handler: when a session is revoked ("Це не я" in Telegram), log the user out.
- [ ] **CR-M03** One HTTP client instead of two (`http` in 25 files, `dio` in 2): base URL, headers, timeouts and an error interceptor.
- [ ] **CR-M04** Timeouts on all requests (today only in `city.dart`).
- [ ] **CR-M05** `CHECK_API` shows the raw server response body to the user.
- [ ] **CR-M06** The `ttclubua://login-tg-code` link can be caught by another app on Android, and a crafted link with someone else's code logs the user into someone else's account. Keep only https App Links and ask for confirmation.
- [ ] **CR-M07** 46 `print` calls, some print server responses. Replace with a logger under `kDebugMode`.
- [ ] **CR-M08** No Crashlytics or Sentry: crashes on users' phones are not visible.
- [ ] **CR-M09** Big screens of 600–800 lines with many `setState` (`User.dart`, `UpdateUserScreen.dart`, `FinanceScreen.dart`, `Calendar.dart`): split into widgets, move the logic out.
- [ ] **CR-M10** Repo hygiene: `main` has not moved since October 2025 (work goes on in release branches); `version` in `pubspec` (1.4.1+26) does not match 1.4.4.36; only 4 tests; add `google-services.json` to `android/.gitignore` explicitly.

### Backend code quality

- [ ] **CR-Q01** `try/catch ApiException` around `findOrFail` catches nothing; use route model binding.
- [x] **CR-Q02** `addCollections`: `Car::find` without a null check gives 500. 🟡 Done in `dev` (`findOrFail`, `fix/car-ownership`).
- [ ] **CR-Q03** `birth_date` has no format rule; `Carbon::parse` on garbage input gives 500.
- [ ] **CR-Q04** Roles are scattered as strings across routes; Policies (`CarPolicy`, `UserPolicy`) would keep the rules in one place.
- [ ] **CR-Q05** Dead code: `RegiserFormRequestOLD`, `indexOld`, `registration`, `TestController`, leftovers of Jetstream Teams.
- [ ] **CR-Q06** No tests that a regular member gets 403 on admin routes. They would have caught CR-01, CR-03 and CR-05.

### What is done well (keep it)

- Tidy Laravel structure: FormRequests, Resources, Jobs, Notifications, a single Telegram sending channel, a detailed `CLAUDE.md` and a README in two languages.
- Telegram webhook secret with `hash_equals`, login code attempt limit, an alert on every login with the "Це не я" button that revokes all sessions, other sessions ended on password change, change audit.
- Monobank logic: idempotency by `statement_id`, `lockForUpdate`, one-time hashes, alerts on unmatched payments.
- About 38 Pest feature tests, including webhook security and session revocation.
- No `.env`, Firebase keys, bot token or keystore found in the code or history.
- The app: central headers with version and platform, App Links with `autoVerify`, a neat `DeepLinkService`, one design system (`TTColors`, `TTTextStyle`, own components).
