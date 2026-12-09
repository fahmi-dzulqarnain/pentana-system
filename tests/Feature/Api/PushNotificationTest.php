<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\DeviceToken;
use App\Models\Lunch;
use App\Models\User;
use App\Notifications\ActivityPublished;
use App\Notifications\BillReminder;
use App\Notifications\Channels\ResilientApnChannel;
use App\Notifications\Channels\ResilientFcmChannel;
use App\Notifications\LunchVoteNudge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use NotificationChannels\Apn\ApnChannel;
use Tests\TestCase;

class PushNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_device_token_routes_require_authentication(): void
    {
        $this->postJson('/api/v1/device-tokens', ['token' => 'abc'])->assertStatus(401);
        $this->deleteJson('/api/v1/device-tokens/abc')->assertStatus(401);
    }

    public function test_member_can_register_a_device_token(): void
    {
        $member = User::factory()->create();
        Sanctum::actingAs($member);

        $this->postJson('/api/v1/device-tokens', ['token' => 'tok-abc', 'platform' => 'ios'])
            ->assertCreated();

        $this->assertDatabaseHas('device_tokens', [
            'token' => 'tok-abc', 'user_id' => $member->id, 'platform' => 'ios',
        ]);
    }

    public function test_registering_an_existing_token_reassigns_it(): void
    {
        $first = User::factory()->create();
        DeviceToken::create(['user_id' => $first->id, 'token' => 'shared-tok']);

        $second = User::factory()->create();
        Sanctum::actingAs($second);
        $this->postJson('/api/v1/device-tokens', ['token' => 'shared-tok'])->assertCreated();

        // Still one row - the device changed hands to whoever signed in.
        $this->assertDatabaseCount('device_tokens', 1);
        $this->assertDatabaseHas('device_tokens', ['token' => 'shared-tok', 'user_id' => $second->id]);
    }

    public function test_member_can_remove_only_their_own_token(): void
    {
        $member = User::factory()->create();
        DeviceToken::create(['user_id' => $member->id, 'token' => 'mine']);
        DeviceToken::create(['user_id' => User::factory()->create()->id, 'token' => 'theirs']);

        Sanctum::actingAs($member);
        $this->deleteJson('/api/v1/device-tokens/mine')->assertOk();
        $this->deleteJson('/api/v1/device-tokens/theirs')->assertOk(); // scoped no-op

        $this->assertDatabaseMissing('device_tokens', ['token' => 'mine']);
        $this->assertDatabaseHas('device_tokens', ['token' => 'theirs']);
    }

    public function test_notification_adds_apn_only_when_configured_and_member_has_a_token(): void
    {
        config(['broadcasting.connections.apn.key_id' => 'KEY123']);
        $activity = Activity::factory()->create(['starts_at' => now()->addWeek(), 'location' => 'HQ', 'title' => 'Hike']);
        $notification = new ActivityPublished($activity);

        $noToken = User::factory()->create();
        $this->assertNotContains(ResilientApnChannel::class, $notification->via($noToken));

        $withToken = User::factory()->create();
        DeviceToken::create(['user_id' => $withToken->id, 'token' => 'dev-tok']);
        $this->assertContains(ResilientApnChannel::class, $notification->via($withToken));

        $message = $notification->toApn($withToken);
        $this->assertSame('New activity: Hike', $message->title);
        $this->assertStringContainsString('HQ', (string) $message->body);
    }

    public function test_no_apn_channel_when_unconfigured_even_with_a_token(): void
    {
        config(['broadcasting.connections.apn.key_id' => null]);
        $activity = Activity::factory()->create(['starts_at' => now()->addWeek()]);
        $withToken = User::factory()->create();
        DeviceToken::create(['user_id' => $withToken->id, 'token' => 'dev-tok']);

        $this->assertNotContains(ResilientApnChannel::class, (new ActivityPublished($activity))->via($withToken));
    }

    public function test_routine_notices_go_by_push_instead_of_email_when_the_member_has_push(): void
    {
        config(['broadcasting.connections.apn.key_id' => 'KEY123']);
        $lunch = Lunch::factory()->create(['date' => today()->addDay()->toDateString(), 'status' => 'published', 'deadline' => now()->addHours(5)]);
        $nudge = new LunchVoteNudge($lunch);

        $noToken = User::factory()->create();
        $this->assertSame(['database', 'mail'], $nudge->via($noToken));

        $withToken = User::factory()->create();
        DeviceToken::create(['user_id' => $withToken->id, 'token' => 'dev-tok']);
        $this->assertSame(['database', ResilientApnChannel::class], $nudge->via($withToken));
    }

    public function test_money_notices_still_email_members_who_have_push(): void
    {
        config(['broadcasting.connections.apn.key_id' => 'KEY123']);
        $withToken = User::factory()->create();
        DeviceToken::create(['user_id' => $withToken->id, 'token' => 'dev-tok']);

        $this->assertContains('mail', (new BillReminder(50.0, 1))->via($withToken));
    }

    private function configureFcm(): void
    {
        config(['firebase.projects.app.credentials' => '/tmp/fake.json']);
    }

    private function lunchVoteNudge(): LunchVoteNudge
    {
        return new LunchVoteNudge(Lunch::factory()->create([
            'date' => today()->addDay()->toDateString(), 'status' => 'published', 'deadline' => now()->addHours(5),
        ]));
    }

    private function memberWithToken(string $platform, $confirmedAt, string $token = 'tok'): User
    {
        $member = User::factory()->create();
        DeviceToken::create(['user_id' => $member->id, 'token' => $token, 'platform' => $platform, 'confirmed_at' => $confirmedAt]);

        return $member;
    }

    public function test_android_member_with_a_fresh_token_gets_fcm_instead_of_email(): void
    {
        $this->configureFcm();
        $member = $this->memberWithToken('android', now());

        $via = $this->lunchVoteNudge()->via($member);

        $this->assertContains(ResilientFcmChannel::class, $via);
        $this->assertNotContains('mail', $via);
    }

    public function test_android_member_with_a_stale_token_gets_both_push_and_email(): void
    {
        $this->configureFcm();
        $member = $this->memberWithToken('android', now()->subDays(15));

        $via = $this->lunchVoteNudge()->via($member);

        $this->assertContains(ResilientFcmChannel::class, $via);
        $this->assertContains('mail', $via);
    }

    public function test_android_member_with_an_unconfirmed_token_gets_both_push_and_email(): void
    {
        $this->configureFcm();
        $member = $this->memberWithToken('android', null);

        $via = $this->lunchVoteNudge()->via($member);

        $this->assertContains(ResilientFcmChannel::class, $via);
        $this->assertContains('mail', $via);
    }

    public function test_member_with_iphone_and_android_gets_both_pushes_and_no_email(): void
    {
        config(['broadcasting.connections.apn.key_id' => 'KEY123']);
        $this->configureFcm();
        $member = $this->memberWithToken('ios', null, 'ios-tok');
        DeviceToken::create(['user_id' => $member->id, 'token' => 'and-tok', 'platform' => 'android', 'confirmed_at' => now()]);

        $via = $this->lunchVoteNudge()->via($member);

        $this->assertContains(ResilientApnChannel::class, $via);
        $this->assertContains(ResilientFcmChannel::class, $via);
        $this->assertNotContains('mail', $via);
    }

    public function test_member_with_iphone_and_stale_android_still_gets_no_email(): void
    {
        config(['broadcasting.connections.apn.key_id' => 'KEY123']);
        $this->configureFcm();
        $member = $this->memberWithToken('ios', null, 'ios-tok');
        DeviceToken::create(['user_id' => $member->id, 'token' => 'and-tok', 'platform' => 'android', 'confirmed_at' => now()->subDays(15)]);

        $via = $this->lunchVoteNudge()->via($member);

        $this->assertContains(ResilientApnChannel::class, $via);
        $this->assertContains(ResilientFcmChannel::class, $via);
        $this->assertNotContains('mail', $via);
    }

    public function test_no_fcm_channel_when_firebase_is_unconfigured(): void
    {
        config(['firebase.projects.app.credentials' => null]);
        $member = $this->memberWithToken('android', now());

        $via = $this->lunchVoteNudge()->via($member);

        $this->assertNotContains(ResilientFcmChannel::class, $via);
        $this->assertContains('mail', $via);
    }

    public function test_an_android_token_never_goes_to_apns(): void
    {
        config(['broadcasting.connections.apn.key_id' => 'KEY123']);
        $member = $this->memberWithToken('android', now());

        $this->assertNotContains(ResilientApnChannel::class, $this->lunchVoteNudge()->via($member));
    }

    public function test_money_notices_email_android_members_who_have_push(): void
    {
        $this->configureFcm();
        $member = $this->memberWithToken('android', now());

        $via = (new BillReminder(50.0, 1))->via($member);

        $this->assertContains(ResilientFcmChannel::class, $via);
        $this->assertContains('mail', $via);
    }

    public function test_a_dead_token_is_pruned_so_the_member_falls_back_to_email(): void
    {
        $member = User::factory()->create();
        DeviceToken::create(['user_id' => $member->id, 'token' => 'dead-tok']);
        DeviceToken::create(['user_id' => $member->id, 'token' => 'live-tok']);
        $activity = Activity::factory()->create(['starts_at' => now()->addWeek()]);

        event(new NotificationFailed($member, new ActivityPublished($activity), ApnChannel::class, ['id' => 'x', 'token' => 'dead-tok', 'error' => 'Unregistered']));
        event(new NotificationFailed($member, new ActivityPublished($activity), ApnChannel::class, ['id' => 'y', 'token' => 'live-tok', 'error' => 'TooManyRequests']));

        $this->assertDatabaseMissing('device_tokens', ['token' => 'dead-tok']);
        $this->assertDatabaseHas('device_tokens', ['token' => 'live-tok']);
    }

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

    public function test_a_legacy_non_android_platform_still_goes_to_apns_and_never_to_fcm(): void
    {
        // Before Android push the API accepted any platform string, and every row went to APNs.
        config(['broadcasting.connections.apn.key_id' => 'KEY123']);
        $this->configureFcm();
        $member = $this->memberWithToken('iphone', null, 'legacy-tok');

        $this->assertSame(['legacy-tok'], $member->routeNotificationForApn());
        $this->assertSame([], $member->routeNotificationForFcm());

        $via = $this->lunchVoteNudge()->via($member);
        $this->assertContains(ResilientApnChannel::class, $via);
        $this->assertNotContains(ResilientFcmChannel::class, $via);
        $this->assertNotContains('mail', $via);
    }

    public function test_push_or_mail_costs_one_token_query_for_an_iphone_member_while_firebase_is_unset(): void
    {
        config(['broadcasting.connections.apn.key_id' => 'KEY123', 'firebase.projects.app.credentials' => null]);
        $member = $this->memberWithToken('ios', null);
        $nudge = $this->lunchVoteNudge();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $via = $nudge->via($member);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(['database', ResilientApnChannel::class], $via);
        $this->assertCount(1, $queries, 'the same as before Android push: one device_tokens lookup');
    }

    public function test_an_iphone_member_gains_no_fcm_channel_when_firebase_is_configured(): void
    {
        config(['broadcasting.connections.apn.key_id' => 'KEY123']);
        $this->configureFcm();
        $member = $this->memberWithToken('ios', null);

        $this->assertNotContains(ResilientFcmChannel::class, $this->lunchVoteNudge()->via($member));
        $this->assertNotContains(ResilientFcmChannel::class, (new BillReminder(50.0, 1))->via($member));
    }

    public function test_an_iphone_member_is_emailed_routine_notices_while_apns_is_unconfigured(): void
    {
        config(['broadcasting.connections.apn.key_id' => null]);
        $member = $this->memberWithToken('ios', null);

        $this->assertSame(['database', 'mail'], $this->lunchVoteNudge()->via($member));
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
}
