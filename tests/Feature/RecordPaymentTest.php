<?php

namespace Tests\Feature;

use App\Models\Payment\FeePeriod;
use App\Models\Payment\PaymentReceipt;
use App\Models\User;
use App\Services\FinanceService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecordPaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private User $treasurer;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('account'));
        $this->member = User::factory()->create(['name' => 'Banmathi']);
        $this->treasurer = User::factory()->treasurer()->create(['name' => 'Siti Treasurer']);
    }

    private function bill(string $monthDate, float $amount = 30): FeePeriod
    {
        return FeePeriod::create([
            'user_id' => $this->member->id,
            'month_date' => $monthDate,
            'amount_due' => $amount,
            'status' => 'unpaid',
            'type' => 'regular',
        ]);
    }

    public function test_recording_pays_the_oldest_bills_and_issues_a_receipt(): void
    {
        $october = $this->bill('2026-10-01');
        $november = $this->bill('2026-11-01');

        $proof = app(FinanceService::class)->recordPayment($this->member, 45, $this->treasurer, 'Cash at the AGM');

        $this->assertSame('verified', $proof->status);
        $this->assertEquals(45, $proof->amount_claimed);
        $this->assertEquals(45, $proof->amount_verified);
        $this->assertNull($proof->proof_image_path);
        $this->assertSame($this->treasurer->id, $proof->reviewed_by_id);
        $this->assertSame('Cash at the AGM', $proof->admin_note);
        $this->assertNotNull($proof->verified_at);
        $this->assertSame($this->member->id, $proof->user_id);

        $this->assertSame('paid', $october->fresh()->status);
        $this->assertSame('partial', $november->fresh()->status);

        $receipt = PaymentReceipt::sole();
        $this->assertSame($proof->id, $receipt->payment_proof_id);
        $this->assertSame('45.00', $receipt->amount_received);
    }

    public function test_recording_for_a_member_with_no_bills_becomes_credit(): void
    {
        $proof = app(FinanceService::class)->recordPayment($this->member, 50, $this->treasurer);

        $this->assertSame(50.0, (float) $this->member->fresh()->credit);
        $this->assertSame('50.00', $proof->receipt->credit_added);
        $this->assertNull($proof->admin_note);
    }

    public function test_a_recorded_payment_keeps_its_proof_image_when_one_is_attached(): void
    {
        $proof = app(FinanceService::class)->recordPayment($this->member, 30, $this->treasurer, null, 'receipts/slip.jpg');

        $this->assertSame('receipts/slip.jpg', $proof->proof_image_path);
    }
}
