<?php

namespace App\Filament\Resources\FeePayments\Tables;

use App\Filament\Resources\FeePayments\Actions\PaymentReviewActions;
use App\Filament\Resources\FeePayments\FeePaymentResource;
use App\Filament\Support\MemberName;
use App\Models\Payment\PaymentProof;
use App\Support\StatusLabel;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class FeePaymentsTable
{
    public static function configure(Table $table): Table
    {
        $canManageFinance = fn (): bool => (bool) auth()->user()?->canManageFinance();

        return $table
            ->columns([
                MemberName::column('user'),
                TextColumn::make('amount_claimed')->money('MYR'),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state): string => self::statusColor($state))
                    ->formatStateUsing(fn (string $state): string => StatusLabel::for($state)),
                TextColumn::make('created_at')
                    ->label(__('Submitted'))
                    ->dateTime()
                    ->sortable(),
                // Who verified, rejected or recorded it. Never shown to members.
                TextColumn::make('reviewer')
                    ->label(__('Reviewed by'))
                    ->state(fn (PaymentProof $record): ?string => $record->reviewerLabel())
                    ->placeholder('—')
                    ->visible($canManageFinance)
                    ->toggleable(),
            ])
            ->modifyQueryUsing(fn ($query) => $query->with(['reviewedBy', 'bankStatementLine']))
            // Admins work the queue oldest first; members see their latest submission first.
            ->defaultSort('created_at', fn () => $canManageFinance() ? 'asc' : 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->options(StatusLabel::options(['pending', 'verified', 'rejected']))
                    ->default(fn () => $canManageFinance() ? 'pending' : null),
            ])
            // Opening a payment means reviewing its proof, so a row leads to the view page, not the edit form.
            ->recordUrl(fn ($record) => FeePaymentResource::getUrl('view', ['record' => $record]))
            ->recordActions([
                ViewAction::make(),
                // Verify and Reject sit behind a menu so a decision is never one stray click away.
                ActionGroup::make([
                    PaymentReviewActions::verify(),
                    PaymentReviewActions::reject(),
                    EditAction::make(),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function statusColor(string $state): string
    {
        return match ($state) {
            'pending' => 'warning',
            'verified' => 'success',
            'rejected' => 'danger',
            default => 'gray',
        };
    }
}
