# ADR 0004: Billable shipping weight

- Status: accepted
- Date: 2022-06-14

## Context

Our carrier bills per started kilogram. Quoting customers by exact weight made us pay the difference on almost every parcel.

## Decision

Every weight-based shipping price uses the billable weight: the actual weight rounded up to the next full kilogram. A parcel under 1 kg is billed as 1 kg. Prices per kilogram are multiplied by the billable weight in whole kilograms; no fractions of a kilogram are priced.

## Consequences

Customers pay what the carrier charges us. Quotes are a little higher than a pure weight calculation, which support explains with the carrier's rule.
