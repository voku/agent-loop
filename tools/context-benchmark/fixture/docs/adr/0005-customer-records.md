# ADR 0005: Customer records

- Status: accepted
- Date: 2022-11-03

## Context

Support edited customer records directly, and we could not tell later which address an order had been shipped to.

## Decision

`Customer` is an immutable snapshot. A change creates a new version; orders reference the version that was current when they were placed.

## Consequences

Storage grows with every change. Address history is available for support and for disputes.
