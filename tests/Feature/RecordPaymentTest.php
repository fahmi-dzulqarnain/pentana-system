<?php

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Filament\Resources\FeePayments\Actions\PaymentReviewActions;
use App\Filament\Resources\FeePayments\Pages\ListFeePayments;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Models\Payment\FeePeriod;
use App\Models\Payment\PaymentProof;
use App\Models\Payment\PaymentReceipt;
use App\Models\User;
use App\Notifications\PaymentVerified;
use App\Services\FinanceService;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use RuntimeException;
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

    /** The helper text rendered under a form field ('' when there is none). */
    private function hint(Field $field): string
    {
        return (string) $field->getChildSchema(Field::BELOW_CONTENT_SCHEMA_KEY)?->toHtml();
    }

    public function test_recording_pays_the_oldest_bills_and_issues_a_receipt(): void
    {
        $october = $this->bill('2026-10-01');
        $november = $this->bill('2026-11-01');

        $proof = app(FinanceService::class)->recordPayment($this->member, 45, PaymentMethod::Cash, $this->treasurer, 'Cash at the AGM');

        $this->assertSame('verified', $proof->status);
        $this->assertEquals(45, $proof->amount_claimed);
        $this->assertEquals(45, $proof->amount_verified);
        $this->assertNull($proof->proof_image_path);
        $this->assertSame($this->treasurer->id, $proof->reviewed_by_id);
        $this->assertSame('Cash at the AGM', $proof->admin_note);
        $this->assertSame(PaymentMethod::Cash, $proof->payment_method);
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
        $proof = app(FinanceService::class)->recordPayment($this->member, 50, PaymentMethod::Cash, $this->treasurer);

        $this->assertSame(50.0, (float) $this->member->fresh()->credit);
        $this->assertSame('50.00', $proof->receipt->credit_added);
        $this->assertNull($proof->admin_note);
    }

    public function test_a_recorded_payment_keeps_its_proof_image_when_one_is_attached(): void
    {
        $proof = app(FinanceService::class)->recordPayment($this->member, 30, PaymentMethod::BankTransfer, $this->treasurer, null, 'receipts/slip.jpg');

        $this->assertSame('receipts/slip.jpg', $proof->proof_image_path);
        $this->assertSame(PaymentMethod::BankTransfer, $proof->payment_method);
    }

    public function test_treasurer_records_a_payment_from_the_payments_list(): void
    {
        Notification::fake();
        $this->bill('2026-11-01');
        $this->actingAs($this->treasurer);

        Livewire::test(ListFeePayments::class)
            ->assertActionVisible('recordPayment')
            ->callAction('recordPayment', data: [
                'user_id' => $this->member->id,
                'amount' => 30,
                'payment_method' => 'cash',
                'admin_note' => 'Cash at the AGM',
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Payment recorded');

        $proof = PaymentProof::sole();
        $this->assertSame('verified', $proof->status);
        $this->assertSame($this->member->id, $proof->user_id);
        $this->assertEquals(30, $proof->amount_verified);
        $this->assertSame($this->treasurer->id, $proof->reviewed_by_id);
        $this->assertSame('Cash at the AGM', $proof->admin_note);
        $this->assertSame(PaymentMethod::Cash, $proof->payment_method);
        Notification::assertSentTo($this->member, PaymentVerified::class);
    }

    public function test_the_button_the_modal_heading_and_its_submit_button_share_one_wording(): void
    {
        foreach (['en' => 'Record payment', 'ms' => 'Rekod bayaran', 'id' => 'Catat pembayaran'] as $locale => $wording) {
            app()->setLocale($locale);
            $action = PaymentReviewActions::record();

            $this->assertSame($wording, $action->getLabel());
            $this->assertSame($wording, $action->getModalHeading());
            $this->assertSame($wording, $action->getModalSubmitActionLabel());
        }
    }

    public function test_record_payment_on_a_members_page_prefills_the_member(): void
    {
        Notification::fake();
        $this->actingAs($this->treasurer);

        Livewire::test(ViewUser::class, ['record' => $this->member->getKey()])
            ->mountAction('recordPayment')
            ->assertActionDataSet(['user_id' => $this->member->id])
            ->setActionData(['amount' => 20, 'payment_method' => 'bank_transfer'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame($this->member->id, PaymentProof::sole()->user_id);
    }

    public function test_amount_must_be_positive(): void
    {
        $this->actingAs($this->treasurer);

        Livewire::test(ListFeePayments::class)
            ->callAction('recordPayment', data: ['user_id' => $this->member->id, 'amount' => 0, 'payment_method' => 'cash'])
            ->assertHasActionErrors(['amount']);

        $this->assertSame(0, PaymentProof::count());
    }

    public function test_the_member_must_exist(): void
    {
        $this->actingAs($this->treasurer);

        Livewire::test(ListFeePayments::class)
            ->callAction('recordPayment', data: ['user_id' => 999999, 'amount' => 30, 'payment_method' => 'cash'])
            ->assertHasActionErrors(['user_id']);

        $this->assertSame(0, PaymentProof::count());
    }

    public function test_plain_admins_and_members_cannot_record_a_payment(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Livewire::test(ListFeePayments::class)->assertActionHidden('recordPayment');

        $this->actingAs($this->member);
        Livewire::test(ListFeePayments::class)->assertActionHidden('recordPayment');
    }

    public function test_the_form_warns_about_a_pending_proof(): void
    {
        PaymentProof::create([
            'user_id' => $this->member->id,
            'proof_image_path' => 'receipts/r.jpg',
            'amount_claimed' => 30,
            'status' => 'pending',
        ]);
        $this->actingAs($this->treasurer);

        Livewire::test(ViewUser::class, ['record' => $this->member->getKey()])
            ->mountAction('recordPayment')
            ->assertFormFieldExists('user_id', checkFieldUsing: fn (Select $field): bool => str_contains($this->hint($field), 'has a pending proof'));

        // Nobody else's pending proof triggers it.
        Livewire::test(ViewUser::class, ['record' => $this->treasurer->getKey()])
            ->mountAction('recordPayment')
            ->assertFormFieldExists('user_id', checkFieldUsing: fn (Select $field): bool => $this->hint($field) === '');
    }

    public function test_the_form_shows_what_the_member_still_owes(): void
    {
        $this->bill('2026-10-01');
        $this->bill('2026-11-01');
        $this->actingAs($this->treasurer);

        Livewire::test(ViewUser::class, ['record' => $this->member->getKey()])
            ->mountAction('recordPayment')
            ->assertFormFieldExists('amount', checkFieldUsing: fn (TextInput $field): bool => str_contains($this->hint($field), 'Outstanding: MYR 60.00'));
    }

    public function test_a_failed_notification_does_not_undo_the_payment(): void
    {
        $this->mock(Dispatcher::class)->shouldReceive('send')->andThrow(new RuntimeException('mail down'));
        $this->actingAs($this->treasurer);

        Livewire::test(ListFeePayments::class)
            ->callAction('recordPayment', data: ['user_id' => $this->member->id, 'amount' => 30, 'payment_method' => 'cash'])
            // assertNotified consumes the flashed notifications, so only the warning is checked.
            ->assertNotified('The member could not be notified.');

        $this->assertSame('verified', PaymentProof::sole()->status);
    }

    public function test_how_it_was_paid_must_be_chosen(): void
    {
        $this->actingAs($this->treasurer);

        Livewire::test(ListFeePayments::class)
            ->callAction('recordPayment', data: ['user_id' => $this->member->id, 'amount' => 30])
            ->assertHasActionErrors(['payment_method' => 'required']);

        Livewire::test(ListFeePayments::class)
            ->callAction('recordPayment', data: ['user_id' => $this->member->id, 'amount' => 30, 'payment_method' => 'cheque'])
            ->assertHasActionErrors(['payment_method']);

        $this->assertSame(0, PaymentProof::count());
    }

    public function test_the_form_says_the_member_can_see_the_note(): void
    {
        $this->actingAs($this->treasurer);

        Livewire::test(ListFeePayments::class)
            ->mountAction('recordPayment')
            ->assertFormFieldExists('admin_note', checkFieldUsing: fn (Textarea $field): bool => str_contains($this->hint($field), 'The member can see this note.'));
    }

    public function test_a_plain_admin_cannot_record_a_payment_from_a_members_page(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        Livewire::test(ViewUser::class, ['record' => $this->member->getKey()])
            ->assertActionHidden('recordPayment')
            // Straight to Livewire, as a tampered request would: the test helpers refuse a hidden action themselves.
            ->call('mountAction', 'recordPayment', ['user_id' => $this->member->id, 'amount' => 30, 'payment_method' => 'cash'])
            ->assertSet('mountedActions', [])
            ->call('callMountedAction');

        $this->assertSame(0, PaymentProof::count());
    }
}
