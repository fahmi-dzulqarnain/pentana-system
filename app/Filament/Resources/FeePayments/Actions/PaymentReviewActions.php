<?php

namespace App\Filament\Resources\FeePayments\Actions;

use App\Enums\PaymentMethod;
use App\Exceptions\PaymentNotPendingException;
use App\Filament\Support\MemberName;
use App\Models\Payment\FeePeriod;
use App\Models\Payment\PaymentProof;
use App\Models\User;
use App\Notifications\PaymentRejected;
use App\Notifications\PaymentVerified;
use App\Services\FinanceService;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Validation\Rule;

/**
 * Verify and Reject, shared by the payments list and the payment's own page so the
 * admin can decide right where they inspect the proof. Record is for a payment that
 * never had a proof: the treasurer enters it, already verified.
 */
class PaymentReviewActions
{
    public static function verify(): Action
    {
        return Action::make('verifyPayment')
            ->label(__('Verify payment'))
            ->color('success')
            ->icon('heroicon-o-check-badge')
            ->modalHeading(__('Verify payment'))
            ->modalSubmitActionLabel(__('Verify payment'))
            ->modalDescription(fn (PaymentProof $record) => __('Enter the amount that actually reached the account. The member claimed MYR :amount and will be notified.', [
                'amount' => number_format((float) $record->amount_claimed, 2),
            ]))
            ->schema([
                TextInput::make('actual_amount')
                    ->label(__('Actual amount'))
                    ->prefix('MYR')
                    ->numeric()
                    ->minValue(0.01)
                    ->default(fn (PaymentProof $record) => $record->amount_claimed)
                    ->required(),
            ])
            ->action(function (Action $action, PaymentProof $record, array $data, FinanceService $service) {
                try {
                    $service->verifyAndAllocate($record, (float) $data['actual_amount'], auth()->user());
                } catch (PaymentNotPendingException) {
                    Notification::make()->warning()->title(__('This payment was already reviewed.'))->send();
                    $action->halt();
                }

                self::reportOutcome(__('Payment verified'), self::notifyMember($record, new PaymentVerified($record->fresh())));
            })
            ->visible(fn (PaymentProof $record) => self::reviewable($record));
    }

    public static function reject(): Action
    {
        return Action::make('rejectPayment')
            ->label(__('Reject payment'))
            ->color('danger')
            ->icon('heroicon-o-x-circle')
            ->modalHeading(__('Reject payment'))
            ->modalSubmitActionLabel(__('Reject payment'))
            ->modalDescription(__('The member is notified with this reason and can submit a new proof.'))
            ->schema([
                Textarea::make('admin_note')
                    ->label(__('Reason for rejection'))
                    ->required(),
            ])
            ->action(function (PaymentProof $record, array $data) {
                // A rejected proof is never allocated, so no credit is granted.
                $record->update([
                    'status' => 'rejected',
                    'admin_note' => $data['admin_note'],
                    'rejected_at' => now(),
                    'reviewed_by_id' => auth()->id(),
                ]);

                self::reportOutcome(__('Payment rejected'), self::notifyMember($record, new PaymentRejected($record)));
            })
            ->visible(fn (PaymentProof $record) => self::reviewable($record));
    }

    /**
     * A page action, not a row action: there is no payment yet. On a member's page the
     * member is pre-filled; on the payments list the treasurer picks one.
     */
    public static function record(): Action
    {
        return Action::make('recordPayment')
            ->label(__('Record payment'))
            ->color('gray')
            ->icon('heroicon-o-banknotes')
            ->modalHeading(__('Record payment'))
            ->modalSubmitActionLabel(__('Record payment'))
            ->modalDescription(__('For a member who paid without uploading a proof, such as cash. It is saved as a verified payment, a receipt is issued and the member is notified.'))
            ->fillForm(fn (?Model $record): array => ['user_id' => $record instanceof User ? $record->getKey() : null])
            ->schema([
                Select::make('user_id')
                    ->label(__('Member'))
                    ->options(fn (): array => User::orderBy('name')->get()
                        ->mapWithKeys(fn (User $user): array => [$user->id => MemberName::optionLabel($user)])
                        ->all())
                    ->searchable()
                    ->required()
                    ->live()
                    // Recording money that a waiting proof already claims would count it twice.
                    ->helperText(fn (Get $get): ?string => self::hasPendingProof($get('user_id'))
                        ? __('This member has a pending proof. If it is the same payment, verify that proof instead.')
                        : null),
                TextInput::make('amount')
                    ->label(__('Amount received'))
                    ->prefix('MYR')
                    ->numeric()
                    ->minValue(0.01)
                    ->required()
                    ->helperText(fn (Get $get): ?string => filled($get('user_id'))
                        ? __('Outstanding: MYR :amount', ['amount' => number_format(self::outstandingFor((int) $get('user_id')), 2)])
                        : null),
                Radio::make('payment_method')
                    ->label(__('Paid by'))
                    ->options(PaymentMethod::options())
                    ->rule(Rule::enum(PaymentMethod::class))
                    ->required()
                    ->inline()
                    // Says why it matters: a cash payment must not swallow a bank credit.
                    ->helperText(__('A bank transfer is matched to the bank statement when it is imported. Cash never is.')),
                Textarea::make('admin_note')
                    ->label(__('Note (optional)'))
                    ->placeholder(__('e.g. Cash at the AGM'))
                    ->helperText(__('The member can see this note.'))
                    ->rows(2),
                FileUpload::make('proof_image_path')
                    ->label(__('Proof (optional)'))
                    ->image()
                    ->disk('public')
                    ->directory('receipts')
                    ->visibility('public'),
            ])
            ->action(function (array $data, FinanceService $service) {
                // The member comes from the validated form value, never from page state.
                $payment = $service->recordPayment(
                    User::findOrFail($data['user_id']),
                    (float) $data['amount'],
                    PaymentMethod::from($data['payment_method']),
                    auth()->user(),
                    $data['admin_note'] ?? null,
                    $data['proof_image_path'] ?? null,
                );

                self::reportOutcome(__('Payment recorded'), self::notifyMember($payment, new PaymentVerified($payment)));
            })
            ->visible(fn (): bool => (bool) auth()->user()?->canManageFinance());
    }

    /**
     * The decision is already saved; a delivery failure must not undo it or hide it from
     * the admin, so it is reported and surfaced instead.
     */
    private static function notifyMember(PaymentProof $record, BaseNotification $notification): bool
    {
        return rescue(function () use ($record, $notification) {
            $record->user->notify($notification);

            return true;
        }, false);
    }

    private static function reportOutcome(string $title, bool $notified): void
    {
        Notification::make()->success()->title($title)
            ->body($notified ? __('The member has been notified.') : null)
            ->send();

        if (! $notified) {
            Notification::make()->warning()->title(__('The member could not be notified.'))->send();
        }
    }

    private static function hasPendingProof(mixed $userId): bool
    {
        return filled($userId) && PaymentProof::where('user_id', $userId)->where('status', 'pending')->exists();
    }

    private static function outstandingFor(int $userId): float
    {
        return FinanceService::outstanding(FeePeriod::forMember($userId)->get());
    }

    private static function reviewable(PaymentProof $record): bool
    {
        return $record->status === 'pending' && (bool) auth()->user()?->canManageFinance();
    }
}
