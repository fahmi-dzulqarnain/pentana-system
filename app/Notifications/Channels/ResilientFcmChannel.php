<?php

namespace App\Notifications\Channels;

use Illuminate\Notifications\Notification;
use NotificationChannels\Fcm\FcmChannel;
use Throwable;

/**
 * Like ResilientApnChannel: push is the least important channel, so a broken Firebase
 * setup must not stop the bell and email that already went out. The real channel is
 * built inside the try because constructing the Firebase client reads the credentials.
 *
 * Once Firebase has failed in a way that is not about one token (bad credentials, network
 * down, 5xx), every further call in the same PHP process would fail the same slow way, and a
 * fan-out to ~100 members would run into php-fpm's 30-second limit. So the first such failure
 * marks the transport down for the rest of the run: one web request including its deferred
 * fan-out, or one scheduled command. Plain static state, deliberately: it resets with the process.
 */
class ResilientFcmChannel
{
    private static bool $transportDown = false;

    public static function markTransportDown(): void
    {
        self::$transportDown = true;
    }

    public static function transportIsDown(): bool
    {
        return self::$transportDown;
    }

    /** For tests: static state would otherwise leak from one test into the next. */
    public static function resetTransport(): void
    {
        self::$transportDown = false;
    }

    public function send(mixed $notifiable, Notification $notification): mixed
    {
        if (self::$transportDown) {
            return null;
        }

        try {
            return app(FcmChannel::class)->send($notifiable, $notification);
        } catch (Throwable $e) {
            self::markTransportDown();
            report($e);

            return null;
        }
    }
}
