<?php

namespace App\Models\Payment;

use App\Enums\PaymentMethod;
use App\Enums\StatementLineOutcome;
use App\Models\User;
use App\Services\FinanceService;
use App\Services\ReceiptService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

class PaymentProof extends Model
{
    protected $fillable = [
        'user_id', 'proof_image_path', 'member_note', 'amount_claimed',
        'amount_verified', 'status', 'admin_note', 'verified_at', 'rejected_at',
        'reviewed_by_id', 'payment_method',
    ];

    protected function casts(): array
    {
        return ['verified_at' => 'datetime', 'rejected_at' => 'datetime', 'payment_method' => PaymentMethod::class];
    }

    protected static function booted(): void
    {
        // Covers every delete path (admin action, bulk delete, code), not just one page.
        static::deleting(function (PaymentProof $payment) {
            app(ReceiptService::class)->voidFor($payment);
            // The credit stays in the ledger; the treasurer reviews it again.
            $payment->bankStatementLine()->update([
                'payment_proof_id' => null,
                'outcome' => StatementLineOutcome::NeedsReview,
            ]);
            app(FinanceService::class)->releasePayment($payment);
        });
    }

    /**
     * One transaction around the deleting hook and the row delete, so a failure in
     * releasePayment() (or the delete itself) also rolls back the receipt's void.
     */
    public function delete()
    {
        return DB::transaction(fn () => parent::delete());
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** The admin who verified, rejected or recorded this payment. */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_id');
    }

    /**
     * Who made the decision, for finance screens: the admin's name, or the bank statement
     * when an import verified it with nobody involved. Null when there is nothing to name.
     */
    public function reviewerLabel(): ?string
    {
        if ($this->reviewedBy) {
            return $this->reviewedBy->name;
        }

        return $this->bankStatementLine?->outcome === StatementLineOutcome::AutoVerified
            ? __('Bank statement')
            : null;
    }

    // Get the breakdown of where this money went
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    public function receipt(): HasOne
    {
        return $this->hasOne(PaymentReceipt::class);
    }

    public function bankStatementLine(): HasOne
    {
        return $this->hasOne(BankStatementLine::class);
    }

    // Helper to see which months this proof paid for
    public function paidPeriods()
    {
        return $this->hasManyThrough(
            FeePeriod::class,
            PaymentAllocation::class,
            'payment_proof_id', // Foreign key on allocations table
            'id', // Foreign key on fee_periods table
            'id', // Local key on payment_proofs table
            'fee_period_id' // Local key on allocations table
        );
    }
}
