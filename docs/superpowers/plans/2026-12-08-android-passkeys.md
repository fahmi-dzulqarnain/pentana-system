# Android Passkeys Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An Android member can sign in with a passkey, create one on the phone from Profile, and see and remove their passkeys there, as an iPhone member can.

**Architecture:** The server already exposes stateless JSON passkey endpoints and the shared Kotlin `PasskeyRepository` already wraps them; neither changes shape. The server learns to trust the Android app as a WebAuthn caller (a published `assetlinks.json` plus the app's `android:apk-key-hash:` origin in the allowed-origins list). The Android app drives the system passkey sheet with AndroidX Credential Manager.

**Tech Stack:** Laravel 12, `spatie/laravel-passkeys` 1.8 on `web-auth/webauthn-lib` 5.3, PHPUnit · Android: Jetpack Compose, `androidx.credentials:credentials` + `credentials-play-services-auth`.

**Spec:** `docs/superpowers/specs/2026-12-08-android-push-and-passkeys-design.md` (Part 2). Read it first.

## Global Constraints

- Two repos. Tasks 1–2 are in `pentana-system`; tasks 3–6 are in `pentana-mobile`.
- `pentana-mobile`: branch from `origin/main` in a worktree under `../pentana-mobile-worktrees/`.
- `pentana-system`: merging to `main` auto-deploys within minutes. Open PRs; the owner merges.
- Web passkeys and iOS passkeys must keep working. Task 2 changes the check they both go through.
- Passkeys cannot be exercised from a debug build: they need the live HTTPS domain and the release signature. Automated tests cover everything except the system ceremony; Task 6 covers that by hand.
- Local `.env` points at the production database. Only Task 6 writes to it (a passkey on the owner's own account), with the owner's go-ahead at the time.
- Relying party ID: `pentana.silentmode.net`. Android package: `my.silentmode.pentana`.
- The release keystore's SHA-256 fingerprint is public and is committed. Keystore passwords are never read or printed.
- Android app strings are English literals, matching the existing screens.
- Server checks: `composer test` and `vendor/bin/pint --test`. Mobile checks: `./gradlew :shared:allTests :androidApp:testDebugUnitTest :androidApp:assembleDebug`.
- Independent of the push plan (`2026-12-08-android-push.md`); if push has landed, a passkey sign-in already triggers its token sync because that hangs off the signed-in screen, not the password form.

## Review Focus

1. **Web passkey sign-in after Task 2 deploys** → still works. Production `APP_URL` must be exactly the origin the browser reports; if it is not, every web and iOS passkey breaks at once. (Task 2 tests pin the list; Task 2 Step 6 is a live check before anything else proceeds.)
2. **Member cancels the system passkey sheet** → nothing is shown, no error. (Task 3 test.)
3. **Phone with no passkey for PENTANA** → told to sign in with the password and set one up in Profile. (Task 3 test.)
4. **Phone with no passkey provider (no Google Play services, no screen lock)** → told passkeys are not available on this phone; password sign-in unaffected. (Task 3 test.)
5. **Removing a passkey fails on the network** → the passkey stays in the list and an error is shown; it is never dropped from the screen optimistically. (Task 5 test.)

---

## Part A — Server (`pentana-system`)

### Task 1: Publish the Android app's fingerprint

**Files:**
- Create: `public/.well-known/assetlinks.json`, `app/Passkeys/AndroidOrigin.php`
- Modify: `config/passkeys.php`
- Test: `tests/Feature/Onboarding/AndroidPasskeyTrustTest.php` (create)

**Interfaces:**
- Produces:
  - `config('passkeys.android_cert_sha256')` → the release certificate's SHA-256 as 32 colon-separated upper-case hex pairs, committed (no env), or `null`.
  - `App\Passkeys\AndroidOrigin::fromFingerprint(string $colonHex): string` → `android:apk-key-hash:` followed by the base64url (no padding) encoding of the 32 raw bytes.

- [ ] **Step 1: Get the fingerprint.** Ask the owner for the release keystore's SHA-256 fingerprint. If they prefer, derive it from a release-signed APK without touching passwords: in a `pentana-mobile` worktree run `./gradlew :androidApp:assembleRelease`, then `$ANDROID_HOME/build-tools/<version>/apksigner verify --print-certs androidApp/build/outputs/apk/release/androidApp-release.apk` and take the "Signer #1 certificate SHA-256 digest", formatted as colon-separated upper-case pairs. Do not use the debug keystore's fingerprint.

- [ ] **Step 2: Write the failing tests**

```php
public function test_a_fingerprint_becomes_the_android_origin(): void
{
    $fingerprint = '00:01:02:03:04:05:06:07:08:09:0A:0B:0C:0D:0E:0F:10:11:12:13:14:15:16:17:18:19:1A:1B:1C:1D:1E:1F';

    $this->assertSame(
        'android:apk-key-hash:AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8',
        AndroidOrigin::fromFingerprint($fingerprint),
    );
}

public function test_lower_case_fingerprints_give_the_same_origin(): void
{
    $this->assertSame(
        AndroidOrigin::fromFingerprint('00:01:02:03:04:05:06:07:08:09:0A:0B:0C:0D:0E:0F:10:11:12:13:14:15:16:17:18:19:1A:1B:1C:1D:1E:1F'),
        AndroidOrigin::fromFingerprint('00:01:02:03:04:05:06:07:08:09:0a:0b:0c:0d:0e:0f:10:11:12:13:14:15:16:17:18:19:1a:1b:1c:1d:1e:1f'),
    );
}

public function test_a_malformed_fingerprint_is_rejected(): void
{
    $this->expectException(\InvalidArgumentException::class);
    AndroidOrigin::fromFingerprint('00:01:02');
}

public function test_asset_links_names_the_app_and_the_configured_fingerprint(): void
{
    $links = json_decode(file_get_contents(public_path('.well-known/assetlinks.json')), true, flags: JSON_THROW_ON_ERROR);

    $this->assertCount(1, $links);
    $this->assertEqualsCanonicalizing(
        ['delegate_permission/common.handle_all_urls', 'delegate_permission/common.get_login_creds'],
        $links[0]['relation'],
    );
    $this->assertSame('android_app', $links[0]['target']['namespace']);
    $this->assertSame('my.silentmode.pentana', $links[0]['target']['package_name']);
    $this->assertSame([config('passkeys.android_cert_sha256')], $links[0]['target']['sha256_cert_fingerprints']);
    $this->assertMatchesRegularExpression('/^([0-9A-F]{2}:){31}[0-9A-F]{2}$/', config('passkeys.android_cert_sha256'));
}
```

- [ ] **Step 3: Run and confirm they fail**

Run: `php artisan test tests/Feature/Onboarding/AndroidPasskeyTrustTest.php`
Expected: FAIL (class and file missing).

- [ ] **Step 4: Implement** `AndroidOrigin`, the config key (with a comment: public value, must match `assetlinks.json`, changing the keystore means changing both), and the JSON file with the real fingerprint from Step 1.

- [ ] **Step 5: Run the tests**

Run: `php artisan test tests/Feature/Onboarding/AndroidPasskeyTrustTest.php` → PASS.

- [ ] **Step 6: Commit**

```bash
git add public/.well-known/assetlinks.json app/Passkeys/AndroidOrigin.php config/passkeys.php tests/Feature/Onboarding/AndroidPasskeyTrustTest.php
git commit -m "feat(passkeys): publish the Android app's signing fingerprint"
```

### Task 2: Accept the Android app as a passkey caller

**Files:**
- Modify: `app/Passkeys/LocalAwareCeremonyStepManagerFactoryAction.php`, `app/Http/Controllers/Api/V1/PasskeyController.php:103` (default name)
- Test: `tests/Feature/Onboarding/PasskeyCeremonyConfigTest.php`

**Interfaces:**
- Consumes: Task 1's `AndroidOrigin::fromFingerprint`, `config('passkeys.android_cert_sha256')`.
- Produces: `LocalAwareCeremonyStepManagerFactoryAction::allowedOrigins(): array` → `list<string>`: the origin of `config('app.url')` (scheme, host, and port when present; no path, no trailing slash), followed by the Android origin when a fingerprint is configured. `execute()` passes this list to `setAllowedOrigins()` and, in the local environment, still calls `setSecuredRelyingPartyId(['localhost', '127.0.0.1'])`.

Background: with no allowed origins set, webauthn-lib 5.3 uses its old check, which requires an `https://` URL origin on the relying-party host and therefore rejects `android:apk-key-hash:…`. Calling `setAllowedOrigins()` switches to `CheckAllowedOrigins`, which matches URL origins exactly and non-URL origins verbatim. From that moment the site's own origin must be in the list. iOS reports `https://<relying party id>`, which is the site origin.

- [ ] **Step 1: Write the failing tests** (add to `PasskeyCeremonyConfigTest`)

```php
public function test_production_allows_the_site_and_the_android_app(): void
{
    config([
        'app.url' => 'https://pentana.silentmode.net',
        'passkeys.android_cert_sha256' => '00:01:02:03:04:05:06:07:08:09:0A:0B:0C:0D:0E:0F:10:11:12:13:14:15:16:17:18:19:1A:1B:1C:1D:1E:1F',
    ]);

    $this->assertSame(
        ['https://pentana.silentmode.net', 'android:apk-key-hash:AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8'],
        app(LocalAwareCeremonyStepManagerFactoryAction::class)->allowedOrigins(),
    );
}

public function test_the_site_origin_drops_paths_and_keeps_ports(): void
{
    config(['app.url' => 'http://localhost:8000/', 'passkeys.android_cert_sha256' => null]);

    $this->assertSame(['http://localhost:8000'], app(LocalAwareCeremonyStepManagerFactoryAction::class)->allowedOrigins());
}

public function test_without_a_fingerprint_only_the_site_is_allowed(): void
{
    config(['app.url' => 'https://pentana.silentmode.net', 'passkeys.android_cert_sha256' => null]);

    $this->assertSame(['https://pentana.silentmode.net'], app(LocalAwareCeremonyStepManagerFactoryAction::class)->allowedOrigins());
}

public function test_the_factory_builds_both_ceremonies_with_allowed_origins_set(): void
{
    config(['app.url' => 'https://pentana.silentmode.net']);
    $factory = app(LocalAwareCeremonyStepManagerFactoryAction::class)->execute();

    // Building the managers runs the CheckAllowedOrigins constructor, which throws on a bad entry.
    $this->assertNotNull($factory->creationCeremony());
    $this->assertNotNull($factory->requestCeremony());
}
```

Keep the two existing tests in the file passing.

- [ ] **Step 2: Run and confirm they fail**

Run: `php artisan test tests/Feature/Onboarding/PasskeyCeremonyConfigTest.php`
Expected: the four new tests FAIL.

- [ ] **Step 3: Implement** `allowedOrigins()` and the `execute()` change; rewrite the class docblock to explain both jobs (local HTTP exemption, Android origin). In `PasskeyController::registerVerify` change the fallback name from `'iPhone'` to `'Passkey'`.

- [ ] **Step 4: Run all tests**

Run: `composer test && vendor/bin/pint --test`
Expected: all PASS, including `tests/Feature/Api/PasskeyApiTest.php` and the other `tests/Feature/Onboarding/Passkey*` tests.

- [ ] **Step 5: Check a real web ceremony locally.** Run the app locally and, in a desktop browser at `http://localhost:8000`, create a passkey on a throwaway local account and sign in with it. This is the only way to prove the new check accepts a browser origin before production does. If local dev is pointed at the production database, STOP and ask the owner before creating anything.

- [ ] **Step 6: Commit, open the PR, and verify after deploy**

```bash
git add app/Passkeys app/Http/Controllers/Api/V1/PasskeyController.php tests/Feature/Onboarding/PasskeyCeremonyConfigTest.php
git commit -m "feat(passkeys): accept the Android app's origin in passkey ceremonies"
```

Open one PR for Tasks 1–2. Do not merge. In the PR body, list these checks for the owner to run right after it deploys, and say that a failure of the first one means revert:

1. Sign in on the website with an existing passkey. (Proves production `APP_URL` matches the browser's origin.)
2. Sign in on the iPhone app with a passkey.
3. `curl -sI https://pentana.silentmode.net/.well-known/assetlinks.json` returns `200` with `content-type: application/json` and no redirect or Cloudflare challenge.
4. Open `https://digitalassetlinks.googleapis.com/v1/statements:list?source.web.site=https://pentana.silentmode.net&relation=delegate_permission/common.get_login_creds` and confirm it lists `my.silentmode.pentana` with the fingerprint. (Google fetches the file from its own servers; this shows Cloudflare lets it through.)

---

## Part B — Android (`pentana-mobile`, worktree from `origin/main`)

### Task 3: The passkey ceremony and its outcomes

**Files:**
- Modify: `gradle/libs.versions.toml`, `androidApp/build.gradle.kts`, `androidApp/src/main/kotlin/my/silentmode/pentana/core/AppContainer.kt`
- Create: `androidApp/src/main/kotlin/my/silentmode/pentana/core/passkeys/PasskeyOutcome.kt`, `…/core/passkeys/PasskeyClient.kt`
- Test: `androidApp/src/test/kotlin/my/silentmode/pentana/core/passkeys/PasskeyOutcomeTest.kt`

**Interfaces:**
- Consumes (shared, unchanged): `PasskeyRepository.loginOptions(): PasskeyChallenge`, `loginVerify(state, credentialJson): UserDto`, `registerOptions(): PasskeyChallenge`, `registerVerify(state, credentialJson, name)`, where `PasskeyChallenge(state: String, publicKeyJson: String)`.
- Produces:

```kotlin
sealed interface PasskeyOutcome {
    data object Done : PasskeyOutcome
    data object Cancelled : PasskeyOutcome
    data object NoPasskey : PasskeyOutcome
    data object Unavailable : PasskeyOutcome
    data class Failed(val message: String?) : PasskeyOutcome
}

fun passkeyOutcome(error: Throwable): PasskeyOutcome
/** What to show the member; null means show nothing. */
fun passkeyMessage(outcome: PasskeyOutcome): String?

/** The system ceremony plus the server round trips. Faked in view-model tests. */
interface PasskeySigner {
    suspend fun signIn(activity: Activity, onSignedIn: (UserDto) -> Unit): PasskeyOutcome
    suspend fun register(activity: Activity, name: String): PasskeyOutcome
}

class PasskeyClient(private val passkeys: PasskeyRepository) : PasskeySigner
```

- `AppContainer.passkeys: PasskeyRepository`, `AppContainer.passkeySigner: PasskeySigner`.

- [ ] **Step 1: Add the dependencies.** Current stable `androidx.credentials:credentials` and `androidx.credentials:credentials-play-services-auth` (same version) in the catalog and `androidApp` dependencies.

- [ ] **Step 2: Write the failing tests**

```kotlin
@Test fun cancellingIsNotAnError() {
    assertEquals(PasskeyOutcome.Cancelled, passkeyOutcome(GetCredentialCancellationException()))
    assertEquals(PasskeyOutcome.Cancelled, passkeyOutcome(CreateCredentialCancellationException()))
    assertNull(passkeyMessage(PasskeyOutcome.Cancelled))
}

@Test fun noPasskeyOnThisPhonePointsAtThePassword() {
    assertEquals(PasskeyOutcome.NoPasskey, passkeyOutcome(NoCredentialException()))
    assertEquals(
        "No passkey found on this phone. Sign in with your password, then set one up in Profile.",
        passkeyMessage(PasskeyOutcome.NoPasskey),
    )
}

@Test fun aPhoneWithoutAPasskeyProviderIsToldSo() {
    listOf(
        GetCredentialProviderConfigurationException(),
        CreateCredentialProviderConfigurationException(),
        GetCredentialUnsupportedException(),
        CreateCredentialUnsupportedException(),
    ).forEach { assertEquals(PasskeyOutcome.Unavailable, passkeyOutcome(it)) }
    assertEquals("Passkeys aren't available on this phone.", passkeyMessage(PasskeyOutcome.Unavailable))
}

@Test fun aServerRefusalShowsTheServersMessage() {
    // an ApiException carrying "The provided credentials are incorrect." (construct it as ApiClient does)
    val outcome = passkeyOutcome(apiException)
    assertEquals(PasskeyOutcome.Failed("The provided credentials are incorrect."), outcome)
    assertEquals("The provided credentials are incorrect.", passkeyMessage(outcome))
}

@Test fun anythingElseGetsAPlainMessage() {
    assertEquals(PasskeyOutcome.Failed(null), passkeyOutcome(IllegalStateException("boom")))
    assertEquals("That didn't work. Please try again.", passkeyMessage(PasskeyOutcome.Failed(null)))
}

@Test fun successShowsNothing() = assertNull(passkeyMessage(PasskeyOutcome.Done))
```

- [ ] **Step 3: Run and confirm they fail**

Run: `./gradlew :androidApp:testDebugUnitTest --tests '*PasskeyOutcomeTest'`
Expected: FAIL (unresolved references).

- [ ] **Step 4: Implement**

- `PasskeyOutcome.kt`: the type and the two functions. A `CancellationException` from coroutines must be rethrown by callers, never mapped.
- `PasskeyClient.signIn`: `loginOptions()` → `CredentialManager.create(activity).getCredential(activity, GetCredentialRequest(listOf(GetPublicKeyCredentialOption(challenge.publicKeyJson))))` → the result's `PublicKeyCredential.authenticationResponseJson` → `loginVerify(challenge.state, json)` → `onSignedIn(user)` → `Done`. Any failure → `passkeyOutcome(e)`.
- `PasskeyClient.register`: `registerOptions()` → `createCredential(activity, CreatePublicKeyCredentialRequest(challenge.publicKeyJson))` → `CreatePublicKeyCredentialResponse.registrationResponseJson` → `registerVerify(challenge.state, json, name)` → `Done`.
- Pass the activity (not the application context) to Credential Manager; the sheet needs it.

- [ ] **Step 5: Run the checks**

Run: `./gradlew :androidApp:testDebugUnitTest :androidApp:assembleDebug`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add gradle/libs.versions.toml androidApp
git commit -m "feat(android): passkey ceremony over Credential Manager"
```

### Task 4: "Sign in with a passkey" on the login screen

**Files:**
- Modify: `androidApp/src/main/kotlin/my/silentmode/pentana/feature/login/LoginViewModel.kt`, `…/feature/login/LoginScreen.kt`, and wherever `LoginViewModel` is constructed (`ui/VmFactory.kt` / `appViewModel { … }` call site)
- Test: `androidApp/src/test/kotlin/my/silentmode/pentana/feature/login/LoginViewModelPasskeyTest.kt`

**Interfaces:**
- Consumes: Task 3's `PasskeySigner`, `passkeyMessage`; shared `SessionManager.onLoggedIn(user: UserDto)`.
- Produces on `LoginViewModel` (constructor becomes `LoginViewModel(sessionManager: SessionManager, passkeys: PasskeySigner)`):
  - `var passkeyBusy: Boolean` (private set)
  - `var passkeyError: String?` (private set)
  - `fun signInWithPasskey(activity: Activity)`
  - `fun dismissPasskeyError()`

- [ ] **Step 1: Write the failing tests** (fake `PasskeySigner`; `kotlinx-coroutines-test` with `Dispatchers.setMain`, as `SessionViewModelStoresTest` does)

```kotlin
aSuccessfulPasskeySignInAdoptsTheUser   // fake calls onSignedIn(user) and returns Done → sessionManager.state.value.user == user; passkeyError == null; passkeyBusy == false
cancellingShowsNothing                  // fake returns Cancelled → passkeyError == null
noPasskeyShowsTheHint                   // fake returns NoPasskey → passkeyError == "No passkey found on this phone. Sign in with your password, then set one up in Profile."
aSecondTapWhileBusyIsIgnored            // fake suspends; call twice → fake.signIn called once
typingClearsThePasskeyError             // after an error, onEmail("a") → passkeyError == null
```

Write each as a full test with those assertions.

- [ ] **Step 2: Run and confirm they fail**

Run: `./gradlew :androidApp:testDebugUnitTest --tests '*LoginViewModelPasskeyTest'`
Expected: FAIL.

- [ ] **Step 3: Implement.** The view-model members above. In `LoginScreen`, under the existing sign-in `PentButton`, add a secondary (outlined) button labelled `Sign in with a passkey` with a key icon, disabled while either sign-in is in flight; show `passkeyError` through the same snackbar the password error uses. Get the hosting activity from the composition (the builder's choice of API).

- [ ] **Step 4: Run the checks**

Run: `./gradlew :androidApp:testDebugUnitTest :androidApp:assembleDebug`
Expected: PASS. On an emulator the button appears; tapping it in a debug build ends in a plain error message (expected: debug builds cannot complete the ceremony), and password sign-in still works.

- [ ] **Step 5: Commit**

```bash
git add androidApp
git commit -m "feat(android): sign in with a passkey"
```

### Task 5: Passkeys in Profile

**Files:**
- Create: `androidApp/src/main/kotlin/my/silentmode/pentana/feature/profile/PasskeysViewModel.kt`, `…/feature/profile/PasskeysSection.kt`
- Modify: `…/feature/profile/ProfileSheet.kt`
- Test: `androidApp/src/test/kotlin/my/silentmode/pentana/feature/profile/PasskeysViewModelTest.kt`

**Interfaces:**
- Consumes: Task 3's `PasskeySigner`, `passkeyMessage`; shared `PasskeyRepository.list(): List<PasskeyDto>`, `delete(id: Long)`; `PasskeyDto(id, name, lastUsedAt, createdAt)`.
- Produces:

```kotlin
data class PasskeysState(val items: List<PasskeyDto> = emptyList(), val loading: Boolean = true, val adding: Boolean = false, val error: String? = null)

class PasskeysViewModel(private val passkeys: PasskeyRepository, private val signer: PasskeySigner, private val deviceName: String) : ViewModel() {
    val state: StateFlow<PasskeysState>
    fun load()
    fun add(activity: Activity)
    fun remove(id: Long)
    fun dismissError()
}
```

- [ ] **Step 1: Write the failing tests** (`PasskeyRepository` over a Ktor `MockEngine`; fake `PasskeySigner`)

```kotlin
loadListsTheMembersPasskeys             // GET /passkeys returns two → state.items has both, loading == false
aFailedLoadShowsAnErrorAndAnEmptyList   // GET returns 500 → items empty, error != null, loading == false
addingRegistersUnderThePhonesNameThenReloads // signer.register called with name == deviceName, returns Done → a second GET happens; adding == false
cancellingAddChangesNothing             // signer returns Cancelled → no second GET, error == null
anUnavailablePhoneIsTold                // signer returns Unavailable → error == "Passkeys aren't available on this phone."
removingDeletesThenReloads              // DELETE /passkeys/7 → then GET; the removed passkey is gone
aFailedRemoveKeepsThePasskeyAndShowsAnError // DELETE returns 500 → items still contains id 7; error != null
```

Write each as a full test with those assertions.

- [ ] **Step 2: Run and confirm they fail**

Run: `./gradlew :androidApp:testDebugUnitTest --tests '*PasskeysViewModelTest'`
Expected: FAIL.

- [ ] **Step 3: Implement**

- The view-model. `remove` does not drop the row until the server confirms.
- `PasskeysSection`: a section titled `Passkeys`, styled like the sheet's existing sections, above Sign out:
  - one row per passkey: `name ?: "Passkey"`, and under it `Last used <relative date>` or `Never used` (use the helpers in `core/Format.kt`; add one with a test if none fits), with a remove icon button whose content description is `Remove passkey`;
  - a row `Set up a passkey` with a progress indicator while `adding`;
  - errors shown inline under the section and cleared on the next action.
- Removing asks first: an `AlertDialog` titled `Remove this passkey?`, text `You won't be able to sign in with it any more.`, buttons `Remove` and `Cancel`.
- `ProfileSheet`: host the section; construct the view-model with `Build.MODEL` as `deviceName`; call `load()` when the sheet opens.

- [ ] **Step 4: Run the checks**

Run: `./gradlew :shared:allTests :androidApp:testDebugUnitTest :androidApp:assembleDebug`
Expected: PASS.

- [ ] **Step 5: Commit and open the PR**

```bash
git add androidApp
git commit -m "feat(android): set up, list and remove passkeys in Profile"
```

Update the README's Android section (passkeys are built; they need a release-signed build against the live domain). Open one PR for Tasks 3–5 against `pentana-mobile` `main`. Do not merge.

### Task 6: Verify on a phone against production, then release

Needs: the server PR merged and its four post-deploy checks passed; a release-signed build; the owner's own account; **the owner's go-ahead immediately before starting**, because this creates and deletes a passkey on a production account.

- [ ] **Step 1:** `./gradlew :androidApp:assembleRelease` and install on a real Android phone with a screen lock and a Google account.
- [ ] **Step 2: Create.** Sign in with the password. Profile → Set up a passkey. Expected: the system sheet appears; after confirming, the passkey is listed under the phone's model name.
- [ ] **Step 3: Sign in.** Sign out. Tap "Sign in with a passkey". Expected: the system sheet offers the passkey; confirming signs in.
- [ ] **Step 4: Cancel.** Sign out, tap the passkey button, dismiss the sheet. Expected: nothing is shown.
- [ ] **Step 5: Remove.** Profile → remove the passkey → confirm. Expected: it leaves the list. Sign out and try the passkey button. Expected: the "No passkey found on this phone…" message or the system's own "no passkeys" sheet (the phone may still hold the deleted credential; if the system offers it and the server refuses, the server's message is shown). Record which happened.
- [ ] **Step 6: Other callers still work.** Web passkey sign-in and iPhone passkey sign-in, once each.
- [ ] **Step 7: Record what was observed** in the mobile PR description, including anything unexpected. Do not describe a step as passing unless it was seen.
- [ ] **Step 8: Release.** After the owner merges, bump the version following the pattern of commit `9bb0bfe`, to the next version after whatever is current on `origin/main`, on a `chore/release-<version>` branch, and open its PR. Publishing the APK is the owner's step.
