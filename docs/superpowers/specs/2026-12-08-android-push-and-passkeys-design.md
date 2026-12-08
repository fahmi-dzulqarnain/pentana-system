# Android push notifications and passkeys — design

Date: 2026-12-08 · Status: draft for approval
Repos: `pentana-system` (Laravel) and `pentana-mobile` (KMP; Android app in `androidApp/`)

## Intent

Android members should get what iPhone members already have: notices that arrive as a push
notification, and sign-in with a passkey.

Push is the part that matters most. Routine notices (lunch published, lunch nudges, activity
notices) are sent "push instead of email" to members who have a working push token, because the
club has about 109 members and a 100-a-day email budget. Today only iPhones can hold a token, so
every Android member still costs an email for every routine notice, and gets it later than an
iPhone member does.

Passkeys are parity: the Android login screen only offers email and password.

## Goals

1. An Android member who allows notifications gets every push an iPhone member gets, with the same
   title and body, in their account's language.
2. That member stops receiving the routine-notice emails, exactly as an iPhone member with push does.
3. A member whose push stops working (app removed, notifications turned off, token expired, app
   not opened for 14 days) falls back to email without anyone intervening.
4. Tapping a support push opens that support thread (as on iOS). Any other push opens the app.
5. An Android member can sign in with a passkey, create one on the phone from Profile, and see and
   remove their passkeys there (as on iOS).

## Non-goals

- Deep links from non-support pushes or from rows in the notification list. Separate project.
- Sending a notification "type" from the API, or fixing the keyword-guessed icons.
- Translating the Android app. Push text is already translated by the server; the app's own
  screens stay English for now.
- Any change to iOS behaviour. The iOS app is touched only where shared Kotlin changes.
- Push for phones without Google Play services (some Huawei). They keep getting email.
- An admin screen showing who has push.
- A queue worker. Pushes keep sending inline, like APNs today.

## Anti-goals

- A member ends up with neither push nor email for a routine notice because the server believes a
  dead Android token still works.
- A Firebase outage, bad credentials or slow DNS breaks publishing a lunch, or tells the admin the
  members were not notified. Push is the least important channel and must fail quietly.
- Firebase keys or config that the GitLab gitleaks scan would flag are committed to either repo.
- iPhone push or web passkeys regress.

## Constraints

- **No queue worker.** Notifications are delivered inline in the request or scheduled command.
  Publishing a lunch already makes one APNs call per iPhone member; this adds one FCM call per
  Android member. The server's DNS is known to be flaky (APNs has logged 10-second resolve
  timeouts), so the FCM call needs a short timeout.
- **Auto-deploy.** Anything merged to `pentana-system` main is tested on the server and deployed
  within minutes. Server changes must be safe to ship before the Android app that uses them, and
  must do nothing until Firebase credentials are present.
- **Tests run on SQLite, production is Postgres.** Schema changes here must be checked against
  Postgres; a throwaway local Postgres in Docker is enough, not production.
- **The Android app is a sideloaded APK**, not a Play Store app. Every release is signed with one
  fixed keystore that lives outside the repo. Members update through the in-app update prompt
  (`GET /api/v1/android/latest`).
- **Debug builds talk to a dev server over plain HTTP.** Passkeys need the live HTTPS domain and
  the release signature, so they can only be exercised with a release-signed build against
  production. This is the same limit the iOS app has.
- **PHP 8.4 in production.** `laravel-notification-channels/fcm` 6.x needs PHP ≥ 8.3 and resolves
  cleanly against the current lock file (checked with a dry run on 2026-12-08).
- New member-facing server strings go through `__()` with `lang/ms.json` and `lang/id.json`
  entries, or the deploy gate fails.
- `pentana-mobile` work is planned from `origin/main` and built in a worktree under
  `../pentana-mobile-worktrees`; the main checkout is usually on an older feature branch.

## Approaches

### Push

| Approach | What it is | Trade-off |
|---|---|---|
| **Firebase Cloud Messaging (chosen)** | The server sends through Google's FCM; the app holds an FCM token. | Needs a free Firebase project under a Google account, and notice text passes through Google (as it passes through Apple today). No push on phones without Google services. |
| Background checking | The app wakes every 15+ minutes, asks the server for new notifications and raises a local one. | No Google account, but notices are late or dropped under battery saving, and the server cannot know who "has push", so it cannot skip the email. Does not relieve the email budget. |
| Self-hosted push (ntfy / UnifiedPush) | Our own push server. | Members must install a second app. |

The owner chose Firebase on 2026-12-08: it is the only option that meets goal 2.

### Passkeys

| Approach | What it is | Trade-off |
|---|---|---|
| **Android Credential Manager (chosen, my call)** | The native passkey sheet, using the existing JSON passkey endpoints. Mirrors iOS. | Needs the keystore's fingerprint published on the website, and the server must accept the Android app as a caller. Only testable with a release build against production. |
| Sign in through the website in a browser tab | Open the web login, sign in with a passkey there, hand a token back to the app. | New server flow for the token hand-back, and a web page in the middle of a native app. More to build and worse to use. |

The owner did not weigh in on the passkey mechanics; Credential Manager is the builder-side
choice because the server endpoints and the shared Kotlin `PasskeyRepository` already exist for it.

## Design

Two independent pieces. **Push is built and released first** (my call: it is the piece with a
measurable payoff). Passkeys follow and may ship in the same app version or the next.

### Part 1 — Push

#### Server (`pentana-system`)

How it works today: `device_tokens` has `user_id`, `token` (unique, 255) and `platform` (default
`ios`). `User::routeNotificationForApn()` returns every token regardless of platform. The trait
`App\Notifications\Concerns\PushesViaApn` gives notifications `withApn()` (push in addition) and
`withApnOrMail()` (push instead of email). `ResilientApnChannel` swallows and reports send
failures. `AppServiceProvider` deletes a token when APNs reports it dead.

Changes:

1. **Split tokens by platform.** APNs gets only `platform = ios` tokens; FCM gets only
   `platform = android` tokens. `POST /api/v1/device-tokens` accepts `platform` of `ios` or
   `android` only (still defaulting to `ios` when absent, so old iOS builds keep working).
2. **Add an FCM channel** using `laravel-notification-channels/fcm`, wrapped the same way as APNs
   so that any failure (including while building the client from credentials) is reported and
   swallowed. Set a short connect and request timeout. php-fpm ends a request at 30 seconds,
   including the fan-out that runs after the response, so a short timeout per call is not enough
   during an outage: after the first transport failure in a run, stop calling FCM for the rest of
   that run (my call). Members skipped this way get the bell only, under "known and accepted" below.
3. **Choose channels per platform.** The push trait becomes platform-neutral (rename is the
   builder's call). "Push in addition" adds the APNs channel if the member has an iOS token and
   APNs is configured, and the FCM channel if they have an Android token and FCM is configured.
   "Push instead of email" sends email only when neither applies. A member with both an iPhone and
   an Android phone gets both pushes.
4. **Every notification that has `toApn()` gets `toFcm()`** with the same title and body. The
   ten notification classes are: `LunchPublished`, `LunchesPublished`, `LunchVoteNudge`,
   `LunchPickSetByAdmin`, `LunchPickRemoved`, `ActivityNotification`, `PaymentVerified`,
   `PaymentRejected`, `BillReminder`, `SupportNotification`. Share the title and body between the
   two methods so they cannot drift.
5. **Payload shape.** Send a message with both a `notification` block (title, body) and a `data`
   block. Android then shows it by itself when the app is in the background or closed, which is the
   most reliable path on phones with aggressive battery management. `SupportNotification` adds
   `ticket_id` to `data` under the same condition it adds it for APNs (`deepLinksToThread()`).
   FCM data values are strings.
6. **Prune dead Android tokens.** When FCM reports a token as unregistered or invalid, delete it,
   for the same reason as APNs: otherwise the member stays off email for good.
7. **Widen `device_tokens.token`** and its validation to 512 characters (my call). FCM tokens are
   usually around 160 characters but Google does not promise a length.
8. **Freshness check** (owner's decision, 2026-12-08). Google can accept a push that the phone
   never shows: phones that stop a swiped-away sideloaded app (Xiaomi, Oppo, Vivo, Realme), or a
   member who turned notifications off and has not opened the app since. The server would keep
   withholding email. So:
   - `device_tokens` gains a nullable "last confirmed" timestamp, set every time the app posts the
     token to `POST /api/v1/device-tokens`.
   - An Android token only counts as "has push" for the **push instead of email** rule if it was
     confirmed within the last 14 days (a config value). Otherwise the member is emailed.
   - A stale Android token is not deleted and is still sent the push as well (my call: it costs
     nothing and may still arrive). Opening the app confirms it again.
   - iOS tokens are not subject to this check; iOS behaviour is unchanged.
9. **Configuration.** The Firebase service-account JSON lives on the server outside the repo
   (alongside the APNs key under `storage/app/private`, readable by `www-data`), with its path in
   `.env`. With no path set, FCM is "not configured": no channel is ever added and tests and local
   dev are untouched. Document the env keys in `.env.example` and the setup in
   `docs/deployment-internal-server.md`.

Known and accepted: if a push fails for a transient reason (for example the server's DNS), the
member gets neither push nor email for that notice, only the in-app bell. iOS behaves this way
today and this design does not change it.

Also known and accepted: a member on a phone that stops background apps, who opens the app at
least every 14 days and ignores the battery tip, can still miss a push without getting the email.
The two guards above narrow this case; they do not close it.

#### Shared Kotlin (`pentana-mobile/shared`)

`DeviceTokensRepository.register(token, platform)` already takes a platform; Android passes
`"android"`. FCM tokens contain `:` characters and are sent in the URL path on unregister
(`DELETE /device-tokens/{token}`); confirm this round-trips, and encode the path segment if it
does not.

The rule "should this phone's token be registered right now?" (signed in, and notifications
allowed) is worth writing once in shared Kotlin with tests. Whether iOS adopts it is out of scope.

#### Android app (`pentana-mobile/androidApp`)

1. **Firebase without a committed config file** (my call). Do not use the `google-services`
   Gradle plugin or commit `google-services.json`: it contains an API key the gitleaks scan on the
   GitLab copy would flag. Instead read the four Firebase values (project ID, application ID, API
   key, sender ID) from `~/.gradle/gradle.properties` into `BuildConfig`, the same way the release
   keystore is supplied, and initialise Firebase by hand at startup. When the values are absent the
   app builds and runs with push switched off.
2. **Permission.** After sign-in, ask for the notification permission (a runtime prompt on
   Android 13+; granted by default below that). Never ask on the login screen.
3. **Token lifecycle**, matching iOS:
   - signed in and notifications allowed → register the current FCM token, and register it again
     each time the app comes to the foreground (this is what keeps the server's freshness check
     satisfied; how often to repeat within a day is the builder's call);
   - FCM issues a new token → register it;
   - notifications turned off in system settings, or the "PENTANA notices" channel blocked
     (checked whenever the app comes to the foreground) → unregister, so the member falls back to
     email;
   - sign-out → unregister before the session token is dropped.
4. **Showing a push.** One notification channel named "PENTANA notices", default importance. In
   the background the system shows the push. In the foreground the app shows it itself, and
   refreshes the bell's unread count either way. Needs a monochrome status-bar icon made from the
   PENTANA mark.
5. **Tapping a push.** With a `ticket_id` and a signed-in member who is not an admin, open that
   support thread; hold the pending ticket until the main screen exists so a cold start does not
   lose it, and drop it when the session ends. These are the same rules iOS follows
   (`PushRegistrar.pendingTicketId`). Any other push opens the app where it was.
6. **Phones without Google Play services.** No token is ever produced, nothing is registered, the
   member keeps getting email. No error is shown.
7. **Battery tip** (owner's decision, 2026-12-08). On brands known to stop background apps
   (Xiaomi/Redmi/Poco, Oppo, Vivo, Realme; the exact list is the builder's call), once
   notifications are allowed the app shows a one-time, dismissible note: these phones can stop
   PENTANA from receiving notices, with a button that opens the app's page in system settings. The
   same note stays reachable from Profile. It asks for no extra permission. This is the only
   protection for members who open the app regularly on such phones; the freshness check does not
   cover them.

#### What the owner sets up (cannot be done by the builder)

- A Firebase project under a Google account of their choosing, with an Android app registered for
  package `my.silentmode.pentana`.
- From it: the service-account JSON (for the server) and the four app values (for Gradle).
- Placing the JSON on the production server, and the `.env` entry.

### Part 2 — Passkeys

How it works today: the server exposes `POST /api/v1/passkeys/login/{options,verify}` (public) and
`…/register/{options,verify}`, `GET /passkeys`, `DELETE /passkeys/{id}` (signed in). The shared
`PasskeyRepository` wraps them and passes the WebAuthn options and credential across as JSON
strings. iOS drives the OS ceremony in `PasskeyManager.swift`. The server verifies the caller's
origin with the library's default check, which only accepts an `https://` origin on the site's
host.

#### Server

1. **Publish `public/.well-known/assetlinks.json`** naming package `my.silentmode.pentana` and the
   SHA-256 fingerprint of the release keystore, with the relations Credential Manager needs
   (`delegate_permission/common.get_login_creds` and `…/common.handle_all_urls`). The fingerprint
   is public information and is committed.
2. **Accept the Android app's origin.** A native Android app reports its origin as
   `android:apk-key-hash:<base64url SHA-256 of the signing certificate>`. Extend
   `App\Passkeys\LocalAwareCeremonyStepManagerFactoryAction` to call `setAllowedOrigins()` with the
   site's own `https://` origin plus that Android origin (webauthn-lib 5.3 matches such non-URL
   origins verbatim). The hash comes from config. Once allowed origins are set the default check is
   replaced and the current `localhost` exemption stops applying, so the list must carry the web
   origin and, in local dev, the local `http://` origin explicitly. Web and iOS passkey tests must
   still pass.
3. `registerVerify` defaults the passkey name to "iPhone" when none is sent. Android always sends
   a name; change the default to something neutral.

#### Android app

1. **Login screen:** a "Sign in with a passkey" button under the password form. It calls
   `loginOptions`, hands the JSON to Credential Manager, and posts the result to `loginVerify`.
2. **Profile sheet:** a "Passkeys" section listing each passkey (name, last used), a "Set up a
   passkey" action (named after the phone model), and remove with a confirmation dialog.
3. **Errors are shown, not swallowed.** Cancelling the system sheet is silent. "No passkey on this
   phone" tells the member to sign in with their password and set one up in Profile. Any other
   failure shows a plain message.
4. Uses `androidx.credentials` with the Play services bridge, so it works on Android 8+ (the
   app's minimum) wherever Google Password Manager or another passkey provider exists. Where none
   exists, the button reports that passkeys are not available on this phone.

#### What the owner provides

- The release keystore's SHA-256 fingerprint (`keytool -list -v` on the keystore). It is not
  secret, and can also be read from any published release APK.

## Rollout

1. Server push changes merge and auto-deploy. Inert until credentials exist.
2. Owner creates the Firebase project and installs the server credentials.
3. Android build with push is verified on a real phone or a Google Play emulator image, then
   published through the existing Android release flow as the next version.
4. Passkeys: server change and `assetlinks.json` deploy first; verify Google can fetch the file
   through Cloudflare; then a release-signed build is verified against production with the owner's
   own account before publishing.

Production data writes during verification (registering a test token, creating a passkey on the
owner's account) need the owner's go-ahead at the time; local dev shares the production database.

## How we will know it worked

- `device_tokens` gains `android` rows as members update.
- The count of routine-notice emails per lunch publish drops by about the number of Android members
  with push.
- No new exceptions from the FCM channel in `laravel.log` beyond transient network reports.

## Left to the builder

- Names: the renamed trait, the resilient FCM channel class, config keys, env key names.
- Exact timeout values, and how the FCM client is constructed and faked in tests.
- Which FCM error codes count as "dead token".
- The Android class layout (messaging service, registrar, where the pending ticket lives), and how
  much of the token rule is shared Kotlin.
- Wording of Android strings and error messages (English), following the existing screens.
- Whether passkeys ship in the same app version as push or the next.
- Splitting this into implementation plans. Suggested: one plan for push (server, then app), one
  for passkeys.
