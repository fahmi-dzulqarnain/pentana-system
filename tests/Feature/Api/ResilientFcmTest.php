<?php

namespace Tests\Feature\Api;

use App\Models\DeviceToken;
use App\Models\User;
use App\Notifications\BillReminder;
use App\Notifications\Channels\ResilientFcmChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\AuthenticationError;
use Kreait\Firebase\Exception\Messaging\InvalidArgument;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\Messaging\ServerUnavailable;
use Kreait\Firebase\Exception\MessagingException;
use Kreait\Firebase\Messaging\MessageTarget;
use Kreait\Firebase\Messaging\SendReport;
use Mockery;
use Mockery\MockInterface;
use NotificationChannels\Fcm\FcmChannel;
use RuntimeException;
use Tests\TestCase;

/**
 * Push is the least important channel: Firebase trouble must never cost a member the bell or
 * email, a dead Android token must go (so the member falls back to email), and an outage must
 * stop costing time after the first failure so a fan-out cannot hit php-fpm's 30s limit.
 */
class ResilientFcmTest extends TestCase
{
    use RefreshDatabase;

    private function androidMember(string $token = 'fcm-1'): User
    {
        $member = User::factory()->create(['activated_at' => now()]);
        DeviceToken::create(['user_id' => $member->id, 'token' => $token, 'platform' => 'android']);

        return $member;
    }

    /** @return MockInterface&Messaging */
    private function fakeMessaging(): MockInterface
    {
        config(['firebase.projects.app.credentials' => '/tmp/fake.json']);
        $messaging = Mockery::mock(Messaging::class);
        $this->app->instance(Messaging::class, $messaging);

        return $messaging;
    }

    private function failureReport(string $token, MessagingException $error): SendReport
    {
        return SendReport::failure(MessageTarget::with(MessageTarget::TOKEN, $token), $error);
    }

    private function dispatchFailure(User $member, SendReport $report): void
    {
        event(new NotificationFailed($member, new BillReminder(10, 1), FcmChannel::class, ['report' => $report]));
    }

    public function test_an_fcm_failure_is_reported_while_bell_and_email_still_go_out(): void
    {
        Exceptions::fake();
        $this->fakeMessaging()->shouldReceive('sendMulticast')->andThrow(new RuntimeException('firebase down'));
        $member = $this->androidMember();

        $sent = [];
        Event::listen(NotificationSent::class, function (NotificationSent $e) use (&$sent): void {
            $sent[] = $e->channel;
        });

        $member->notify(new BillReminder(10, 1));

        $this->assertSame(1, $member->notifications()->count(), 'bell missing');
        $this->assertContains('mail', $sent, 'email missing');
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'firebase down');
    }

    public function test_an_unknown_token_is_deleted_so_the_member_falls_back_to_email(): void
    {
        $member = $this->androidMember('fcm-1');
        $other = $this->androidMember('fcm-2');

        // NotFound (and SenderIdMismatch) are what the installed SendReport calls an unknown token.
        $this->dispatchFailure($member, $this->failureReport('fcm-1', NotFound::becauseTokenNotFound('fcm-1')));

        $this->assertDatabaseMissing('device_tokens', ['token' => 'fcm-1']);
        $this->assertDatabaseHas('device_tokens', ['token' => 'fcm-2', 'user_id' => $other->id]);
        $this->assertFalse(ResilientFcmChannel::transportIsDown());
    }

    public function test_an_invalid_target_token_is_deleted(): void
    {
        $member = $this->androidMember('fcm-1');
        $other = $this->androidMember('fcm-2');

        $report = $this->failureReport('fcm-1', new InvalidArgument('The registration token is not a valid FCM registration token'));
        $this->assertTrue($report->messageTargetWasInvalid());
        $this->assertFalse($report->messageWasSentToUnknownToken());

        $this->dispatchFailure($member, $report);

        $this->assertDatabaseMissing('device_tokens', ['token' => 'fcm-1']);
        $this->assertDatabaseHas('device_tokens', ['token' => 'fcm-2', 'user_id' => $other->id]);
        $this->assertFalse(ResilientFcmChannel::transportIsDown());
    }

    public function test_a_transient_fcm_error_keeps_the_token(): void
    {
        Exceptions::fake();
        $member = $this->androidMember('fcm-1');

        $report = $this->failureReport('fcm-1', new ServerUnavailable('try later'));
        $this->assertFalse($report->messageWasSentToUnknownToken() || $report->messageTargetWasInvalid() || $report->messageWasInvalid());

        $this->dispatchFailure($member, $report);

        $this->assertDatabaseHas('device_tokens', ['token' => 'fcm-1', 'user_id' => $member->id]);
    }

    public function test_after_a_transport_failure_fcm_is_not_called_again_in_the_same_run(): void
    {
        Exceptions::fake();
        $calls = 0;
        $this->fakeMessaging()->shouldReceive('sendMulticast')->andReturnUsing(function () use (&$calls): never {
            $calls++;

            throw new RuntimeException('firebase down');
        });
        $members = [$this->androidMember('fcm-1'), $this->androidMember('fcm-2'), $this->androidMember('fcm-3')];

        foreach ($members as $member) {
            $member->notify(new BillReminder(10, 1));
        }

        $this->assertSame(1, $calls, 'FCM was called again after the outage');
        $this->assertTrue(ResilientFcmChannel::transportIsDown());
        foreach ($members as $member) {
            $this->assertSame(1, $member->notifications()->count(), 'bell missing');
        }
    }

    public function test_a_down_transport_does_not_resolve_the_channel_at_all(): void
    {
        Exceptions::fake();
        $resolved = 0;
        $this->app->bind(FcmChannel::class, function () use (&$resolved): never {
            $resolved++;

            throw new RuntimeException('must not be resolved');
        });
        $this->app->bind(Messaging::class, function () use (&$resolved): never {
            $resolved++;

            throw new RuntimeException('must not be resolved');
        });
        $member = $this->androidMember();
        ResilientFcmChannel::markTransportDown();

        $this->assertNull((new ResilientFcmChannel)->send($member, new BillReminder(10, 1)));

        $this->assertSame(0, $resolved, 'the container was asked for FCM while the transport was down');
        Exceptions::assertNothingReported();
    }

    public function test_an_authentication_error_that_mentions_an_invalid_token_keeps_the_token_and_stops_the_run(): void
    {
        Exceptions::fake();
        $member = $this->androidMember('fcm-1');

        $report = $this->failureReport('fcm-1', new AuthenticationError('Request had invalid authentication credentials. Expected OAuth 2 access token, login cookie or other valid authentication credential.'));
        $this->assertTrue($report->messageTargetWasInvalid(), 'the regex trap this test guards against is not present');

        $this->dispatchFailure($member, $report);

        $this->assertDatabaseHas('device_tokens', ['token' => 'fcm-1', 'user_id' => $member->id]);
        $this->assertTrue(ResilientFcmChannel::transportIsDown());
        Exceptions::assertReported(AuthenticationError::class);
    }

    public function test_a_transient_report_failure_also_marks_the_transport_down(): void
    {
        Exceptions::fake();
        $member = $this->androidMember();

        $this->dispatchFailure($member, $this->failureReport('fcm-1', new ServerUnavailable('try later')));

        $this->assertTrue(ResilientFcmChannel::transportIsDown());
        Exceptions::assertReported(ServerUnavailable::class);
    }

    public function test_an_invalid_message_is_reported_but_is_neither_an_outage_nor_a_dead_token(): void
    {
        Exceptions::fake();
        $member = $this->androidMember('fcm-1');

        $this->dispatchFailure($member, $this->failureReport('fcm-1', new InvalidMessage('bad payload')));

        $this->assertFalse(ResilientFcmChannel::transportIsDown());
        $this->assertDatabaseHas('device_tokens', ['token' => 'fcm-1']);
        Exceptions::assertReported(InvalidMessage::class);
    }

    public function test_a_dead_token_does_not_mark_the_transport_down(): void
    {
        $member = $this->androidMember('fcm-1');

        $this->dispatchFailure($member, $this->failureReport('fcm-1', NotFound::becauseTokenNotFound('fcm-1')));

        $this->assertFalse(ResilientFcmChannel::transportIsDown());
    }
}
