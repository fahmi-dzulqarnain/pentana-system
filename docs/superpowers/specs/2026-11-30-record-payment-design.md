# Record a payment without a proof, and stamp who approved — design

Date: 2026-11-30 · Status: approved

## Intent

A payment only exists once the member uploads a proof, and `Verify` works on that proof. A
member who pays cash, or transfers and never uploads, cannot be marked as paid at all. And
nothing records which admin approved a payment.

## Goals

- A finance user (treasurer or super-admin, `User::canManageFinance()`) can **record a
  payment** for any member: member, amount received, optional note, optional proof image.
- It is a normal verified payment: bills are allocated oldest first, surplus becomes credit,
  a receipt number is issued, and the member gets the usual "Payment verified" email/push.
- Every decision stamps **who made it** on the payment: Record payment, Verify and Reject.
- Finance users see "Approved by / Rejected by <name>" on the payment page and in a column
  on the payments list.

## Non-goals

- Members, the receipt PDF and the mobile API do not show the approver.
- No backfill: payments reviewed before this ships have no approver.
- No "mark this bill paid" flag on a bill, and no waiver.
- No mobile app changes. `proof_image_url` is already optional in the API and both apps.
- No linking of a recorded payment to a bank statement line by hand. A later statement
  import still confirms a recorded **bank transfer** automatically, as it does for
  hand-verified proofs.

## Anti-goals

- Counting the same money twice. The form warns when the chosen member already has a
  pending proof, so the treasurer verifies that instead of recording a second payment.

## Approaches

1. **Record a verified payment through the existing verify path (chosen).** Create the
   `payment_proofs` row and call `FinanceService::verifyAndAllocate()` in one transaction.
   Allocation, credit, receipts, the finance summary and bank confirmation all keep working
   because they already read verified proofs.
2. **A "paid" flag set directly on the bill.** Rejected: `FinanceService::refreshStatus()`
   re-derives bill status from allocations, so the flag would be overwritten, and the money
   would never appear as income or on a receipt.
3. **Only stamp the approver on the existing Verify.** Rejected by the user: it does not
   cover members who never upload a proof.

## Design

- `payment_proofs.proof_image_path` becomes nullable. New `payment_proofs.reviewed_by_id`
  (nullable FK to `users`, null on delete).
- `FinanceService::verifyAndAllocate()` takes the reviewer and stamps it. New
  `FinanceService::recordPayment()` creates the proof (`amount_claimed` = amount received,
  `admin_note` = the note) and verifies it in the same transaction.
- `PaymentReviewActions::record()` is the Filament action, shown on the Fee Payments list
  header and on a member's page (member pre-filled). Reject stamps the reviewer too.
- Bank-statement auto-verification has no person: `reviewed_by_id` stays null and the
  screens show "Bank statement".
- The payment page hides the proof image when there is none and says so, and shows the
  admin's note.

## Amendment after review (2026-11-30)

The record form asks how the money was paid, **Cash** or **Bank transfer**, stored in
`payment_proofs.payment_method` (null for proofs members upload). Cash is excluded from
`StatementMatcher::confirmable()`. Without this, a recorded cash payment was confirmed by
an unrelated bank credit of the same amount from the same member, and that transfer then
never got credited. The form also says the note is visible to the member.

## Left to the builder

Wording of labels and hints, and their Malay and Indonesian translations.
