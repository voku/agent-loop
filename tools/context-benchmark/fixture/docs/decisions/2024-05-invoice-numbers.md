# Invoice numbers (decision note, May 2024)

Participants: finance, billing developers, external tax adviser.

## Background

Invoice numbers are issued per calendar year as `YYYY-NNNN` by `InvoiceNumberSequence`. During the audit of 2023 the tax adviser asked how a gap in the sequence is explained.

## Decision

- A cancelled invoice keeps its number. The number stays in the list of issued numbers and is marked as cancelled; the cancellation itself is documented by a credit note.
- A number is never reused or reissued, not even when the cancelled invoice was the last one issued. Every number of a year must be accounted for.
- Only numbers that were actually issued can be cancelled.

## Follow-up

Billing will add cancellation to `InvoiceNumberSequence` when the credit-note feature is built.
