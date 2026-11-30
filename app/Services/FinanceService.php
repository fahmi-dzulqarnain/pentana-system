<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Exceptions\PaymentNotPendingException;
use App\Models\Payment\FeePeriod;
use App\Models\Payment\PaymentAllocation;
use App\Models\Payment\PaymentProof;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class FinanceService
{
    /**
     * Verify a submitted payment proof, (re)allocate the member's funds, and issue
     * the receipt. All in one transaction, so a failure anywhere releases the number.
     *
     * $reviewer is the admin approving it; null when a bank statement import verifies it.
     */
    public function verifyAndAllocate(PaymentProof $payment, float $verifiedAmount, ?User $reviewer = null): void
    {
        DB::transaction(function () use ($payment, $verifiedAmount, $reviewer) {
            // Serialise all fund moves for this member, so another verify's allocations
            // can't land between reading $allocationIdBefore and issuing the receipt.
            $this->lockMember($payment->user_id);

            // The lock makes a double-click or a second admin wait, then see it is no longer pending.
            $status = PaymentProof::whereKey($payment->id)->lockForUpdate()->value('status');
            if ($status !== 'pending') {
                throw new PaymentNotPendingException("Payment proof {$payment->id} is not pending.");
            }

            $allocationIdBefore = (int) PaymentAllocation::max('id');

            $payment->update([
                'amount_verified' => $verifiedAmount,
                'status' => 'verified',
                'verified_at' => now(),
                'reviewed_by_id' => $reviewer?->id,
            ]);

            $this->applyAvailableFunds($payment->user);

            app(ReceiptService::class)->issueFor($payment->fresh(), $allocationIdBefore);
        });
    }

    /**
     * Record money a member paid without ever uploading a proof (cash, or a transfer the
     * treasurer saw arrive). It is created and verified in one transaction, so it is never
     * left pending and gets its allocations and receipt like any other payment.
     */
    public function recordPayment(User $member, float $amount, PaymentMethod $method, User $reviewer, ?string $note = null, ?string $proofImagePath = null): PaymentProof
    {
        return DB::transaction(function () use ($member, $amount, $method, $reviewer, $note, $proofImagePath) {
            // Member lock before the insert: the new row's foreign key takes a share lock on
            // the member, and two records upgrading that to FOR UPDATE would deadlock on Postgres.
            $this->lockMember($member->id);

            $payment = PaymentProof::create([
                'user_id' => $member->id,
                'proof_image_path' => $proofImagePath,
                'amount_claimed' => $amount,
                'payment_method' => $method,
                'admin_note' => $note,
                'status' => 'pending',
            ]);

            $this->verifyAndAllocate($payment, $amount, $reviewer);

            return $payment->fresh();
        });
    }

    /**
     * Allocate every verified-but-unspent ringgit the member has to their
     * outstanding bills - oldest bill first, drawing from the oldest proof
     * first. Whatever stays unallocated remains the member's credit, held
     * implicitly as the proof's remainder (see User::getCreditAttribute()).
     *
     * $exceptProofId leaves out a payment that is about to be deleted.
     */
    public function applyAvailableFunds(User $user, ?int $exceptProofId = null): void
    {
        DB::transaction(function () use ($user, $exceptProofId) {
            // Same member lock as verifyAndAllocate(); re-taking it in one transaction is a no-op.
            $this->lockMember($user->id);

            $periods = FeePeriod::where('user_id', $user->id)
                ->where('status', '!=', 'paid')
                ->orderBy('month_date')
                ->get();

            $proofs = PaymentProof::where('user_id', $user->id)
                ->where('status', 'verified')
                ->when($exceptProofId, fn ($query) => $query->whereKeyNot($exceptProofId))
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();

            // Track each proof's unallocated funds in integer cents to avoid float drift.
            $remaining = [];
            foreach ($proofs as $proof) {
                $remaining[$proof->id] = $this->toCents($proof->amount_verified)
                    - $this->toCents($proof->allocations()->sum('amount_allocated'));
            }

            foreach ($periods as $period) {
                $needed = $this->toCents($period->amount_due)
                    - $this->toCents($period->allocations()->sum('amount_allocated'));

                foreach ($proofs as $proof) {
                    if ($needed <= 0) {
                        break;
                    }
                    if ($remaining[$proof->id] <= 0) {
                        continue;
                    }

                    $take = min($needed, $remaining[$proof->id]);

                    PaymentAllocation::create([
                        'payment_proof_id' => $proof->id,
                        'fee_period_id' => $period->id,
                        'amount_allocated' => $take / 100,
                    ]);

                    $remaining[$proof->id] -= $take;
                    $needed -= $take;
                }

                $this->refreshStatus($period);
            }
        });
    }

    /**
     * Undo a payment before it is deleted: drop its allocations, re-derive the status of
     * every bill it had paid, then let the member's other verified payments cover them.
     * Without this the bills kept saying "paid" with nothing behind them.
     */
    public function releasePayment(PaymentProof $payment): void
    {
        DB::transaction(function () use ($payment) {
            // Member lock first, the same order verifyAndAllocate() takes it, so a delete
            // racing a verify for the same member waits instead of deadlocking.
            if ($payment->user_id) {
                $this->lockMember($payment->user_id);
            }

            $periodIds = $payment->allocations()->pluck('fee_period_id');
            $payment->allocations()->delete();

            FeePeriod::whereKey($periodIds)->get()->each(fn (FeePeriod $period) => $this->refreshStatus($period));

            if ($payment->user) {
                $this->applyAvailableFunds($payment->user, exceptProofId: $payment->id);
            }
        });
    }

    /**
     * Re-balance a bill after its amount_due changed. Money beyond the new amount is
     * released (newest allocation first) back to the payments it came from, the status
     * is re-derived, and the member's free funds then cover any bill still open - so a
     * lowered bill stops showing "partial" and a raised one draws on existing credit.
     */
    public function reconcileBill(FeePeriod $period): void
    {
        DB::transaction(function () use ($period) {
            $this->lockMember($period->user_id);

            $excess = $this->toCents($period->allocations()->sum('amount_allocated'))
                - $this->toCents($period->amount_due);

            foreach ($period->allocations()->orderByDesc('id')->get() as $allocation) {
                if ($excess <= 0) {
                    break;
                }

                $amount = $this->toCents($allocation->amount_allocated);
                if ($amount <= $excess) {
                    $allocation->delete();
                    $excess -= $amount;
                } else {
                    $allocation->update(['amount_allocated' => ($amount - $excess) / 100]);
                    $excess = 0;
                }
            }

            $this->refreshStatus($period);

            if ($period->user) {
                $this->applyAvailableFunds($period->user);
            }
        });
    }

    private function lockMember(int $userId): void
    {
        User::whereKey($userId)->lockForUpdate()->first();
    }

    private function refreshStatus(FeePeriod $period): void
    {
        $paid = $this->toCents($period->allocations()->sum('amount_allocated'));
        $due = $this->toCents($period->amount_due);
        $period->update([
            'status' => $paid >= $due ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid'),
        ]);
    }

    /**
     * Sum of unpaid remainders across a member's bills, as loaded by
     * FeePeriod::forMember() (relies on allocations_sum_amount_allocated).
     * An over-paid bill clamps to zero rather than offsetting other bills.
     */
    public static function outstanding(Collection $bills): float
    {
        return round($bills->sum(
            fn (FeePeriod $bill) => max(0, (float) $bill->amount_due - (float) $bill->allocations_sum_amount_allocated)
        ), 2);
    }

    public static function toCents($amount): int
    {
        return (int) round(((float) $amount) * 100);
    }
}
