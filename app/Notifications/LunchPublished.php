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

class LunchPublished extends Notification
{
    use PushesToDevices;

    // Sent synchronously (not ShouldQueue): this deployment has no queue worker, so inline
    // delivery guarantees the bell + logged email actually fire on publish. Re-add ShouldQueue
    // (and run `queue:work`) if the recipient list ever grows enough to warrant async fan-out.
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
        return __('Lunch published: :menu', ['menu' => $this->menusLine() ?: __('Menu')]);
    }

    protected function pushBody(): string
    {
        return __('Order by :deadline.', ['deadline' => $this->lunch->deadline->translatedFormat(TimeFormat::time().', D j M')]);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new BrandedMail)
            ->tone('lunch', '🍱', __('Lunch'))
            ->subject(__('Lunch menu for :date', ['date' => $this->lunch->date->translatedFormat('D, j M')]))
            ->greeting(__('Lunch is on the menu'))
            ->line(__(':menu has been published for :date.', [
                'menu' => $this->menusLine() ?: __('A menu'),
                'date' => $this->lunch->date->translatedFormat('l, j M'),
            ]))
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
            ->icon('heroicon-o-ticket')
            ->success()
            ->actions([
                Action::make('order')->label(__('Order now'))->url(MyLunch::getUrl(panel: 'account'))->markAsRead(),
            ])
            ->getDatabaseMessage();
    }

    /** Every menu of the day, in display order, joined with " · "; empty when the day has none. */
    private function menusLine(): string
    {
        $this->lunch->loadMissing('menus.catererMeal');

        return $this->lunch->menus
            ->map(fn ($menu) => $menu->catererMeal?->name)
            ->filter()
            ->implode(' · ');
    }
}
