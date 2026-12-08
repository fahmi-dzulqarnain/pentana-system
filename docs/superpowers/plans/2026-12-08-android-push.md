# Android Push Notifications Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Android members receive every push an iPhone member receives, stop getting routine-notice emails while their push works, and fall back to email when it stops.

**Architecture:** The server gains a Firebase Cloud Messaging channel beside the APNs one; device tokens are split by platform, and an Android token only replaces email while the app has confirmed it in the last 14 days. The Android app initialises Firebase from Gradle properties (no committed config file), keeps its token registered while notifications are allowed, shows pushes, opens the support thread for support pushes, and shows a one-time battery tip on phones that stop background apps.

**Tech Stack:** Laravel 12, `laravel-notification-channels/fcm` ^6.2 (pulls `kreait/laravel-firebase`), PHPUnit · Kotlin Multiplatform shared module (Ktor, kotlin.test) · Android app: Jetpack Compose, `firebase-messaging`, `kotlinx-coroutines-play-services`.

**Spec:** `docs/superpowers/specs/2026-12-08-android-push-and-passkeys-design.md` (Part 1). Read it first.

## Global Constraints

- Two repos. Tasks 1–5 are in `pentana-system`; tasks 6–11 are in `pentana-mobile`.
- `pentana-mobile`: branch from `origin/main` in a worktree under `../pentana-mobile-worktrees/`. Never build from the main checkout; it sits on an older branch.
- `pentana-system`: merging to `main` auto-deploys within minutes. Every server task must be inert until `FIREBASE_CREDENTIALS` is set. Open PRs; the owner merges.
- No queue worker: notifications send inline. Do not add `ShouldQueue`.
- Server tests run on SQLite; production is Postgres. Task 1's migration must also be run against a throwaway Postgres in Docker, never against production.
- Local `.env` points at the production database. No task writes to it except Task 11, which needs the owner's go-ahead at the time.
- No iOS behaviour change. iOS tokens are never subject to the freshness check.
- No Firebase key, `google-services.json` or service-account JSON is committed to either repo.
- New member-facing server strings go through `__()` with `lang/ms.json` and `lang/id.json` entries. (This plan adds none; push text reuses existing strings.)
- Android app strings are English literals, matching the existing screens.
- Freshness window: **14 days**. Token column width: **512**. Notification channel: id `notices`, name `PENTANA notices`, default importance. FCM HTTP timeout: **5 seconds**.
- Server checks: `composer test` and `vendor/bin/pint --test`. Mobile checks: `./gradlew :shared:allTests :androidApp:testDebugUnitTest :androidApp:assembleDebug`.

## Review Focus

1. **Member with both an iPhone and an Android phone** → both get the push; email is withheld if either counts as working push. (Task 3 test.)
2. **Android token registered but never confirmed (`confirmed_at` null) or confirmed 15 days ago** → member is emailed *and* still sent the push. (Task 3 tests.)
3. **Firebase unreachable while publishing to many members** → the first failure stops further FCM calls in that run; bell and email logic are unaffected; nothing throws. (Task 4 tests.)
4. **FCM token containing `:` on unregister** → the row is deleted. (Task 1 server test, Task 6 shared test.)
5. **Push tapped while signed out, or by an admin** → no thread opens, and the pending ticket does not survive into the next session. (Task 9 test.)

---

## Part A — Server (`pentana-system`)

### Task 1: Device tokens carry platform, freshness and longer tokens

**Files:**
- Create: `database/migrations/2026_12_08_000001_add_confirmed_at_to_device_tokens.php`
- Create: `config/push.php`
- Modify: `app/Models/DeviceToken.php`, `app/Models/User.php:291-305`, `app/Http/Controllers/Api/V1/DeviceTokenController.php`, `.env.example`
- Test: `tests/Feature/Api/PushNotificationTest.php`

**Interfaces:**
- Produces:
  - `device_tokens.confirmed_at` (nullable timestamp); `device_tokens.token` is `string(512)`, still unique.
  - `config('push.android_fresh_days')` → int, default 14, env `PUSH_ANDROID_FRESH_DAYS`.
  - `User::routeNotificationForApn(): array` → tokens where `platform = 'ios'` only.
  - `User::routeNotificationForFcm(): array` → tokens where `platform = 'android'` (stale ones included).
  - `User::hasFreshAndroidPush(): bool` → true when an `android` token has `confirmed_at >= now()->subDays(config('push.android_fresh_days'))`.

- [ ] **Step 1: Write the failing tests** (add to `PushNotificationTest`)

```php
public function test_registering_stamps_the_token_as_confirmed(): void
{
    $this->travelTo('2026-12-08 09:00:00');
    Sanctum::actingAs($member = User::factory()->create());

    $this->postJson('/api/v1/device-tokens', ['token' => 'fcm-1', 'platform' => 'android'])->assertCreated();

    $this->assertSame('2026-12-08 09:00:00', DeviceToken::firstWhere('token', 'fcm-1')->confirmed_at->toDateTimeString());
}

public function test_registering_again_refreshes_the_confirmation(): void
{
    Sanctum::actingAs($member = User::factory()->create());
    DeviceToken::create(['user_id' => $member->id, 'token' => 'fcm-1', 'platform' => 'android', 'confirmed_at' => now()->subDays(20)]);

    $this->postJson('/api/v1/device-tokens', ['token' => 'fcm-1', 'platform' => 'android'])->assertCreated();

    $this->assertTrue($member->hasFreshAndroidPush());
    $this->assertDatabaseCount('device_tokens', 1);
}

public function test_platform_must_be_ios_or_android_and_defaults_to_ios(): void
{
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/v1/device-tokens', ['token' => 't1', 'platform' => 'windows'])->assertStatus(422);
    $this->postJson('/api/v1/device-tokens', ['token' => 't2'])->assertCreated();
    $this->assertDatabaseHas('device_tokens', ['token' => 't2', 'platform' => 'ios']);
}

public function test_a_512_character_token_is_accepted_and_513_is_not(): void
{
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/v1/device-tokens', ['token' => str_repeat('a', 512), 'platform' => 'android'])->assertCreated();
    $this->postJson('/api/v1/device-tokens', ['token' => str_repeat('b', 513), 'platform' => 'android'])->assertStatus(422);
}

public function test_tokens_route_to_their_own_platform_only(): void
{
    $member = User::factory()->create();
    DeviceToken::create(['user_id' => $member->id, 'token' => 'apn-1', 'platform' => 'ios']);
    DeviceToken::create(['user_id' => $member->id, 'token' => 'fcm-1', 'platform' => 'android', 'confirmed_at' => now()]);

    $this->assertSame(['apn-1'], $member->routeNotificationForApn());
    $this->assertSame(['fcm-1'], $member->routeNotificationForFcm());
}

public function test_android_push_is_fresh_for_14_days_after_confirmation(): void
{
    $member = User::factory()->create();
    $token = DeviceToken::create(['user_id' => $member->id, 'token' => 'fcm-1', 'platform' => 'android', 'confirmed_at' => null]);
    $this->assertFalse($member->hasFreshAndroidPush());

    $token->update(['confirmed_at' => now()->subDays(14)->addMinute()]);
    $this->assertTrue($member->hasFreshAndroidPush());

    $token->update(['confirmed_at' => now()->subDays(14)->subMinute()]);
    $this->assertFalse($member->hasFreshAndroidPush());
}

public function test_a_token_with_a_colon_can_be_removed(): void
{
    Sanctum::actingAs($member = User::factory()->create());
    DeviceToken::create(['user_id' => $member->id, 'token' => 'abc:DEF_-123', 'platform' => 'android']);

    $this->deleteJson('/api/v1/device-tokens/abc%3ADEF_-123')->assertOk();

    $this->assertDatabaseCount('device_tokens', 0);
}
```

- [ ] **Step 2: Run them and confirm they fail**

Run: `php artisan test tests/Feature/Api/PushNotificationTest.php`
Expected: the seven new tests FAIL (unknown column / method / validation).

- [ ] **Step 3: Implement**

- Migration: `$table->string('token', 512)->change();` and `$table->timestamp('confirmed_at')->nullable();`. `down()` reverses both.
- `config/push.php`: `return ['android_fresh_days' => (int) env('PUSH_ANDROID_FRESH_DAYS', 14)];`
- `DeviceToken`: add `confirmed_at` to `$fillable`; cast it to `datetime`.
- `DeviceTokenController::store`: validate `token` as `required|string|max:512`, `platform` as `nullable|in:ios,android`; set `confirmed_at => now()` in the `updateOrCreate` values.
- `User`: the three methods in Interfaces. Update the docblock on `routeNotificationForApn`.
- `.env.example`: add `PUSH_ANDROID_FRESH_DAYS=14` beside the `APN_*` keys.

- [ ] **Step 4: Run the tests and the migration on Postgres**

Run: `php artisan test tests/Feature/Api/PushNotificationTest.php` → all PASS.

Then prove the migration on Postgres without touching production. Start a throwaway database and run the migrations against it with explicit overrides (never rely on `.env`):

```bash
docker run --rm -d --name pentana-pg-check -e POSTGRES_PASSWORD=check -p 54329:5432 postgres:16
DB_CONNECTION=pgsql DB_URL= DB_HOST=127.0.0.1 DB_PORT=54329 DB_DATABASE=postgres DB_USERNAME=postgres DB_PASSWORD=check php artisan migrate:fresh --force
docker stop pentana-pg-check
```

Before running the second line, run `DB_CONNECTION=pgsql DB_URL= DB_HOST=127.0.0.1 DB_PORT=54329 DB_DATABASE=postgres DB_USERNAME=postgres DB_PASSWORD=check php artisan db:show` and confirm it reports host `127.0.0.1` port `54329`. If it shows anything else, STOP: do not run `migrate:fresh`.
Expected: all migrations run with no error.

- [ ] **Step 5: Commit**

```bash
git add database/migrations config/push.php app/Models app/Http/Controllers/Api/V1/DeviceTokenController.php .env.example tests/Feature/Api/PushNotificationTest.php
git commit -m "feat(push): device tokens carry platform, confirmation time and longer tokens"
```

### Task 2: One push text per notification, shared by APNs and FCM

**Files:**
- Modify: `composer.json`, `composer.lock` (add `laravel-notification-channels/fcm:^6.2`)
- Create: `config/firebase.php` (published from `kreait/laravel-firebase`)
- Rename: `app/Notifications/Concerns/PushesViaApn.php` → `app/Notifications/Concerns/PushesToDevices.php`
- Modify: the ten notification classes: `LunchPublished`, `LunchesPublished`, `LunchVoteNudge`, `LunchPickSetByAdmin`, `LunchPickRemoved`, `ActivityNotification`, `PaymentVerified`, `PaymentRejected`, `BillReminder`, `SupportNotification` (all in `app/Notifications/`)
- Modify: `.env.example`
- Test: `tests/Feature/Notifications/PushTextParityTest.php` (create)

**Interfaces:**
- Produces, on trait `App\Notifications\Concerns\PushesToDevices`:
  - `abstract protected function pushTitle(): string;`
  - `abstract protected function pushBody(): string;`
  - `protected function pushData(): array` → `array<string, string>`, default `[]`.
  - `public function toFcm(object $notifiable): \NotificationChannels\Fcm\FcmMessage` → a message with a `notification` block (title = `pushTitle()`, body = `pushBody()`) and `data` = `pushData()`.
  - `withApn()` and `withApnOrMail()` keep their current names and behaviour in this task (Task 3 replaces them).
- `config('firebase.projects.app.credentials')` ← env `FIREBASE_CREDENTIALS`; `http_client_options.timeout` defaults to `5`.

- [ ] **Step 1: Install the package and publish its config**

```bash
composer require laravel-notification-channels/fcm:^6.2
php artisan vendor:publish --provider="Kreait\Laravel\Firebase\ServiceProvider" --tag=config
```

In `config/firebase.php` change the timeout line to `'timeout' => env('FIREBASE_HTTP_CLIENT_TIMEOUT', 5),`. Add `FIREBASE_CREDENTIALS=` and `FIREBASE_HTTP_CLIENT_TIMEOUT=5` to `.env.example` with a comment that the JSON lives on the server outside the repo.

Then open `vendor/laravel-notification-channels/fcm/src/FcmMessage.php` and `src/Resources/Notification.php` and confirm how the notification block is set (expected: `FcmMessage::create()->notification(new \NotificationChannels\Fcm\Resources\Notification(title: …, body: …))->data([...])`, and `data()` throws on non-string values). Use what the installed version actually offers.

Run: `composer test` → still all PASS (nothing uses the package yet).

- [ ] **Step 2: Write the failing test**

`PushTextParityTest` builds one instance of each of the ten notifications (construct them the way their existing tests do: see `tests/Feature/Api/PushNotificationTest.php`, `tests/Feature/PaymentRejectedNotificationTest.php`, `tests/Feature/Support/`, `tests/Feature/Lunch/`). For each `[$notification, $member]`:

```php
$apn = $notification->toApn($member);
$fcm = $notification->toFcm($member)->toArray();

$this->assertSame($apn->title, $fcm['notification']['title']);
$this->assertSame($apn->body, $fcm['notification']['body']);
```

Plus two support cases:

```php
public function test_a_member_facing_support_push_carries_the_ticket_id_as_a_string(): void
{
    // a SupportNotification subclass whose deepLinksToThread() is true, for ticket id 42
    $this->assertSame(['ticket_id' => '42'], $notification->toFcm($member)->toArray()['data']);
}

public function test_a_support_push_to_the_committee_carries_no_ticket_id(): void
{
    // a subclass whose deepLinksToThread() is false
    $this->assertArrayNotHasKey('data', array_filter($notification->toFcm($member)->toArray()));
}
```

(If `FcmMessage::toArray()` names its keys differently in the installed version, assert on the equivalent public properties instead.)

- [ ] **Step 3: Run it and confirm it fails**

Run: `php artisan test tests/Feature/Notifications/PushTextParityTest.php`
Expected: FAIL, `toFcm` does not exist.

- [ ] **Step 4: Implement**

- Rename the trait and update the `use` lines in all ten classes.
- In each class, move the title and body that `toApn()` builds today into `pushTitle()` / `pushBody()` (make `LunchPublished`'s existing private ones `protected`), and have `toApn()` build from them. Do not change any wording.
- `SupportNotification::pushData()` returns `['ticket_id' => (string) $this->ticket->id]` when `deepLinksToThread()`, else `[]`; its `toApn()` keeps sending `ticket_id` as today.
- Add `toFcm()` and the default `pushData()` to the trait.

- [ ] **Step 5: Run the tests**

Run: `composer test`
Expected: all PASS, including every existing APNs test (wording unchanged).

- [ ] **Step 6: Commit**

```bash
git add composer.json composer.lock config/firebase.php .env.example app/Notifications tests/Feature/Notifications/PushTextParityTest.php
git commit -m "feat(push): every push notification can build an FCM message"
```

### Task 3: Choose channels per platform, with the freshness rule

**Files:**
- Modify: `app/Notifications/Concerns/PushesToDevices.php`, the ten notification classes' `via()`
- Create: `app/Notifications/Channels/ResilientFcmChannel.php` (minimal here; Task 4 hardens it)
- Test: `tests/Feature/Api/PushNotificationTest.php`

**Interfaces:**
- Consumes: Task 1's `routeNotificationForApn/Fcm`, `hasFreshAndroidPush`; Task 2's trait.
- Produces:
  - `protected function withPush(object $notifiable, array $channels): array` — replaces `withApn`. Adds `ResilientApnChannel::class` when APNs is configured and the member has an iOS token; adds `ResilientFcmChannel::class` when `config('firebase.projects.app.credentials')` is set and the member has an Android token.
  - `protected function withPushOrMail(object $notifiable, array $channels): array` — replaces `withApnOrMail`. Adds the same push channels, then adds `'mail'` unless the member has an iOS push channel **or** (an FCM channel **and** `hasFreshAndroidPush()`).
  - `App\Notifications\Channels\ResilientFcmChannel::send(mixed $notifiable, Notification $notification): mixed`.

- [ ] **Step 1: Write the failing tests**

Helpers for the tests: `configureApn()` as the existing tests do; `config(['firebase.projects.app.credentials' => '/tmp/fake.json'])` to mark FCM configured. Use `LunchVoteNudge` (routine, push-or-mail) and `BillReminder` (money, push-and-mail), as the existing tests at lines 98–120 do. Assert on `$notification->via($member)`.

```php
test_android_member_with_a_fresh_token_gets_fcm_instead_of_email
    // android token confirmed now → via() contains ResilientFcmChannel, does not contain 'mail'
test_android_member_with_a_stale_token_gets_both_push_and_email
    // confirmed 15 days ago → contains ResilientFcmChannel AND 'mail'
test_android_member_with_an_unconfirmed_token_gets_both_push_and_email
    // confirmed_at null → contains ResilientFcmChannel AND 'mail'
test_member_with_iphone_and_android_gets_both_pushes_and_no_email
    // ios token + fresh android token → contains both Resilient channels, no 'mail'
test_member_with_iphone_and_stale_android_still_gets_no_email
    // ios token + stale android token → both push channels, no 'mail'
test_no_fcm_channel_when_firebase_is_unconfigured
    // credentials null + android token → no ResilientFcmChannel, contains 'mail'
test_an_android_token_never_goes_to_apns
    // apn configured, only an android token → no ResilientApnChannel
test_money_notices_email_android_members_who_have_push
    // BillReminder, fresh android token → contains ResilientFcmChannel AND 'mail'
```

Write each as a full test method with those assertions.

- [ ] **Step 2: Run and confirm they fail**

Run: `php artisan test tests/Feature/Api/PushNotificationTest.php`
Expected: the eight new tests FAIL.

- [ ] **Step 3: Implement**

Replace the two trait methods and `canPush()` as specified in Interfaces; update every `via()` call site (`withApn` → `withPush`, `withApnOrMail` → `withPushOrMail`). Update the trait's docblocks: the "push in place of email" comment must now mention the 14-day rule and why (a phone can accept a push silently). `ResilientFcmChannel::send` for now mirrors `ResilientApnChannel`: resolve `NotificationChannels\Fcm\FcmChannel` inside a `try`, send, `report()` and return null on any `Throwable`.

- [ ] **Step 4: Run all tests**

Run: `composer test && vendor/bin/pint --test`
Expected: all PASS. The existing tests at `PushNotificationTest` lines 70–135 must pass unchanged apart from renamed method references.

- [ ] **Step 5: Commit**

```bash
git add app/Notifications tests/Feature/Api/PushNotificationTest.php
git commit -m "feat(push): pick APNs and FCM per platform; stale Android tokens do not replace email"
```

### Task 4: FCM failures stay quiet, dead tokens are pruned, outages stop early

**Files:**
- Modify: `app/Notifications/Channels/ResilientFcmChannel.php`, `app/Providers/AppServiceProvider.php:133-138`
- Test: `tests/Feature/Api/ResilientFcmTest.php` (create; model it on `tests/Feature/Api/ResilientPushTest.php`)

**Interfaces:**
- Consumes: `NotificationChannels\Fcm\FcmChannel` dispatches `NotificationFailed` with `$e->channel === FcmChannel::class` and `$e->data['report']`, a `Kreait\Firebase\Messaging\SendReport` (`target()->value()` is the token; `messageWasSentToUnknownToken()`, `messageTargetWasInvalid()`, `messageWasInvalid()`, `error()`).
- Produces:
  - `ResilientFcmChannel::send()` returns null without calling FCM once the transport is marked down for this PHP process.
  - `ResilientFcmChannel::markTransportDown(): void`, `ResilientFcmChannel::transportIsDown(): bool`, `ResilientFcmChannel::resetTransport(): void` (static; the last is for tests).

A "run" is one PHP process: one web request including its deferred fan-out, or one scheduled command. Static state resets between php-fpm requests, which is exactly the scope wanted.

- [ ] **Step 1: Write the failing tests**

Bind a fake `Kreait\Firebase\Contract\Messaging` in the container (a Mockery mock is enough) so nothing reaches the network. Call `ResilientFcmChannel::resetTransport()` in `tests/TestCase.php`'s `setUp()` (not only in this class), so the flag cannot leak from one test into another.

```php
test_an_fcm_failure_is_reported_while_bell_and_email_still_go_out
    // Messaging::sendMulticast throws RuntimeException; $member->notify(new BillReminder(...))
    // → no exception; database notification exists; mail sent (Mail/Notification fake as ResilientPushTest does); exception reported

test_an_unknown_token_is_deleted_so_the_member_falls_back_to_email
    // dispatch NotificationFailed(member, notification, FcmChannel::class, ['report' => SendReport for token 'fcm-1' where messageWasSentToUnknownToken() is true])
    // → DeviceToken 'fcm-1' is gone; another member's token is untouched

test_an_invalid_target_token_is_deleted
    // same with messageTargetWasInvalid() true

test_a_transient_fcm_error_keeps_the_token
    // SendReport failure that is none of unknown-token / invalid-target / invalid-message → token still exists

test_after_a_transport_failure_fcm_is_not_called_again_in_the_same_run
    // sendMulticast throws on first call; notify three members
    // → sendMulticast called exactly once; ResilientFcmChannel::transportIsDown() is true; all three have the database notification

test_a_transient_report_failure_also_marks_the_transport_down
    // NotificationFailed with a non-dead, non-invalid-message report → transportIsDown() true

test_a_dead_token_does_not_mark_the_transport_down
    // unknown-token report → transportIsDown() false
```

Build `SendReport` instances with its static constructors (`SendReport::failure($target, $throwable)`); read `vendor/kreait/firebase-php/src/Firebase/Messaging/SendReport.php` to see which exception types make `messageWasSentToUnknownToken()` and `messageTargetWasInvalid()` true (expected: `Kreait\Firebase\Exception\Messaging\NotFound` and `InvalidMessage`-family; use what the installed version checks).

- [ ] **Step 2: Run and confirm they fail**

Run: `php artisan test tests/Feature/Api/ResilientFcmTest.php`
Expected: FAIL.

- [ ] **Step 3: Implement**

- `ResilientFcmChannel`: add the three static methods; `send()` returns null immediately when the transport is down; a `Throwable` from the real channel is reported and marks the transport down.
- `AppServiceProvider`: beside the existing APNs listener, listen for `NotificationFailed` where `$e->channel === FcmChannel::class` and `$e->data['report']` is a `SendReport`:
  - unknown token or invalid target → `DeviceToken::where('token', $report->target()->value())->delete();`
  - else, unless `messageWasInvalid()` → `ResilientFcmChannel::markTransportDown()` and `report($report->error())` when there is an error.
  Keep the comment explaining why dead tokens must go (the member would otherwise stay off email).

- [ ] **Step 4: Run all tests**

Run: `composer test && vendor/bin/pint --test`
Expected: all PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Notifications/Channels/ResilientFcmChannel.php app/Providers/AppServiceProvider.php tests/Feature/Api/ResilientFcmTest.php
git commit -m "feat(push): prune dead Android tokens and stop calling FCM after an outage"
```

### Task 5: Server setup documentation

**Files:**
- Modify: `docs/deployment-internal-server.md` (add a "Firebase push (Android)" section after the APNs section), `README.md` (one line under the Member API / notifications description)

- [ ] **Step 1: Write the section.** It must cover, in order: creating the Firebase project and registering Android app `my.silentmode.pentana`; generating a service-account key (Project settings → Service accounts); copying the JSON to `/var/www/pentana/storage/app/private/firebase/` and making it readable by `www-data` with `setfacl` (the same method the runbook uses for the APNs `.p8`; `chgrp` does not work on this host); setting `FIREBASE_CREDENTIALS=<absolute path>` in the server `.env` and running `php artisan config:clear`; that with the key unset FCM is off and nothing else changes; the three env keys and their defaults; how to diagnose (FCM failures appear in `laravel.log` via `report()`; a dead token is deleted on first failure; an Android token unconfirmed for 14 days gets email as well).
- [ ] **Step 2: Commit and open the PR**

```bash
git add docs/deployment-internal-server.md README.md
git commit -m "docs: Firebase push setup for the internal server"
```

Open one PR for Tasks 1–5 against `main`. Do not merge; the owner merges. State in the PR body that it is inert until `FIREBASE_CREDENTIALS` is set.

---

## Part B — Mobile (`pentana-mobile`, worktree from `origin/main`)

### Task 6: Shared rules — when to register, and reading a push

**Files:**
- Create: `shared/src/commonMain/kotlin/my/silentmode/pentana/shared/presentation/PushRegistration.kt`
- Modify: `shared/src/commonMain/kotlin/my/silentmode/pentana/shared/DeviceTokensRepository.kt`
- Test: `shared/src/commonTest/kotlin/my/silentmode/pentana/shared/PushRegistrationTest.kt`, `shared/src/commonTest/kotlin/my/silentmode/pentana/shared/DeviceTokensRepositoryTest.kt` (create both)

**Interfaces:**
- Produces (package `my.silentmode.pentana.shared.presentation`):

```kotlin
enum class PushAction { Register, Unregister, None }

/** What to do with this phone's push token right now. Sign-out is handled by the caller. */
fun pushAction(signedIn: Boolean, notificationsAllowed: Boolean, token: String?): PushAction

/** Re-confirm an unchanged token only this often; a changed token always registers. */
const val PUSH_RECONFIRM_AFTER_MILLIS: Long = 12 * 60 * 60 * 1000L

fun shouldRegisterNow(token: String, lastRegisteredToken: String?, lastRegisteredAtMillis: Long?, nowMillis: Long): Boolean

/** The support ticket a push points at, from its data map; null for every other push. */
fun supportTicketId(data: Map<String, String>): Long?
```

- [ ] **Step 1: Write the failing tests**

```kotlin
// PushRegistrationTest
@Test fun registersWhenSignedInAndAllowed() = assertEquals(PushAction.Register, pushAction(true, true, "t"))
@Test fun unregistersWhenNotificationsAreOff() = assertEquals(PushAction.Unregister, pushAction(true, false, "t"))
@Test fun doesNothingWithoutAToken() = assertEquals(PushAction.None, pushAction(true, true, null))
@Test fun doesNothingWhenSignedOut() {
    assertEquals(PushAction.None, pushAction(false, true, "t"))
    assertEquals(PushAction.None, pushAction(false, false, "t"))
}

@Test fun aNewTokenRegistersImmediately() = assertTrue(shouldRegisterNow("b", "a", 1_000L, 2_000L))
@Test fun aFirstTokenRegisters() = assertTrue(shouldRegisterNow("a", null, null, 0L))
@Test fun anUnchangedTokenWaitsTwelveHours() {
    val t0 = 1_000_000L
    assertFalse(shouldRegisterNow("a", "a", t0, t0 + PUSH_RECONFIRM_AFTER_MILLIS - 1))
    assertTrue(shouldRegisterNow("a", "a", t0, t0 + PUSH_RECONFIRM_AFTER_MILLIS))
}

@Test fun readsTheTicketId() = assertEquals(42L, supportTicketId(mapOf("ticket_id" to " 42 ")))
@Test fun ignoresPushesWithoutATicket() = assertNull(supportTicketId(mapOf("other" to "1")))
@Test fun ignoresANonNumericTicket() {
    assertNull(supportTicketId(mapOf("ticket_id" to "true")))
    assertNull(supportTicketId(mapOf("ticket_id" to "")))
}
```

`DeviceTokensRepositoryTest` (MockEngine, set up like `PentanaApiTest`):

```kotlin
@Test fun unregisterEncodesTheTokenInThePath() = runTest {
    // engine records the request; repo.unregister("abc:DEF_-123")
    assertEquals(HttpMethod.Delete, recorded.method)
    assertTrue(recorded.url.encodedPath.endsWith("/device-tokens/abc%3ADEF_-123"))
}
@Test fun registerSendsThePlatform() = runTest {
    // repo.register("tok", platform = "android") → body JSON has token "tok" and platform "android"
}
```

- [ ] **Step 2: Run and confirm they fail**

Run: `./gradlew :shared:allTests`
Expected: FAIL (unresolved references; unencoded path).

- [ ] **Step 3: Implement** the four functions, and in `DeviceTokensRepository.unregister` encode the token with Ktor's `encodeURLPathPart()`. Update the class comment: it now serves APNs and FCM tokens.

- [ ] **Step 4: Run the tests**

Run: `./gradlew :shared:allTests`
Expected: PASS. (APNs hex tokens contain nothing that encoding changes, so iOS is unaffected.)

- [ ] **Step 5: Commit**

```bash
git add shared
git commit -m "feat(shared): push registration rule, ticket id from a push, encoded unregister path"
```

### Task 7: Firebase in the Android build, switched off without config

**Files:**
- Modify: `gradle/libs.versions.toml`, `androidApp/build.gradle.kts`, `androidApp/src/main/AndroidManifest.xml`, `androidApp/src/main/kotlin/my/silentmode/pentana/App.kt`, `README.md` (Android section)
- Create: `androidApp/src/main/kotlin/my/silentmode/pentana/core/push/PushConfig.kt`, `androidApp/src/main/res/drawable/ic_stat_pentana.xml`
- Test: `androidApp/src/test/kotlin/my/silentmode/pentana/core/push/PushConfigTest.kt`

**Interfaces:**
- Produces:

```kotlin
data class FirebaseValues(val projectId: String, val applicationId: String, val apiKey: String, val senderId: String)

/** Null when any value is blank: the build has no Firebase config and push stays off. */
fun firebaseValuesOrNull(projectId: String, applicationId: String, apiKey: String, senderId: String): FirebaseValues?

const val NOTICES_CHANNEL_ID = "notices"

object Push {
    /** True once Firebase has been initialised in this process. */
    var enabled: Boolean
        private set
    fun init(app: Application)   // initialises Firebase from BuildConfig when configured; creates the channel
}
```

- `BuildConfig.FIREBASE_PROJECT_ID`, `FIREBASE_APP_ID`, `FIREBASE_API_KEY`, `FIREBASE_SENDER_ID` (Strings, `""` when the Gradle property is absent), from Gradle properties `pentanaFirebaseProjectId`, `pentanaFirebaseAppId`, `pentanaFirebaseApiKey`, `pentanaFirebaseSenderId`.

- [ ] **Step 1: Write the failing test**

```kotlin
@Test fun allFourValuesGiveAConfig() =
    assertEquals(FirebaseValues("p", "1:2:android:3", "k", "2"), firebaseValuesOrNull("p", "1:2:android:3", "k", "2"))

@Test fun anyBlankValueMeansNoPush() {
    assertNull(firebaseValuesOrNull("", "a", "k", "s"))
    assertNull(firebaseValuesOrNull("p", " ", "k", "s"))
    assertNull(firebaseValuesOrNull("p", "a", "", "s"))
    assertNull(firebaseValuesOrNull("p", "a", "k", ""))
}
```

- [ ] **Step 2: Run and confirm it fails**

Run: `./gradlew :androidApp:testDebugUnitTest --tests '*PushConfigTest'`
Expected: FAIL (unresolved reference).

- [ ] **Step 3: Implement**

- Version catalog: add the current stable Firebase BoM (`com.google.firebase:firebase-bom`), `com.google.firebase:firebase-messaging` (versionless, via the BoM) and `org.jetbrains.kotlinx:kotlinx-coroutines-play-services` at the catalog's existing `coroutines` version. **Do not add the `com.google.gms.google-services` plugin and do not add `google-services.json`.**
- `build.gradle.kts`: the four `buildConfigField`s in `defaultConfig`, read with `providers.gradleProperty(...).getOrElse("")`, with a comment matching the keystore one (values live in `~/.gradle/gradle.properties`; absent means push is off).
- Manifest: `<uses-permission android:name="android.permission.POST_NOTIFICATIONS" />`; `android:launchMode="singleTop"` on `MainActivity`; two `<meta-data>` entries inside `<application>`: `com.google.firebase.messaging.default_notification_channel_id` = `notices` and `com.google.firebase.messaging.default_notification_icon` = `@drawable/ic_stat_pentana`. (The service entry comes in Task 8.)
- `ic_stat_pentana.xml`: a 24dp single-colour (white) vector of the PENTANA mark for the status bar. Reference art: `docs/banners/pentana-mark.png` in `pentana-system`. A simplified silhouette is fine; it must read at 24dp.
- `Push.init`: when `firebaseValuesOrNull(BuildConfig…)` is non-null, call `FirebaseApp.initializeApp(app, FirebaseOptions.Builder().setProjectId(…).setApplicationId(…).setApiKey(…).setGcmSenderId(…).build())` inside a `try` (a phone without Google Play services must not crash) and set `enabled = true` on success. Always create the notification channel `notices` named `PENTANA notices` with `IMPORTANCE_DEFAULT`.
- `App.onCreate`: call `Push.init(this)` before building `AppContainer`.
- README: replace the "Deferred … FCM push" sentence with a short "Push" paragraph naming the four Gradle properties and stating that a build without them has push off.

- [ ] **Step 4: Run the checks**

Run: `./gradlew :androidApp:testDebugUnitTest :androidApp:assembleDebug`
Expected: PASS and a debug APK, with no Firebase properties set. Install it on an emulator and confirm it starts and signs in exactly as before.

- [ ] **Step 5: Commit**

```bash
git add gradle/libs.versions.toml androidApp README.md
git commit -m "feat(android): Firebase messaging from Gradle properties, off when unset"
```

### Task 8: Keep the token registered while notifications are allowed

**Files:**
- Create: `androidApp/src/main/kotlin/my/silentmode/pentana/core/push/PushRegistrar.kt`, `…/core/push/PentanaMessagingService.kt`
- Modify: `androidApp/src/main/AndroidManifest.xml`, `…/core/AppContainer.kt`, `…/ui/session/SessionViewModel.kt`, `…/PentanaApp.kt`
- Test: `androidApp/src/test/kotlin/my/silentmode/pentana/core/push/PushRegistrarTest.kt`

**Interfaces:**
- Consumes: Task 6's `pushAction`, `shouldRegisterNow`; Task 7's `Push.enabled`, `NOTICES_CHANNEL_ID`; shared `DeviceTokensRepository.register(token, platform)` / `unregister(token)`; `SessionManager.state`.
- Produces:

```kotlin
/** The Android facts the registrar needs, so tests can fake them. */
interface PushEnvironment {
    val enabled: Boolean                      // Push.enabled
    fun notificationsAllowed(): Boolean       // app-level on AND the "notices" channel not blocked
    suspend fun currentToken(): String?       // FirebaseMessaging token, null on any failure
    fun nowMillis(): Long
}

class PushRegistrar(
    private val env: PushEnvironment,
    private val deviceTokens: DeviceTokensRepository,
    private val signedIn: () -> Boolean,
) {
    /** Bring the server in line with this phone. Safe to call often; never throws. */
    suspend fun sync()
    /** Called before the session token is dropped. Never throws. */
    suspend fun unregisterForSignOut()
}
```

- `AppContainer.pushRegistrar: PushRegistrar`, `AppContainer.deviceTokens: DeviceTokensRepository`.

- [ ] **Step 1: Write the failing tests**

Use a fake `PushEnvironment` and a `DeviceTokensRepository` over a Ktor `MockEngine` that records calls (add `ktor-client-mock` as a `testImplementation` of `androidApp`).

```kotlin
syncRegistersTheTokenAsAndroid            // enabled, allowed, signed in, token "t" → one POST with platform "android"
syncDoesNothingWhenPushIsOff              // enabled = false → no calls
syncDoesNothingWhenSignedOut              // signedIn = false → no calls
syncUnregistersWhenNotificationsAreOff    // allowed = false → one DELETE for "t"
syncDoesNotRepeatWithinTwelveHours        // sync twice, clock +1h → one POST
syncRepeatsAfterTwelveHours               // clock +12h → two POSTs
syncRegistersAChangedTokenImmediately     // token "t" then "u", clock +1min → POST t, POST u
turningNotificationsBackOnRegistersAgain  // allowed → off → allowed within an hour → POST, DELETE, POST
aFailedRegisterIsRetriedOnTheNextSync     // first POST returns 500 → next sync (clock +1min) POSTs again
signOutUnregistersTheLastRegisteredToken  // after a register, unregisterForSignOut() → DELETE for "t"
signOutWithNothingRegisteredDoesNothing
networkErrorsNeverThrow                   // engine throws IOException → sync() and unregisterForSignOut() return normally
```

Write each as a full test with those assertions.

- [ ] **Step 2: Run and confirm they fail**

Run: `./gradlew :androidApp:testDebugUnitTest --tests '*PushRegistrarTest'`
Expected: FAIL.

- [ ] **Step 3: Implement**

- `PushRegistrar` holds `lastRegisteredToken` and `lastRegisteredAtMillis` in memory only (a new process simply registers again). It records them only after a successful register and clears them after an unregister.
- The real `PushEnvironment` (same file or beside it): `notificationsAllowed()` = `NotificationManagerCompat.areNotificationsEnabled()` and the `notices` channel's importance is not `IMPORTANCE_NONE`; `currentToken()` = `FirebaseMessaging.getInstance().token.await()` inside `try`, null on failure.
- `PentanaMessagingService : FirebaseMessagingService`: `onNewToken` launches `pushRegistrar.sync()` on an app-scoped coroutine. Register it in the manifest with the `com.google.firebase.MESSAGING_EVENT` intent filter, `android:exported="false"`. (`onMessageReceived` comes in Task 9.)
- `SessionViewModel.logout()`: call `pushRegistrar.unregisterForSignOut()` before `sessionManager.logout()`.
- `PentanaApp.kt` → `MainScaffold`:
  - `LaunchedEffect(user.id)`: only when `Push.enabled`; on Android 13+, if `POST_NOTIFICATIONS` is not granted, launch the permission request (`rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission())`); call `pushRegistrar.sync()` when the result arrives, or straight away when no prompt is needed. This runs for every sign-in route, including a future passkey sign-in. Never prompt on the login screen.
  - `LifecycleEventEffect(Lifecycle.Event.ON_RESUME) { scope.launch { pushRegistrar.sync() } }` so turning notifications off in system settings is noticed, and the server's 14-day confirmation stays current.

- [ ] **Step 4: Run the checks**

Run: `./gradlew :shared:allTests :androidApp:testDebugUnitTest :androidApp:assembleDebug`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add androidApp
git commit -m "feat(android): keep the FCM token registered while notifications are allowed"
```

### Task 9: Show a push, and open the support thread from one

**Files:**
- Create: `androidApp/src/main/kotlin/my/silentmode/pentana/core/push/PendingPush.kt`
- Modify: `…/core/push/PentanaMessagingService.kt`, `…/MainActivity.kt`, `…/PentanaApp.kt`, `…/core/AppContainer.kt`, `…/ui/session/SessionViewModel.kt`
- Test: `androidApp/src/test/kotlin/my/silentmode/pentana/core/push/PendingPushTest.kt`

**Interfaces:**
- Consumes: Task 6's `supportTicketId(data)`.
- Produces:

```kotlin
/** A support ticket from a tapped push, held until the main screen can open it. */
class PendingPush {
    val ticketId: StateFlow<Long?>
    fun onPushOpened(data: Map<String, String>)   // sets ticketId when the push carries one
    /** The ticket to open now, or null. Always clears what was pending. */
    fun consume(signedIn: Boolean, isAdmin: Boolean): Long?
    fun clear()                                    // on sign-out
}
```

- `AppContainer.pendingPush: PendingPush`.

- [ ] **Step 1: Write the failing tests**

```kotlin
aSupportPushIsHeldUntilConsumed      // onPushOpened(mapOf("ticket_id" to "7")) → consume(true, false) == 7L, then ticketId.value == null
anotherPushHoldsNothing              // onPushOpened(emptyMap()) → ticketId.value == null
anAdminNeverOpensAMemberThread       // consume(signedIn = true, isAdmin = true) == null and clears
aSignedOutTapIsDroppedOnSignIn       // onPushOpened(ticket 7); clear(); consume(true, false) == null
aTapWhileSignedOutIsNotConsumedEarly // onPushOpened(ticket 7); consume(signedIn = false, isAdmin = false) == null and clears
```

(The last two encode the iOS rule: a pending ticket must not leak into a later session.)

- [ ] **Step 2: Run and confirm they fail**

Run: `./gradlew :androidApp:testDebugUnitTest --tests '*PendingPushTest'`
Expected: FAIL.

- [ ] **Step 3: Implement**

- `PendingPush` as specified.
- `PentanaMessagingService.onMessageReceived` (called when the app is in the foreground; in the background Android shows the push itself from its `notification` block): build a notification on channel `notices` with small icon `ic_stat_pentana`, the message's title and body, `setAutoCancel(true)`, and a `PendingIntent` (`FLAG_IMMUTABLE | FLAG_UPDATE_CURRENT`) for `MainActivity` carrying every `message.data` entry as a string extra. Post it only if notifications are allowed. Then call `sessionManager.refreshBadge()`.
- `MainActivity`: in `onCreate` and `onNewIntent`, collect the intent's string extras into a map and call `pendingPush.onPushOpened(map)`. (A background push tapped from the tray starts the launcher activity with the data keys as extras, so both paths arrive here.)
- `MainScaffold`: collect `pendingPush.ticketId`; when non-null call `consume(signedIn = true, isAdmin = user.isAdmin)` and, for a non-null result, set `supportThreadOnly = true; supportTicket = id; supportOpen = true` (the same state `onOpenSupport` sets from Home). Also refresh the bell badge on `ON_RESUME`.
- `SessionViewModel.logout()`: also call `pendingPush.clear()`.

- [ ] **Step 4: Run the checks**

Run: `./gradlew :androidApp:testDebugUnitTest :androidApp:assembleDebug`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add androidApp
git commit -m "feat(android): show pushes and open the support thread from a support push"
```

### Task 10: Battery tip on phones that stop background apps

**Files:**
- Create: `androidApp/src/main/kotlin/my/silentmode/pentana/core/push/BatteryTip.kt`, `…/feature/profile/BatteryTipDialog.kt`
- Modify: `…/PentanaApp.kt`, `…/feature/profile/ProfileSheet.kt`
- Test: `androidApp/src/test/kotlin/my/silentmode/pentana/core/push/BatteryTipTest.kt`

**Interfaces:**
- Produces:

```kotlin
/** Brands whose battery managers stop a swiped-away sideloaded app. */
fun needsBatteryTip(manufacturer: String): Boolean   // xiaomi, redmi, poco, oppo, vivo, realme; case-insensitive, trimmed

/** Show the tip automatically only once, and only when it can help. */
fun shouldShowBatteryTip(manufacturer: String, pushEnabled: Boolean, notificationsAllowed: Boolean, alreadyShown: Boolean): Boolean
```

- [ ] **Step 1: Write the failing tests**

```kotlin
@Test fun flagsTheBrandsThatStopBackgroundApps() {
    listOf("Xiaomi", "REDMI", "poco", "OPPO", "vivo", " realme ").forEach { assertTrue(needsBatteryTip(it), it) }
}
@Test fun leavesOtherBrandsAlone() {
    listOf("samsung", "Google", "", "HUAWEI").forEach { assertFalse(needsBatteryTip(it), it) }
}
@Test fun showsOnceWhenPushIsWorking() = assertTrue(shouldShowBatteryTip("Xiaomi", true, true, alreadyShown = false))
@Test fun neverShowsTwiceByItself() = assertFalse(shouldShowBatteryTip("Xiaomi", true, true, alreadyShown = true))
@Test fun doesNotShowWhenNotificationsAreOff() = assertFalse(shouldShowBatteryTip("Xiaomi", true, false, false))
@Test fun doesNotShowWithoutPush() = assertFalse(shouldShowBatteryTip("Xiaomi", false, true, false))
@Test fun doesNotShowOnOtherBrands() = assertFalse(shouldShowBatteryTip("samsung", true, true, false))
```

- [ ] **Step 2: Run and confirm they fail**

Run: `./gradlew :androidApp:testDebugUnitTest --tests '*BatteryTipTest'`
Expected: FAIL.

- [ ] **Step 3: Implement**

- The two functions.
- `BatteryTipDialog(onDismiss)`: an `AlertDialog` with this copy —
  - Title: `Keep notices arriving`
  - Text: `This phone can stop PENTANA when it is closed, so lunch and activity notices may arrive late or not at all. In settings, allow PENTANA to run in the background: set Battery to "No restrictions" and turn on Autostart if your phone has it.`
  - Confirm: `Open settings` → `Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.fromParts("package", packageName, null))`, then dismiss.
  - Dismiss: `Not now`.
  It requests no permission.
- "Already shown" is one boolean in a plain `SharedPreferences` file named `push` under key `battery_tip_shown`; set it when the dialog is first displayed, whichever button is pressed.
- `MainScaffold`: after the permission step of Task 8 settles, show the dialog when `shouldShowBatteryTip(Build.MANUFACTURER, Push.enabled, notificationsAllowed, alreadyShown)`.
- `ProfileSheet`: when `needsBatteryTip(Build.MANUFACTURER) && Push.enabled`, add a row `Notification help` above Sign out that opens the same dialog (regardless of "already shown").

- [ ] **Step 4: Run the checks**

Run: `./gradlew :androidApp:testDebugUnitTest :androidApp:assembleDebug`
Expected: PASS.

- [ ] **Step 5: Commit and open the PR**

```bash
git add androidApp
git commit -m "feat(android): one-time battery tip on phones that stop background apps"
```

Open one PR for Tasks 6–10 against `pentana-mobile` `main`. Do not merge.

### Task 11: End-to-end check on a phone, then release

This task needs three things from the owner and must not start without them: (a) the Firebase project exists; (b) the service-account JSON is on the production server with `FIREBASE_CREDENTIALS` set, and the server PR is merged; (c) the four `pentanaFirebase*` values are in `~/.gradle/gradle.properties`. It writes to production (a device-token row for the tester's account, and test notifications to that account), so **get the owner's go-ahead immediately before starting**, and use the owner's own account only.

- [ ] **Step 1: Build a release-signed APK and install it** on a real Android phone (or an emulator image that includes Google Play). `./gradlew :androidApp:assembleRelease`.
- [ ] **Step 2: Sign in; allow notifications.** Confirm on the server that an `android` row exists for the account with `confirmed_at` set (read-only query).
- [ ] **Step 3: Background delivery.** Close the app. From the admin panel, perform one real action that notifies only this account (reply to a support ticket the account opened). Expected: a push appears with the PENTANA status icon, the same text an iPhone shows; tapping it opens that support thread.
- [ ] **Step 4: Foreground delivery.** With the app open, reply again. Expected: a notification appears and the bell count rises.
- [ ] **Step 5: Fallback.** Turn notifications off for PENTANA in system settings, open the app, and confirm the `android` row is gone. Turn them on, open the app, and confirm it returns.
- [ ] **Step 6: Sign out.** Confirm the row is gone.
- [ ] **Step 7: A build without Firebase values** (temporarily comment them out in `gradle.properties`): the app installs, signs in, never asks for notification permission, does not crash, and no `android` row appears. Restore the values.
- [ ] **Step 8: Record what was observed** in the mobile PR description, including anything that did not behave as expected. Do not describe a step as passing unless it was seen.
- [ ] **Step 9: Release.** After the owner merges the mobile PR, bump the version following the pattern of commit `9bb0bfe` ("chore: version 1.8 for iOS (build 8) and Android (code 9)") to 1.9 (iOS build 9, Android code 10) on a `chore/release-1.9` branch and open its PR. Publishing the APK through the admin Android-release screen is the owner's step.
