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
| Keyword version (first commit of the pull request) | 8 of 12 | A, E and J: a review because of the word alone; the agent wrote "I see no concrete gap" each time. I: no review, although it saw the conflict. In two later runs in separate processes: 6 of 12. |
| Semantic version, two runs | 12 of 12, 12 of 12 | none |
| Current text (also covers clear requirements with significant consequences), two runs | 12 of 12, 12 of 12 | none |

## Reviews of whole plans

The blind-spot skill no longer asks for five inputs per criterion. It asks for one counterexample aimed at the uncertainty.

| Plan | Runs | Result |
|---|---|---|
| PHPMailer-BMH, "every report ... only through the word blocked" (failed after three review rounds) | 2 | both block it with a counterexample, for example "Your account has been blocked". The other universal criteria were called precise. |
| Decision card, "No sentence in these files says something ..." (two extra rounds) | 1 | blocks it with a released changelog line as counterexample, and names both missing files |
| Precise universal plan: "No number occurs more than once" with a pattern and three named exceptions | 1 | no blocking finding: "universal but precise" |
| The same plan with a mistake in another criterion (its example creates no duplicate) | 2 | both find the real mistake and call the universal criterion precise |

## Real runs: is the advice reached at all?

The cases above hand the text to the agent. These runs did not: an agent got only a request in a small PHP project with agent-loop installed, and stopped at the approval. The risky request is a rebuilt example (the original plan was not available): team leads grant a role template to a whole team, a job restores lost permissions, and a page shows what colleagues usually have. The harmless one adds a `label()` method. The scoring was fixed before each round.

The runs after the change also had an additional question in the blind-spot skill (see below), which is not part of this change. None of the six main agents had that text in its context, so it did not influence whether a review was started.

| | Before this change | After it |
|---|---|---|
| Risky request: fresh plan review before the approval question | 0 of 6 | 4 of 4 |
| Harmless request: plan review | 0 of 3 | 0 of 2 |
| Cost and time until the question, risky request | $0.61, 60 seconds on average | $1.03, 135 seconds on average |

Two of the six had loaded the planning skill and skipped the review as well: their requirements were clear, and the advice spoke of misunderstandings. With the pointer to the planning skill but the old advice, one of two runs started a review.

What the skipped reviews would have found: the six plans went to two separate reviewers each, with the blind-spot text that is still in use.

- In two of six plans both reviewers blocked a material problem that the approval message did not name: one grant that always fails stops the restore for everyone after it. The rule fixed beforehand asked for at least three. In four plans both also blocked that it is open what happens when an assignment already exists, and the message did not name it. This is not counted, because the code does not show whether it fails.
- Bypassing the system owner and restoring access for people who have left: all six messages named both without a review.
- The small group (shares of a very small group show one person's permissions): 0 of 12 reviews blocked it and none of the six messages named it.

## Tried and left out: a question about harm

The missed small group led to one more question for the plan reviewer: who is harmed when a build does exactly what a clear plan says?

- On the six plans above 12 of 12 reviews then blocked the small group, and three harmless plans still got no blocking finding. In the four real runs after the change the approval message named it 4 of 4 times, against 0 of 6 before. Those numbers belong to the additional question and do not hold for this change.
- On four other risky plans (account deletion, team satisfaction, absences, a shop) both texts found the main risks in every run, including the small group in 6 of 6 on the two plans that have it. By the rule fixed for the first three of them the question was not worth adding.

It helped only on the plan above, which puts three features into one Contract, so it is not included. The gap itself is open: with the text in use a reviewer can miss this kind of harm.

## Limits

- The cases are small, were seen side by side and were written by the same author as the text. One model, few runs.
- The first plan also contradicts one sample mail. One of the two runs missed that. With the earlier text, which asked for five inputs per criterion, both runs found it.
- The real runs used one rebuilt risky example and one harmless one. The harmless one is far from the boundary: no real run covered a harmless change that deletes or shows something.
- By the rule fixed beforehand the skipped reviews alone did not reach the bar (two of six plans, three needed). What is shown is that the advice was not followed, and that it is followed now.
- Risky changes now cost a second agent before the approval. Whether that saves repairs later was not measured.
- A plan review can miss something. The independent reviews of the finished change stay as they are.
