# Contract history and decision delivery, 12 December 2026

This is a local observation on two retained development tasks and a disposable consumer. The local task directories are ignored by Git. The timings are descriptive and have no statistical significance.

## What was observed

| Retained task | Revisions | Revisions adding scope entries | Recorded decisions | Archived explanations associated | First to last accepted stage on the retained Run |
| --- | ---: | ---: | ---: | ---: | ---: |
| [VISUAL-1](https://github.com/voku/agent-loop/pull/1735) | 2 | 1 | 2 | 0 | 14m 43s |
| [VISUAL-2](https://github.com/voku/agent-loop/pull/1736) | 2 | 1 | 1 | 0 | 16m 04s |

Read from the Contract revisions and the accepted stage timestamps. Both latest Runs have six accepted results, including separate pre-review validation and verification. Neither has a same-stage repeat on the same candidate. Earlier attempts outside the retained Run, active human time and model tokens cannot be reconstructed from these observations. A scope addition by itself does not establish a planning error.

The merge commit efbeac8c and the accepted VISUAL-2 candidate share tree b9b0f3016cbcc7cfd769bd4466611fc554fe6b59. The same tree also appears on the PR head. A tree match cannot distinguish the two commits. The file lookup reports scope matches separately.

## Check the version boundary

1. In a disposable project, create a pending Contract. Render and save a bound explanation A. Keep the original CLI action or the agent-ui card open.
2. Save B with a different title and the same decision subject. Follow the old link and submit the original action in the fixture.
3. Inspect the history and confirm the outcome refers to A. Retry approval with B and confirm the first association remains. Corrupt the archived A and confirm the decision remains visible with unavailable evidence.
4. Repeat on a different revision using A's reference. The reference must not carry over. A legacy approval with no reference remains valid and unverified.

The Loop tests exercise replay, stale references, tampering and missing evidence. A separate local agent-ui gateway run on the paired branches retrieved A after B and recorded A. The CLI consumer exercised the JSON choices, approval, history, minimal bundle and checksum verification. No additional confirmation or model call was needed. No user comprehension was measured.

## Cost observation

On PHP 8.5 in the local container, 12 disposable projects per variant, the median gateway approval alone took 0.78 ms. Saving two tiny explanations, retrieving the first HTML page and approving took 16.79 ms together. The two archived JSON files occupied 751 bytes of payload in total. The comparison includes rendering and two saves. It does not isolate persistence overhead or estimate disk allocation. Re-measure with representative larger documents before setting a budget.

## Learning boundary

The next independent configuration change under [#1716](https://github.com/voku/agent-loop/issues/1716) is the relevant experiment for [#457](https://github.com/voku/agent-loop/issues/457). Neither of these historical tasks nor the synthetic replacement test qualifies. Future effectiveness remains unknown.
