<?php

namespace App\Filament\Resources\FeePayments\Schemas;

use App\Enums\PaymentMethod;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Validation\Rule;

/**
 * A payment the treasurer recorded has no submission to edit: its amount is settled and
 * receipted. What can still be corrected is how it was paid, the note and the proof.
 */
class RecordedPaymentForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Recorded payment'))
                    ->description(__('The amount cannot be changed here. To correct it, delete this payment and record it again.'))
                    ->schema(self::detailFields())
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Shared with the Record payment action, so recording and editing ask the same questions.
     *
     * @return array<int, Component>
     */
    public static function detailFields(): array
    {
        return [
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
        ];
    }
}
