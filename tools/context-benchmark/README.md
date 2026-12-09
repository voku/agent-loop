# Context benchmark

A dev-only benchmark (#1650) that measures whether the context Loop and Recall select today helps an agent apply a project's mandatory rules, compared with an agent that only searches the repository itself. It decides nothing, is not part of CI and is outside production autoload. The protocol, the frozen hypotheses and the results are in [`docs/dogfood/2026-12-09-context-benchmark.md`](../../docs/dogfood/2026-12-09-context-benchmark.md).

| Path | What it is |
|---|---|
| `fixture/` | A small shop in plain PHP 8.3 (`Shop\` namespace, own `autoload.php`) with a large `MEMORY.md`, registered ADRs, a long project-wide privacy document and an unregistered decision note. `.agent-loop/init.json` registers `docs/recall-documents.json`. |
| `tasks.json` | Eight frozen tasks: the developer's task text, the scope file, each mandatory rule with its source, a fingerprint and its oracle checks, and the permissible outcomes. |
| `oracle/run.php` | The hidden oracle: `php oracle/run.php <task> <workspace>` prints every check as `functional` (the task as written) or `rule` (the mandatory rule). Never copied into an arm's workspace. |
| `oracle/reference/`, `oracle/naive/` | One solution that follows the rule and one that ignores it, per task. They exist only to validate the oracle. |
| `check-oracle.php` | Validates the oracle: the untouched fixture fails, the reference passes, the rule-ignorant solution passes the functional checks and fails a rule check (T5 has no rule). |
| `selection-probe.php` | Arm B selection: runs the real `workflow plan` / `approve` / `enter` on a fresh copy of the fixture and reports which mandatory rules the compiled `system.md` contains, plus its size, noise and runtime. |
| `arms/brief-a.md`, `arms/brief-b.md` | The frozen prompts for the downstream runs. B differs from A only by the compiled briefing. |
| `freeze.sha256` | SHA-256 of every frozen file, written before the first agent run. |

```bash
php tools/context-benchmark/check-oracle.php
php tools/context-benchmark/selection-probe.php --variant=noindex   # or indexed: map snapshot + Search index first
sha256sum -c tools/context-benchmark/freeze.sha256                  # from the repository root
```

The probe needs an installed agent-loop (`vendor/`) and runs the CLI given by `--agent-loop` (default `bin/agent-loop`). The fixture approval is made by the fixture identity `fixture-human` on a disposable copy; it approves nothing in a real project.
