<?php

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Filament\Resources\FeePayments\Pages\EditFeePayment;
use App\Models\Payment\FeePeriod;
use App\Models\Payment\PaymentProof;
use App\Models\User;
use App\Services\FinanceService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class EditRecordedPaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private User $treasurer;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('account'));
        $this->member = User::factory()->create();
        $this->treasurer = User::factory()->treasurer()->create();
        $this->actingAs($this->treasurer);
    }

    private function recorded(): PaymentProof
    {
        FeePeriod::create([
            'user_id' => $this->member->id,
            'month_date' => '2026-11-01',
            'amount_due' => 30,
            'status' => 'unpaid',
            'type' => 'regular',
        ]);

        return app(FinanceService::class)->recordPayment($this->member, 30, PaymentMethod::Cash, $this->treasurer, 'Cash');
    }

    public function test_a_recorded_payment_with_no_image_can_be_edited_and_saved(): void
    {
        $proof = $this->recorded();

        Livewire::test(EditFeePayment::class, ['record' => $proof->getRouteKey()])
            ->assertFormSet(['payment_method' => 'cash', 'admin_note' => 'Cash'])
            ->fillForm(['payment_method' => 'bank_transfer', 'admin_note' => 'Transferred on 28 Nov'])
            ->call('save')
            ->assertHasNoFormErrors();

        $proof->refresh();
        $this->assertSame(PaymentMethod::BankTransfer, $proof->payment_method);
        $this->assertSame('Transferred on 28 Nov', $proof->admin_note);
        $this->assertNull($proof->proof_image_path);
    }

    public function test_editing_a_recorded_payment_leaves_the_money_alone(): void
    {
        $proof = $this->recorded();

        Livewire::test(EditFeePayment::class, ['record' => $proof->getRouteKey()])
            // The member's submission fields are not offered: the amount is settled and receipted.
            ->assertFormFieldDoesNotExist('amount_claimed')
            ->assertFormFieldDoesNotExist('member_note')
            ->assertFormFieldDoesNotExist('user_id')
            ->fillForm(['admin_note' => 'Corrected note'])
            ->call('save')
            ->assertHasNoFormErrors();

        $proof->refresh();
        $this->assertSame('verified', $proof->status);
        $this->assertEquals(30, $proof->amount_verified);
        $this->assertEquals(30, $proof->amount_claimed);
        $this->assertSame($this->treasurer->id, $proof->reviewed_by_id);
        $this->assertSame($this->member->id, $proof->user_id);
        $this->assertSame('paid', FeePeriod::sole()->status);
    }

    public function test_how_a_recorded_payment_was_paid_stays_required_when_editing(): void
    {
        $proof = $this->recorded();

        Livewire::test(EditFeePayment::class, ['record' => $proof->getRouteKey()])
            ->fillForm(['payment_method' => null])
            ->call('save')
            ->assertHasFormErrors(['payment_method' => 'required']);

        $this->assertSame(PaymentMethod::Cash, $proof->fresh()->payment_method);
    }

    public function test_editing_a_proof_the_member_uploaded_keeps_the_submission_form(): void
    {
        $proof = PaymentProof::create([
            'user_id' => $this->member->id,
            'proof_image_path' => 'receipts/r.jpg',
            'amount_claimed' => 30,
            'status' => 'pending',
        ]);

        Livewire::test(EditFeePayment::class, ['record' => $proof->getRouteKey()])
            ->assertFormFieldExists('amount_claimed')
            ->assertFormFieldExists('member_note')
            ->assertFormFieldDoesNotExist('payment_method')
            ->assertFormFieldDoesNotExist('admin_note');
    }
}
