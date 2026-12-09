# ADR 0001: Readonly value objects

- Status: accepted
- Date: 2021-03-02

## Context

The old monolith passed associative arrays between modules. Typos in keys and silently missing fields caused several billing errors.

## Decision

Data that crosses a module boundary is a `final` class with readonly promoted properties. Collections are lists of such objects. Services keep their own mutable state private and expose it through methods.

## Consequences

More small classes. Static analysis can check every access, and a renamed field fails loudly.
