<?php

namespace App\Notifications\Concerns;

use App\Notifications\Channels\ResilientApnChannel;
use App\Notifications\Channels\ResilientFcmChannel;
use NotificationChannels\Fcm\FcmMessage;
use NotificationChannels\Fcm\Resources\Notification as FcmNotification;

/**
 * Adds device push to a notification - but only when APNs (iPhone) or Firebase (Android)
 * is configured and the member actually has a token for that platform. Dev/test
 * environments without `APN_*` / `FIREBASE_CREDENTIALS` env never gain the channels, so notifications keep working without touching APNs.
 *
 * Each notification states its push text once (pushTitle/pushBody/pushData); APNs and
 * FCM messages are both built from it, so the two platforms can never drift apart.
 */
trait PushesToDevices
{
    abstract protected function pushTitle(): string;

    abstract protected function pushBody(): string;

    /**
     * Extra key/values for the app to act on (FCM data values must all be strings).
     *
     * @return array<string, string>
     */
    protected function pushData(): array
    {
        return [];
    }

    public function toFcm(object $notifiable): FcmMessage
    {
        return FcmMessage::create()
            ->notification(new FcmNotification(title: $this->pushTitle(), body: $this->pushBody()))
            ->data($this->pushData());
    }

    /**
     * Adds a push channel per platform the member can receive on: APNs for iPhones, FCM for
     * Android phones. Email is left to the caller.
     *
     * @param  array<int, string>  $channels
     */
    protected function withPush(object $notifiable, array $channels): array
    {
        if ($this->canPushToIphone($notifiable)) {
            $channels[] = ResilientApnChannel::class;
        }

        if ($this->canPushToAndroid($notifiable)) {
            $channels[] = ResilientFcmChannel::class;
        }

        return $channels;
    }

    /**
     * Push in place of email: a member who gets this on their phone is not also emailed.
     * For routine notices only - the daily email budget is smaller than the member list,
     * so every email push replaces is one that is not spooled and sent late. The app drops
     * its token when notifications are turned off, and dead tokens are pruned on the first
     * failed push, so a member without working push falls back to email.
     *
     * An iPhone token is trusted as before. An Android token only replaces email while it
     * is fresh (confirmed within the last 14 days): an Android phone can accept a push
     * silently after notifications are switched off or the app is removed, and nothing
     * tells us, so a token that has not checked in recently gets push AND email.
     *
     * @param  array<int, string>  $channels
     */
    protected function withPushOrMail(object $notifiable, array $channels): array
    {
        $channels = $this->withPush($notifiable, $channels);

        $replacesMail = $this->canPushToIphone($notifiable)
            || ($this->canPushToAndroid($notifiable) && $notifiable->hasFreshAndroidPush());

        if (! $replacesMail) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    private function canPushToIphone(object $notifiable): bool
    {
        return config('broadcasting.connections.apn.key_id')
            && method_exists($notifiable, 'routeNotificationForApn')
            && ! empty($notifiable->routeNotificationForApn());
    }

    private function canPushToAndroid(object $notifiable): bool
    {
        return config('firebase.projects.app.credentials')
            && method_exists($notifiable, 'routeNotificationForFcm')
            && ! empty($notifiable->routeNotificationForFcm());
    }
}
