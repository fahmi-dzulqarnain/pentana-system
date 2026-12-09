<?php

namespace Tests\Unit;

use App\Notifications\Channels\FcmFailure;
use Kreait\Firebase\Exception\Messaging\ApiConnectionFailed;
use Kreait\Firebase\Exception\Messaging\AuthenticationError;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\Messaging\QuotaExceeded;
use Kreait\Firebase\Exception\Messaging\SenderIdMismatch;
use Kreait\Firebase\Exception\Messaging\ServerError;
use Kreait\Firebase\Exception\Messaging\ServerUnavailable;
use Kreait\Firebase\Exception\MessagingException;
use Kreait\Firebase\Messaging\MessageTarget;
use Kreait\Firebase\Messaging\SendReport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The three-way reading of a failed FCM send, with errors shaped as the library builds them. */
class FcmFailureTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function fcmEnvelope(string $message, string $errorCode = 'INVALID_ARGUMENT'): array
    {
        return ['error' => [
            'code' => 400, 'message' => $message, 'status' => 'INVALID_ARGUMENT',
            'details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => $errorCode]],
        ]];
    }

    /** @return array<string, array{MessagingException, FcmFailure}> */
    public static function failures(): array
    {
        $invalidToken = 'The registration token is not a valid FCM registration token';
        $badPayload = "Invalid value at 'message.data[0].value' (TYPE_STRING), 1";
        $jwt = 'Invalid JWT: Token must be a short-lived token (60 minutes) and in a reasonable timeframe.';

        return [
            'unregistered token' => [NotFound::becauseTokenNotFound('tok'), FcmFailure::DeadToken],
            'other project' => [(new SenderIdMismatch('SenderId mismatch'))->withErrors(self::fcmEnvelope('SenderId mismatch', 'SENDER_ID_MISMATCH')), FcmFailure::DeadToken],
            'malformed token' => [(new InvalidMessage($invalidToken))->withErrors(self::fcmEnvelope($invalidToken)), FcmFailure::DeadToken],
            'bad payload' => [(new InvalidMessage($badPayload))->withErrors(self::fcmEnvelope($badPayload)), FcmFailure::InvalidMessage],
            'refused key, description as message' => [(new InvalidMessage($jwt))->withErrors(['error' => 'invalid_grant', 'error_description' => $jwt]), FcmFailure::TransportDown],
            'refused key, as the converter builds it' => [(new InvalidMessage('invalid_grant'))->withErrors(['error' => 'invalid_grant', 'error_description' => $jwt]), FcmFailure::TransportDown],
            'invalid message without a body' => [new InvalidMessage('bad'), FcmFailure::TransportDown],
            'auth error mentioning an invalid token' => [new AuthenticationError('Request had invalid authentication credentials. Expected OAuth 2 access token'), FcmFailure::TransportDown],
            'quota' => [new QuotaExceeded('quota'), FcmFailure::TransportDown],
            'server error' => [new ServerError('boom'), FcmFailure::TransportDown],
            'unavailable' => [new ServerUnavailable('later'), FcmFailure::TransportDown],
            'network' => [new ApiConnectionFailed('Unable to connect to the API: timeout'), FcmFailure::TransportDown],
        ];
    }

    #[DataProvider('failures')]
    public function test_classifies_a_failed_send(MessagingException $error, FcmFailure $expected): void
    {
        $report = SendReport::failure(MessageTarget::with(MessageTarget::TOKEN, 'tok'), $error);

        $this->assertSame($expected, FcmFailure::of($report));
    }
}
