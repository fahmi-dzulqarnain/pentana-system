<?php

namespace Tests\Feature\Api;

use App\Models\DeviceToken;
use App\Models\Lunch;
use App\Models\User;
use App\Notifications\BillReminder;
use App\Notifications\Channels\ResilientFcmChannel;
use App\Notifications\LunchVoteNudge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\ApiConnectionFailed;
use Kreait\Firebase\Exception\Messaging\AuthenticationError;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\Messaging\SenderIdMismatch;
use Kreait\Firebase\Exception\Messaging\ServerUnavailable;
use Kreait\Firebase\Exception\MessagingException;
use Kreait\Firebase\Messaging\MessageTarget;
use Kreait\Firebase\Messaging\MulticastSendReport;
use Kreait\Firebase\Messaging\SendReport;
use Mockery;
use Mockery\MockInterface;
use NotificationChannels\Fcm\FcmChannel;
use NotificationChannels\Fcm\FcmMessage;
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

    /**
     * FCM's own error body, as MessagingApiExceptionConverter hands it to withErrors(): an
     * HTTP 400 from FCM always arrives as InvalidMessage carrying this array envelope.
     *
     * @return array<string, mixed>
     */
    private function fcmEnvelope(string $message, string $errorCode = 'INVALID_ARGUMENT', int $code = 400, string $status = 'INVALID_ARGUMENT'): array
    {
        return ['error' => [
            'code' => $code,
            'message' => $message,
            'status' => $status,
            'details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => $errorCode]],
        ]];
    }

    private function fcmRejection(string $message): InvalidMessage
    {
        return (new InvalidMessage($message))->withErrors($this->fcmEnvelope($message));
    }

    public function test_an_invalid_registration_token_rejected_by_fcm_is_deleted(): void
    {
        $member = $this->androidMember('fcm-1');
        $other = $this->androidMember('fcm-2');

        $report = $this->failureReport('fcm-1', $this->fcmRejection('The registration token is not a valid FCM registration token'));
        $this->assertTrue($report->messageWasInvalid());
        $this->assertTrue($report->messageTargetWasInvalid());
        $this->assertFalse($report->messageWasSentToUnknownToken());

        $this->dispatchFailure($member, $report);

        $this->assertDatabaseMissing('device_tokens', ['token' => 'fcm-1']);
        $this->assertDatabaseHas('device_tokens', ['token' => 'fcm-2', 'user_id' => $other->id]);
        $this->assertFalse(ResilientFcmChannel::transportIsDown());
    }

    public function test_a_refused_credential_keeps_the_token_and_stops_the_run(): void
    {
        Exceptions::fake();
        $member = $this->androidMember('fcm-1');

        // Google's OAuth endpoint refuses the service-account key with HTTP 400, so the library
        // turns it into InvalidMessage too - but its body's "error" is a string, not FCM's array.
        $error = (new InvalidMessage('Invalid JWT: Token must be a short-lived token (60 minutes) and in a reasonable timeframe.'))
            ->withErrors(['error' => 'invalid_grant', 'error_description' => 'Invalid JWT: Token must be a short-lived token (60 minutes) and in a reasonable timeframe.']);
        $report = $this->failureReport('fcm-1', $error);
        $this->assertTrue($report->messageTargetWasInvalid(), 'the regex trap this test guards against is not present');
        $this->assertTrue($report->messageWasInvalid());

        $this->dispatchFailure($member, $report);

        $this->assertDatabaseHas('device_tokens', ['token' => 'fcm-1', 'user_id' => $member->id]);
        $this->assertTrue(ResilientFcmChannel::transportIsDown());
        Exceptions::assertReported(InvalidMessage::class);
    }

    public function test_a_refused_credential_in_the_shape_the_library_builds_also_stops_the_run(): void
    {
        Exceptions::fake();
        $member = $this->androidMember('fcm-1');

        // What the installed converter actually produces for the OAuth refusal: the string
        // "error" becomes the message.
        $error = (new InvalidMessage('invalid_grant'))
            ->withErrors(['error' => 'invalid_grant', 'error_description' => 'Invalid JWT Signature.']);

        $this->dispatchFailure($member, $this->failureReport('fcm-1', $error));

        $this->assertDatabaseHas('device_tokens', ['token' => 'fcm-1', 'user_id' => $member->id]);
        $this->assertTrue(ResilientFcmChannel::transportIsDown());
        Exceptions::assertReported(InvalidMessage::class);
    }

    public function test_a_pruned_token_is_logged_without_its_value(): void
    {
        Exceptions::fake();
        Log::spy();
        $member = $this->androidMember('fcm-secret-value');
        $row = DeviceToken::firstWhere('token', 'fcm-secret-value');

        $this->dispatchFailure($member, $this->failureReport('fcm-secret-value', NotFound::becauseTokenNotFound('fcm-secret-value')));

        $this->assertDatabaseMissing('device_tokens', ['id' => $row->id]);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context === [
            'user_id' => $member->id,
            'device_token_id' => $row->id,
            'reason' => 'NotFound',
        ] && ! str_contains($message, 'fcm-secret-value'));
        // A token the phone dropped is routine, not an error.
        Exceptions::assertNothingReported();
    }

    public function test_a_sender_id_mismatch_prunes_the_token_and_is_reported(): void
    {
        Exceptions::fake();
        Log::spy();
        $member = $this->androidMember('fcm-1');
        $row = DeviceToken::firstWhere('token', 'fcm-1');

        $error = (new SenderIdMismatch('SenderId mismatch'))
            ->withErrors($this->fcmEnvelope('SenderId mismatch', 'SENDER_ID_MISMATCH', 403, 'PERMISSION_DENIED'));
        $this->dispatchFailure($member, $this->failureReport('fcm-1', $error));

        $this->assertDatabaseMissing('device_tokens', ['token' => 'fcm-1']);
        $this->assertFalse(ResilientFcmChannel::transportIsDown());
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context === [
            'user_id' => $member->id,
            'device_token_id' => $row->id,
            'reason' => 'SenderIdMismatch',
        ]);
        // The server's credentials and the app's Firebase project disagree: an operator error.
        Exceptions::assertReported(SenderIdMismatch::class);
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

        $report = $this->failureReport('fcm-1', $this->fcmRejection("Invalid value at 'message.data[0].value' (TYPE_STRING), 1"));
        $this->assertFalse($report->messageTargetWasInvalid());

        $this->dispatchFailure($member, $report);

        $this->assertFalse(ResilientFcmChannel::transportIsDown());
        $this->assertDatabaseHas('device_tokens', ['token' => 'fcm-1']);
        Exceptions::assertReported(InvalidMessage::class);
    }

    /**
     * The real failure shape: sendMulticast does not throw, it RETURNS a report, and the
     * vendor FcmChannel turns each failed item into NotificationFailed itself.
     *
     * @param  callable(string): SendReport  $reportFor
     */
    private function messagingReturning(callable $reportFor, int &$calls, array &$sent = []): void
    {
        $this->fakeMessaging()->shouldReceive('sendMulticast')->andReturnUsing(
            function (FcmMessage $message, array $tokens) use ($reportFor, &$calls, &$sent): MulticastSendReport {
                $calls++;
                $sent[] = ['message' => $message, 'tokens' => $tokens];

                return MulticastSendReport::withItems(array_map($reportFor, $tokens));
            });
    }

    private function target(string $token): MessageTarget
    {
        return MessageTarget::with(MessageTarget::TOKEN, $token);
    }

    public function test_a_returned_connection_failure_stops_fcm_for_the_rest_of_the_run(): void
    {
        Exceptions::fake();
        $calls = 0;
        $this->messagingReturning(fn (string $token): SendReport => SendReport::failure(
            $this->target($token), new ApiConnectionFailed('Unable to connect to the API: cURL error 28: Operation timed out'),
        ), $calls);
        $members = [$this->androidMember('fcm-1'), $this->androidMember('fcm-2'), $this->androidMember('fcm-3')];

        foreach ($members as $member) {
            $member->notify(new BillReminder(10, 1));
        }

        $this->assertSame(1, $calls, 'FCM was called again after the outage');
        $this->assertTrue(ResilientFcmChannel::transportIsDown());
        $this->assertDatabaseCount('device_tokens', 3);
        foreach ($members as $member) {
            $this->assertSame(1, $member->notifications()->count(), 'bell missing');
        }
        Exceptions::assertReported(ApiConnectionFailed::class);
    }

    public function test_a_returned_not_found_deletes_the_token_so_the_next_routine_notice_is_emailed(): void
    {
        $calls = 0;
        $this->messagingReturning(fn (string $token): SendReport => SendReport::failure(
            $this->target($token), NotFound::becauseTokenNotFound($token),
        ), $calls);
        $member = $this->androidMember('fcm-1');
        $member->deviceTokens()->update(['confirmed_at' => now()]);
        $nudge = new LunchVoteNudge(Lunch::factory()->create([
            'date' => today()->addDay()->toDateString(), 'status' => 'published', 'deadline' => now()->addHours(5),
        ]));
        $this->assertNotContains('mail', $nudge->via($member), 'a fresh Android token should replace email');

        $member->notify(new BillReminder(10, 1));

        $this->assertSame(1, $calls);
        $this->assertDatabaseMissing('device_tokens', ['token' => 'fcm-1']);
        $this->assertFalse(ResilientFcmChannel::transportIsDown());
        $this->assertContains('mail', $nudge->via($member->fresh()));
    }

    public function test_a_returned_success_sends_the_members_token_and_the_push_text(): void
    {
        Exceptions::fake();
        $calls = 0;
        $sent = [];
        $this->messagingReturning(fn (string $token): SendReport => SendReport::success(
            $this->target($token), ['name' => 'projects/p/messages/1'],
        ), $calls, $sent);
        $member = $this->androidMember('fcm-1');
        $notification = new BillReminder(10, 1);

        $member->notify($notification);

        $this->assertSame(1, $calls);
        $this->assertSame(['fcm-1'], $sent[0]['tokens']);
        $this->assertSame((fn () => $this->pushTitle())->call($notification), $sent[0]['message']->notification->title);
        $this->assertSame((fn () => $this->pushBody())->call($notification), $sent[0]['message']->notification->body);
        $this->assertDatabaseHas('device_tokens', ['token' => 'fcm-1', 'user_id' => $member->id]);
        $this->assertFalse(ResilientFcmChannel::transportIsDown());
        Exceptions::assertNothingReported();
    }

    public function test_a_dead_token_does_not_mark_the_transport_down(): void
    {
        $member = $this->androidMember('fcm-1');

        $this->dispatchFailure($member, $this->failureReport('fcm-1', NotFound::becauseTokenNotFound('fcm-1')));

        $this->assertFalse(ResilientFcmChannel::transportIsDown());
    }
}
