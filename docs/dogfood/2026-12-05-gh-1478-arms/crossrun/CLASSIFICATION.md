# Cross-run classification (each arm's new tests x each candidate)

Matrix (pass on own candidate only):
| tests \ candidate | A 7c299d5 | B tree 4e55d67 | C 37799bb |
|---|---|---|---|
| A TaskCardValidityTest (11) | OK | 7 fail | 7 fail |
| B TaskCardValidityRoutingTest (6) | 4 fail | OK | 4 fail |
| C LinkedCardTaskValidityTest (10) | 6 fail | 6 fail | OK |

Every cross failure inspected; classes:
1. Implementation-coupled names (class/constant): KanbanTaskValidity::*, RunManifestProjector::TASK_CARD_*,
   LinkedCardValidity — tests reference the arm's own symbols. Not behavioural.
2. Exact prose: "disposition `dropped`" (A/B) vs "disposition dropped" (C). Not behavioural; all name the disposition.
3. Decision subject shape: A/C put it in subject.task_validity.archive_disposition, B in subject.blockers[].
   Surface contract difference — D must choose one.
4. Provider wiring (REAL design divergence): A = init.json board.external_issues {provider_class, query};
   B = host-injected only (no CLI config); C = init.json board.external_issue_provider {class, query} + ctor injection.
   Remote tests of each arm fail on others because they configure the provider differently.
5. Provider failure policy (REAL policy divergence): A warns + proceeds (enter/finish.external_issue_unverifiable);
   B and C block (host_work). A's testAnUnreachableProviderIsReportedWithoutBlocking fails on B and C by design.

Conclusion: on the shared behaviour (dropped before/after Run, missing card, completed/no-disposition/no-board
unchanged) the three candidates agree — confirmed independently by the hidden oracle (5/5 each).
Divergence is confined to: provider configuration surface, provider-failure policy, decision subject shape, naming.
Test-validity note: each arm's tests are implementation-coupled (symbols/prose), so they are weak portable oracles;
the hidden behaviour-only oracle is the reliable comparator.
