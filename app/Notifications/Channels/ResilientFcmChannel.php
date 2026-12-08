<?php

namespace App\Notifications\Channels;

use Illuminate\Notifications\Notification;
use NotificationChannels\Fcm\FcmChannel;
use Throwable;

/**
 * Like ResilientApnChannel: push is the least important channel, so a broken Firebase
 * setup must not stop the bell and email that already went out. The real channel is
 * built inside the try because constructing the Firebase client reads the credentials.
 */
class ResilientFcmChannel
{
    public function send(mixed $notifiable, Notification $notification): mixed
    {
        try {
            return app(FcmChannel::class)->send($notifiable, $notification);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
