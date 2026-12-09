<?php

namespace App\Notifications\Channels;

use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Messaging\SendReport;

/**
 * What one failed FCM send means for us. The order of the checks matters.
 *
 * The library maps errors by HTTP status, so every HTTP 400 arrives as InvalidMessage - both
 * FCM saying "not a valid FCM registration token" and Google's OAuth endpoint refusing our
 * service-account key ("invalid_grant": deleted key, skewed clock). Only the body tells them
 * apart: FCM's carries an `error` ARRAY, the OAuth one a plain `error` STRING. And
 * messageTargetWasInvalid() is just a regex on the error text, which auth errors can match
 * too, so it is trusted only when the body really is FCM's.
 */
enum FcmFailure
{
    /** The token can never work again: delete that one row, keep calling Firebase. */
    case DeadToken;

    /** FCM rejected the message we built: our bug, report it; the token and Firebase are fine. */
    case InvalidMessage;

    /** Anything else - credentials, quota, 5xx, network: stop calling Firebase for this run. */
    case TransportDown;

    public static function of(SendReport $report): self
    {
        $error = $report->error();
        $rejectedByFcm = $error instanceof InvalidMessage && is_array($error->errors()['error'] ?? null);

        if ($report->messageWasSentToUnknownToken() || ($rejectedByFcm && $report->messageTargetWasInvalid())) {
            return self::DeadToken;
        }

        return $rejectedByFcm ? self::InvalidMessage : self::TransportDown;
    }
}
