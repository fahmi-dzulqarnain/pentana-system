<?php

namespace App\Filament\Resources\FeePayments\Pages;

use App\Filament\Resources\FeePayments\FeePaymentResource;
use App\Filament\Resources\FeePayments\Schemas\RecordedPaymentForm;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;

class EditFeePayment extends EditRecord
{
    protected static string $resource = FeePaymentResource::class;

    // The resource's form is the member's submission (amount, required proof). A payment the
    // treasurer recorded has neither to give, so it gets its own form.
    public function form(Schema $schema): Schema
    {
        return $this->getRecord()->payment_method !== null
            ? RecordedPaymentForm::configure($schema)
            : parent::form($schema);
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
