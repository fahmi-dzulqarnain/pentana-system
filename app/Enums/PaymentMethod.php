<?php

namespace App\Enums;

/**
 * How money a treasurer recorded reached the club. Only set on recorded payments;
 * a proof the member uploaded is always a bank transfer and leaves this null.
 */
enum PaymentMethod: string
{
    case Cash = 'cash';
    case BankTransfer = 'bank_transfer';

    public function label(): string
    {
        return match ($this) {
            self::Cash => __('Cash'),
            self::BankTransfer => __('Bank transfer'),
        };
    }

    /** @return array<string, string> value => label */
    public static function options(): array
    {
        return array_column(array_map(fn (self $method) => [$method->value, $method->label()], self::cases()), 1, 0);
    }
}
