# ADR 0006: Rounding invoice lines

- Status: accepted
- Date: 2024-02-20
- Supersedes: ADR 0002, for invoice lines only

## Context

Metered products (data volume, API calls) have unit prices in tenths of a cent. Our tax auditor found that rounding every invoice line half up systematically overstated the invoiced VAT on large accounts with many small lines.

## Decision

The total of an invoice line is rounded to whole cents **half to even** (banker's rounding, `PHP_ROUND_HALF_EVEN`), once, after multiplying quantity and unit price. ADR 0002 (half up) still applies to every other calculation.

## Consequences

An invoice line of 2.5 cents is invoiced as 2 cents, one of 3.5 cents as 4 cents. Support has a macro that explains this to customers who recompute their invoice.
