# Record Payment Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let a finance user record a payment for a member who never uploaded a proof, and stamp who approved or rejected every payment.

**Architecture:** A recorded payment is an ordinary `payment_proofs` row created and verified in one transaction through `FinanceService::verifyAndAllocate()`, so allocation, credit, receipts and bank confirmation are untouched. The reviewer is one nullable FK on the proof, stamped by every decision path.

**Tech Stack:** Laravel 12, Filament 5 (single `account` panel), PHPUnit on SQLite (prod is Postgres/Supabase).

**Spec:** `docs/superpowers/specs/2026-11-30-record-payment-design.md`

## Global Constraints

- Only `User::canManageFinance()` may record, verify or reject. Never trust a Livewire prop for the member: resolve it from the validated form value.
- No queue: the member notification is sent inline, and its failure never undoes the payment (keep `notifyMember()`'s `rescue`).
- Money in integer cents (`FinanceService::toCents()`).
- Never run `php artisan migrate` from this checkout: `.env` points at the production Supabase.
- Every new `__()` string gets a Malay (`lang/ms.json`) and Indonesian (`lang/id.json`) entry; `TranslationCompletenessTest` enforces it.
- Members, the receipt PDF and the API never show the approver.

## Review Focus

- Member with no unpaid bills: the whole amount becomes credit and a receipt is still issued. Task 2.
- Member who already has a pending proof: the form warns, so the same money is not counted twice. Task 3.
- An admin who is not a finance user cannot see or call the action. Task 3.
- A payment with no image: the payment page renders for the member and for the treasurer. Task 4.
- The approver's account is later deleted: the payment survives with no approver. Task 1.

---

### Task 1: Storage and model

**Files:**
- Create: `database/migrations/2026_11_30_000001_add_reviewer_to_payment_proofs_table.php`
- Modify: `app/Models/Payment/PaymentProof.php`
- Test: `tests/Feature/PaymentReviewerTest.php`

**Interfaces — Produces:**
- Column `payment_proofs.reviewed_by_id` (nullable FK `users`, `nullOnDelete`); `proof_image_path` nullable.
- `PaymentProof::reviewedBy(): BelongsTo` (User), `reviewed_by_id` fillable.
- `PaymentProof::reviewerLabel(): ?string`: the reviewer's name; `__('Bank statement')` when there is no reviewer and the linked statement line's outcome is `StatementLineOutcome::AutoVerified`; otherwise null.

- [ ] Failing tests: `test_a_proof_can_have_no_image`, `test_reviewer_label_is_the_reviewers_name`, `test_reviewer_label_names_the_bank_statement_for_an_auto_verified_proof`, `test_deleting_the_reviewer_keeps_the_payment` (label becomes null, proof still exists).
- [ ] Run `php artisan test --filter=PaymentReviewerTest`, expect failures on the missing column.
- [ ] Migration and model.
- [ ] Tests pass. Commit `feat(payments): store who reviewed a payment`.

### Task 2: Service

**Files:**
- Modify: `app/Services/FinanceService.php`, `app/Filament/Resources/FeePayments/Actions/PaymentReviewActions.php`
- Test: `tests/Feature/RecordPaymentTest.php`, `tests/Feature/PaymentVerificationTest.php`

**Interfaces — Produces:**
- `FinanceService::verifyAndAllocate(PaymentProof $payment, float $verifiedAmount, ?User $reviewer = null): void` stamps `reviewed_by_id` (null from the statement matcher).
- `FinanceService::recordPayment(User $member, float $amount, User $reviewer, ?string $note = null, ?string $proofImagePath = null): PaymentProof` returns the fresh verified proof.

- [ ] Failing tests in `RecordPaymentTest`:
  - `test_recording_pays_the_oldest_bills_and_issues_a_receipt`: two unpaid MYR 30 bills, record 45 → proof `verified`, `amount_claimed` and `amount_verified` 45, `proof_image_path` null, `reviewed_by_id` the treasurer, `admin_note` the note, bills `paid` and `partial`, one `PaymentReceipt` with `amount_received` 45.00.
  - `test_recording_for_a_member_with_no_bills_becomes_credit`: record 50 → `$member->credit` 50.0, receipt `credit_added` 50.00.
- [ ] Failing tests in `PaymentVerificationTest`: verifying and rejecting from the page stamp `reviewed_by_id` with the acting treasurer.
- [ ] Implement; the Verify action passes `auth()->user()`, Reject writes `reviewed_by_id`.
- [ ] Tests pass, plus `--filter=StatementMatcher` still green. Commit `feat(payments): record a payment for a member and stamp the reviewer`.

### Task 3: Record payment action

**Files:**
- Modify: `app/Filament/Resources/FeePayments/Actions/PaymentReviewActions.php`, `app/Filament/Resources/FeePayments/Pages/ListFeePayments.php`, `app/Filament/Resources/Users/Pages/ViewUser.php`, `lang/ms.json`, `lang/id.json`
- Test: `tests/Feature/RecordPaymentTest.php`

**Interfaces — Produces:** `PaymentReviewActions::record(): Action`, name `recordPayment`, label "Record payment". Form fields: `user_id` (searchable select of all members, pre-filled when the page record is a `User`), `amount` (numeric, min 0.01, required), `admin_note` (optional), `proof_image_path` (optional image, disk `public`, directory `receipts`). The member select carries a hint when that member has pending proofs; the amount field shows the member's outstanding total. Success notification "Payment recorded"; the member gets `PaymentVerified`.

- [ ] Failing tests:
  - `test_treasurer_records_a_payment_from_the_payments_list`: call `recordPayment` on `ListFeePayments` with member and amount 30 → notified "Payment recorded", verified proof exists, `PaymentVerified` sent to the member (`Notification::fake()`).
  - `test_record_payment_on_a_members_page_prefills_the_member`: on `ViewUser`, `mountAction('recordPayment')` then assert the action data has that member's id.
  - `test_amount_must_be_positive`: amount 0 → action error on `amount`, no proof created.
  - `test_plain_admins_and_members_cannot_record_a_payment`: action hidden on `ListFeePayments` for an admin without finance rights and for a member.
  - `test_the_form_warns_about_a_pending_proof`: member with a pending proof → mounting with that member shows "pending proof".
- [ ] Implement, add translations. Run `--filter='RecordPaymentTest|TranslationCompleteness'`.
- [ ] Commit `feat(payments): Record payment action for finance users`.

### Task 4: Show the approver

**Files:**
- Modify: `app/Filament/Resources/FeePayments/Pages/ViewFeePayment.php`, `app/Filament/Resources/FeePayments/Tables/FeePaymentsTable.php`, `lang/ms.json`, `lang/id.json`
- Test: `tests/Feature/ViewFeePaymentTest.php`, `tests/Feature/RecordPaymentTest.php`

- [ ] Failing tests:
  - Treasurer sees "Approved by" and the approver's name on a verified payment, "Rejected by" on a rejected one.
  - The member who owns the payment sees neither label nor the approver's name.
  - A payment without an image renders for both, shows "No proof was uploaded", has no `viewReceipt` image, and shows the admin note.
  - The payments list shows a "Reviewed by" column to a treasurer and not to a member.
- [ ] Implement: `reviewer` entry (finance only, hidden while pending or when the label is null), image entry visible only when a path exists, `admin_note` labelled "Reason for rejection" when rejected and "Admin note" otherwise, table column eager-loading `reviewedBy` and `bankStatementLine`.
- [ ] Full suite `php artisan test` and `vendor/bin/pint --dirty`. Commit `feat(payments): show who approved a payment to finance users`.
