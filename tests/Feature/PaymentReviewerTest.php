<?php

namespace Tests\Feature;

use App\Enums\StatementLineOutcome;
use App\Models\Payment\BankStatementLine;
use App\Models\Payment\PaymentProof;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentReviewerTest extends TestCase
{
    use RefreshDatabase;

    private function proof(array $attrs = []): PaymentProof
    {
        return PaymentProof::create($attrs + [
            'user_id' => User::factory()->create()->id,
            'proof_image_path' => 'receipts/r.jpg',
            'amount_claimed' => 30,
            'status' => 'verified',
        ]);
    }

    public function test_a_proof_can_have_no_image(): void
    {
        $proof = $this->proof(['proof_image_path' => null]);

        $this->assertNull($proof->fresh()->proof_image_path);
    }

    public function test_reviewer_label_is_the_reviewers_name(): void
    {
        $treasurer = User::factory()->treasurer()->create(['name' => 'Siti Treasurer']);
        $proof = $this->proof(['reviewed_by_id' => $treasurer->id]);

        $this->assertTrue($proof->fresh()->reviewedBy->is($treasurer));
        $this->assertSame('Siti Treasurer', $proof->fresh()->reviewerLabel());
    }

    public function test_reviewer_label_names_the_bank_statement_for_an_auto_verified_proof(): void
    {
        $proof = $this->proof();
        BankStatementLine::factory()->create([
            'user_id' => $proof->user_id,
            'payment_proof_id' => $proof->id,
            'outcome' => StatementLineOutcome::AutoVerified,
        ]);

        $this->assertSame('Bank statement', $proof->fresh()->reviewerLabel());
    }

    public function test_a_proof_nobody_reviewed_has_no_reviewer_label(): void
    {
        $this->assertNull($this->proof(['status' => 'pending'])->reviewerLabel());
    }

    public function test_deleting_the_reviewer_keeps_the_payment(): void
    {
        $treasurer = User::factory()->treasurer()->create();
        $proof = $this->proof(['reviewed_by_id' => $treasurer->id]);

        $treasurer->delete();

        $this->assertNotNull($proof->fresh());
        $this->assertNull($proof->fresh()->reviewed_by_id);
        $this->assertNull($proof->fresh()->reviewerLabel());
    }
}
