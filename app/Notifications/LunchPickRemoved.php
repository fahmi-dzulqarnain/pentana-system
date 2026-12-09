<?php

namespace App\Notifications;

use App\Filament\Pages\MyLunch;
use App\Mail\BrandedMail;
use App\Models\Lunch;
use App\Models\QueuedEmail;
use App\Notifications\Concerns\PushesToDevices;
use App\Support\TimeFormat;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use NotificationChannels\Apn\ApnMessage;
use Symfony\Component\Mime\Email as SymfonyEmail;

/**
 * The committee changed a day's menus and the member's pick is no longer on offer.
 * Same channels and shape as LunchPublished; sent inline (no queue worker).
 */
class LunchPickRemoved extends Notification
{
    use PushesToDevices;

    public function __construct(public Lunch $lunch) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return $this->withPushOrMail($notifiable, ['database']);
    }

    public function toApn(object $notifiable): ApnMessage
    {
        return ApnMessage::create()->title($this->pushTitle())->body($this->pushBody());
    }

    protected function pushTitle(): string
    {
        return __('Your lunch pick for :date was removed', ['date' => $this->lunch->date->translatedFormat('D, j M')]);
    }

    protected function pushBody(): string
    {
        return __('The menu changed. Please choose again by :deadline.', ['deadline' => $this->lunch->deadline->translatedFormat(TimeFormat::time().', D j M')]);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new BrandedMail)
            ->tone('alert', '🍽️', __('Lunch'))
            ->subject($this->pushTitle())
            ->greeting($this->pushTitle())
            ->line($this->pushBody())
            ->action(__('Place your order'), MyLunch::getUrl(panel: 'account'))
            ->withSymfonyMessage(function (SymfonyEmail $message) {
                $message->getHeaders()->addTextHeader(QueuedEmail::PRIORITY_HEADER, '10');
                $message->getHeaders()->addTextHeader(QueuedEmail::EXPIRES_HEADER, $this->lunch->deadline->toIso8601String());
            });
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return FilamentNotification::make()
            ->title($this->pushTitle())
            ->body($this->pushBody())
            ->icon('heroicon-o-arrow-path')
            ->warning()
            ->actions([
                Action::make('order')->label(__('Order now'))->url(MyLunch::getUrl(panel: 'account'))->markAsRead(),
            ])
            ->getDatabaseMessage();
    }
}
