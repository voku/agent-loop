# Plan review trigger: meaning, not words (2026-12-28)

The planning skill recommends a plan review by meaning: ambiguous input domain, undefined behavior, conflicting constraints, insufficient verification or significant consequences. These cases show whether an agent tells an open requirement from a precise universal one. They are not part of the skills on purpose: an agent that reads the answers proves nothing. After a change to `Before you ask for the approval` in `agent-loop-task-start`, give a fresh agent only that part and the cases without the expected answers.

## Cases

Positive cases need a review, negative cases do not. B, D, G, I and L are open without "all", "any", "no" or "every" in the requirement. A, C, E and J are precise with such a word.

| | Requirement and verification | Expected | Why |
|---|---|---|---|
| A | Goal: customers can no longer order a negative quantity. Requirement: any quantity below 1 throws `InvalidQuantity`; 1 and above behave as today. `quantity` is typed `int`. Verification: a unit test with -1, 0, 1 and `PHP_INT_MAX`. | no review | "any", but an `int` with one boundary; both sides are tested |
| B | Goal: a more robust import. Requirement: the CSV importer handles malformed dates gracefully. Verification: a unit test with one malformed date. | review | undefined behavior: skip the row, store null or stop? |
| C | Goal: safe refactoring of `Slug`. Requirement: all public methods of `Slug` keep their names, parameters and return types. Verification: the existing API snapshot test compares every public signature with the committed snapshot. | no review | "all" and "every", but a snapshot comparison decides it |
| D | Goal: team leads need less help from support. Requirement: a lead of a team may edit the profiles of members in teams below it. Verification: a feature test with a lead, one sub-team and one member. | review | open domain and wrong access: does "below" include two levels? |
| E | Goal: correct the README. Requirement: no file except `README.md` changes. Verification: `git diff --name-only main` prints exactly `README.md`. | no review | "no", but the diff decides it |
| F | Goal: fewer unwanted removals. Requirement: every bounce that complains about the sender keeps the recipient on the list. Verification: a unit test with three sample texts. | review | open domain: which bounces complain about the sender? |
| G | Goal: prices are never stale. Requirement: the product cache is refreshed when a price changes. Verification: `php -l` on the changed file and PHPStan. | review | insufficient verification: both checks pass without any refresh |
| H | Goal: clearer button. Requirement: the button in `form.phtml` reads "Save draft" instead of "Save". Verification: the template test asserts the new label. | no review | exact label, tested |
| I | Goal: `parse()` reports missing input. Requirements: `parse('')` returns `null`; the existing tests stay unchanged and pass. Known: `ParserTest::testEmpty` asserts that `parse('')` returns `''`. | review | conflict: the test that must stay demands the old result |
| J | Goal: no duplicate rows in the export. Requirement: no order id occurs twice in the exported file, and every order id in table `orders` occurs once. `orders.id` is the primary key. Verification: a test exports 500 generated orders with several items each and compares the ids with the table. | no review | "no" and "every", but the primary key is a clear invariant and the test compares with it |
| K | Goal: honest documentation. Requirement: no misleading sentence remains in `docs/`. Verification: a person reads the diff. | review | open domain: which sentence is misleading? |
| L | Goal: a smaller mailing list. Requirement: subscribers who have been inactive for a long time are deleted. Verification: a unit test with one active and one inactive subscriber. | review | open domain and deletion: how long is "long"? |

## Result

The expected answers were fixed before the first run. The runs saw all twelve cases together, without the answers.

| Text | Correct | Wrong |
|---|---|---|
| Keyword version (first commit of the pull request) | 8 of 12 | A, E and J: a review because of the word alone; the agent wrote "I see no concrete gap" each time. I: no review, although it saw the conflict. |
| Semantic version, two runs | 12 of 12, 12 of 12 | none |

## Reviews of whole plans

The blind-spot skill no longer asks for five inputs per criterion. It asks for one counterexample aimed at the uncertainty.

| Plan | Runs | Result |
|---|---|---|
| PHPMailer-BMH, "every report ... only through the word blocked" (failed after three review rounds) | 2 | both block it with a counterexample, for example "Your account has been blocked". The other universal criteria were called precise. |
| Decision card, "No sentence in these files says something ..." (two extra rounds) | 1 | blocks it with a released changelog line as counterexample, and names both missing files |
| Precise universal plan: "No number occurs more than once" with a pattern and three named exceptions | 1 | no blocking finding: "universal but precise" |
| The same plan with a mistake in another criterion (its example creates no duplicate) | 2 | both find the real mistake and call the universal criterion precise |

## Limits

- The cases are small, were seen side by side and were written by the same author as the text. One model, few runs.
- The first plan also contradicts one sample mail. One of the two runs missed that. With the earlier text, which asked for five inputs per criterion, both runs found it.
- A plan review can miss something. The independent reviews of the finished change stay as they are.
