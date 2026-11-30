<?php

namespace Tests\Feature;

use App\Filament\Resources\FeePayments\Pages\ListFeePayments;
use App\Filament\Resources\FeePayments\Pages\ViewFeePayment;
use App\Models\Payment\PaymentProof;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class ViewFeePaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_receipt_thumbnail_is_clickable_with_a_view_action(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('receipts/test.jpg', 'fake-image-bytes');

        $admin = User::factory()->treasurer()->create();
        $member = User::factory()->create();
        $proof = PaymentProof::create([
            'user_id' => $member->id,
            'proof_image_path' => 'receipts/test.jpg',
            'amount_claimed' => 20,
            'status' => 'pending',
        ]);

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('account'));

        Livewire::test(ViewFeePayment::class, ['record' => $proof->getKey()])
            ->assertSuccessful()
            ->assertSee('receipts/test.jpg')                            // thumbnail rendered
            ->assertSee('object-fit:contain', false)                    // whole receipt visible, not cropped (inline style)
            ->assertInfolistActionExists('proof_image_path', 'viewReceipt') // click opens the modal action
            // "View proof", not "View receipt": this opens the member's bank slip, not the issued receipt PDF.
            ->assertActionHasLabel(TestAction::make('viewReceipt')->schemaComponent('proof_image_path', 'infolist'), 'View proof');
    }

    public function test_receipt_modal_renders_the_full_image_and_zoom_link(): void
    {
        $html = view('filament.infolists.receipt-modal', [
            'url' => '/storage/receipts/test.jpg',
        ])->render();

        $this->assertStringContainsString('/storage/receipts/test.jpg', $html);
        $this->assertStringContainsString('Open original', $html);
    }

    private function reviewedProof(string $status, ?string $image = 'receipts/test.jpg', array $extra = []): PaymentProof
    {
        Filament::setCurrentPanel(Filament::getPanel('account'));

        return PaymentProof::create($extra + [
            'user_id' => User::factory()->create(['name' => 'Banmathi'])->id,
            'proof_image_path' => $image,
            'amount_claimed' => 30,
            'amount_verified' => $status === 'verified' ? 30 : null,
            'status' => $status,
            'reviewed_by_id' => User::factory()->treasurer()->create(['name' => 'Siti Treasurer'])->id,
        ]);
    }

    public function test_finance_users_see_who_approved_a_payment(): void
    {
        $proof = $this->reviewedProof('verified');
        $this->actingAs(User::factory()->treasurer()->create());

        Livewire::test(ViewFeePayment::class, ['record' => $proof->getKey()])
            ->assertSee('Approved by')
            ->assertSee('Siti Treasurer')
            ->assertDontSee('Rejected by');
    }

    public function test_finance_users_see_who_rejected_a_payment(): void
    {
        $proof = $this->reviewedProof('rejected', extra: ['admin_note' => 'Unreadable']);
        $this->actingAs(User::factory()->treasurer()->create());

        Livewire::test(ViewFeePayment::class, ['record' => $proof->getKey()])
            ->assertSee('Rejected by')
            ->assertSee('Siti Treasurer')
            ->assertSee('Reason for rejection')
            ->assertDontSee('Approved by');
    }

    public function test_a_pending_payment_names_no_reviewer(): void
    {
        $proof = $this->reviewedProof('pending', extra: ['reviewed_by_id' => null]);
        $this->actingAs(User::factory()->treasurer()->create());

        Livewire::test(ViewFeePayment::class, ['record' => $proof->getKey()])
            ->assertDontSee('Approved by')
            ->assertDontSee('Rejected by');
    }

    public function test_the_member_does_not_see_who_approved_their_payment(): void
    {
        $proof = $this->reviewedProof('verified');
        $this->actingAs($proof->user);

        Livewire::test(ViewFeePayment::class, ['record' => $proof->getKey()])
            ->assertSuccessful()
            ->assertDontSee('Approved by')
            ->assertDontSee('Siti Treasurer');
    }

    public function test_a_payment_recorded_without_a_proof_says_so_and_shows_the_note(): void
    {
        $proof = $this->reviewedProof('verified', image: null, extra: ['admin_note' => 'Paid at the AGM', 'payment_method' => 'cash']);

        foreach ([User::factory()->treasurer()->create(), $proof->user] as $viewer) {
            $this->actingAs($viewer);

            Livewire::test(ViewFeePayment::class, ['record' => $proof->getKey()])
                ->assertSuccessful()
                ->assertSee('No proof was uploaded')
                ->assertSee('Admin note')
                ->assertSee('Paid at the AGM')
                ->assertSee('Paid by')
                ->assertSee('Cash')
                ->assertDontSee('Reason for rejection')
                ->assertDontSee('object-fit:contain', false);
        }
    }

    public function test_the_payments_list_shows_the_reviewer_to_finance_users_only(): void
    {
        $proof = $this->reviewedProof('verified');

        $this->actingAs(User::factory()->treasurer()->create());
        Livewire::test(ListFeePayments::class)
            ->filterTable('status', 'verified')
            ->assertTableColumnVisible('reviewer')
            ->assertTableColumnStateSet('reviewer', 'Siti Treasurer', $proof);

        $this->actingAs($proof->user);
        Livewire::test(ListFeePayments::class)
            ->assertTableColumnHidden('reviewer')
            ->assertDontSee('Siti Treasurer');
    }
}
