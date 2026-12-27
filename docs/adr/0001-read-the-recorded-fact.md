# 0001: Record a fact when it happens and read that record later

Status: proposed. It is accepted when a maintainer merges it.

## Context

A Run records what happened: a stage result is accepted, a person answers a question, a check fails. Later code needs one of these facts again. In two places the fact was not kept where the reader needed it, so the reader worked it out again:

| What happened | Findings |
| --- | --- |
| `ExecutionStateStore` read the evidence files of all earlier failures again to see whether they were the same failure. One damaged file changed the count from 2 to 5, so the run did not stop for a person after three equal failures. | `finding.2026-12-08.1a65db` |
| `ExecutionGateway` worked out from the history of the Run what kind of question a person had answered, to choose the heading above the answer. The kind was known when the answer was stored. | `finding.2026-12-04.f8464c`, `finding.2026-12-04.0ba806` |

The tests were green both times, because both ways give the same answer until a file is damaged or the two rules drift apart.

## Decision

The code that accepts a fact records it. Later readers use that record.

- Record the value at the moment it is accepted, next to what it belongs to.
- Counting or comparing recorded values is fine. Reading the evidence files again to find out what a value was is not.
- When the record is missing or cannot be read, the value is unknown. An unknown value equals nothing.
- For data from before the record existed, a reader may still work the value out. A comment says so, and it happens only when the record is absent.

## Why this is an ADR and not a check

Whether code works out something that should have been recorded depends on what the code means. A PHPStan rule cannot see that, and a test can only protect a place that somebody already knows. The tests named in the rule protect the two places that were corrected.

## Consequences

- Code that needs to know what happened earlier in a Run first asks: is this recorded? If not, record it at acceptance.
- Stored files get a further optional field from time to time, and older files without it must stay readable.

The rule is `ArchitectureRules::RecordedFactsAreRead` in `tools/Context/ArchitectureRules.php`. `#[Rule]` links it to the code it is about; `vendor/bin/itp-context-summarize <file>` prints it for a file.
