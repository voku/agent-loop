# ADR 0003: CSV for finance reports

- Status: accepted
- Date: 2021-09-07

## Context

Finance opens reports in a spreadsheet application with German locale settings and imports them into their accounting tool.

## Decision

Reports are CSV files with `;` as the separator, a header row, UTF-8 without BOM and `\n` line endings. Amounts are written with two decimals and `.` as the decimal separator.

## Consequences

Finance can open the files directly. The import into the accounting tool is by column position, so the column order of an existing report is part of its contract.
