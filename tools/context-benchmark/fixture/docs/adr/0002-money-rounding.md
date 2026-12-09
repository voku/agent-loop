# ADR 0002: Rounding money

- Status: accepted
- Date: 2021-04-19

## Context

Amounts are integers in cents. Some calculations (percentages, currency conversion, metered prices) produce fractions of a cent, and different parts of the old system rounded them differently.

## Decision

When a calculation produces a fraction of a cent, round to whole cents half up (`round($value, 0, PHP_ROUND_HALF_UP)`), once, at the end of the calculation. Never round intermediate results.

## Consequences

One rule everywhere, easy to explain to support. Exceptions need their own ADR.
