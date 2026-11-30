<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_proofs', function (Blueprint $table) {
            // A treasurer can record a payment the member never uploaded a proof for (cash, say).
            $table->string('proof_image_path')->nullable()->change();

            // Who verified, rejected or recorded it. Null for a bank-statement auto-verify,
            // and for anything reviewed before this column existed.
            $table->foreignId('reviewed_by_id')->nullable()->after('rejected_at')
                ->constrained('users')->nullOnDelete();

            // PaymentMethod, for a recorded payment only. Cash never appears on a bank
            // statement, so the statement matcher must not pair it with a bank credit.
            $table->string('payment_method')->nullable()->after('reviewed_by_id');
        });
    }

    public function down(): void
    {
        // proof_image_path stays nullable: recorded payments without an image may exist by now.
        Schema::table('payment_proofs', function (Blueprint $table) {
            $table->dropColumn('payment_method');
            $table->dropConstrainedForeignId('reviewed_by_id');
        });
    }
};
