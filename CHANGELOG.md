## [Unreleased]

### Added

- A release has `agent-loop-<version>-runtime-sources.tar.gz`: the source of PHP and of libiconv that the PHP of the
  standalone archives was built from. Two parts of it, libiconv and libmbfl, are under the LGPL, and until now no release
  said where their source is.

### Changed

- The README recommends two ways to install: the standalone distribution for production code, and a folder of its own,
  `tools/agent-loop`, for open source projects. The quick start says how to change the PHP files of that folder in place.
- Only for work on agent-loop itself: a pull request starts about 10 CI jobs instead of up to 40. It tests PHP 8.3 and 8.5, and main tests PHP 8.4. The checks of the installed product (standalone archives, Docker images, hosts, setup, upgrade) run on the pull request of a release.

### Fixed

- `finish` no longer closes a task with a validation that passed before another
  branch was merged. When commits since that pass changed a file outside the
  approved scope, `finish` runs the command again, and a failure keeps the task
  open. Approvals, reviews and their acknowledgements stay as they are, and a
  closed task is not reopened.
- `setup status` and `setup host-status` of a standalone that is not on `PATH`, such as the one an application brings, say so and
  name the command that links it. Setup reported `[OK] CLI: agent-loop`, and then the first commit with the Git hooks and
  every agent that followed `AGENTS.md` ended with `command not found`. `setup host-status --format=json` has both in the new
  field `agent_loop`: the `version` that answers, and `link`, which is null when nothing is missing.
- `workflow scope` says that there can be more files when code outside the scope uses the listed files. The search stops after two steps, and until now the list looked complete.
- `finish` of a `quick` task names the CLI of the project also in the command that turns the task into a Contract, and in
  the one that records a Finding. Both named `agent-loop`, which a Composer install does not have on `PATH`.
- `workflow plan` and `quick` warn about a check such as `php vendor/bin/phpstan` when that program is not installed. Only `vendor/bin/phpstan` without `php` was noticed, so the gap showed after the approval.

## [0.29.14] - 2027-01-02

### Changed

- The standalone archive brings `voku/agent-edit` 0.9.2, `voku/agent-kanban` 0.6.6 and `voku/agent-session` 0.7.9, whose errors name
  what is missing and a command that works.
- The README names one way to install for each kind of project, with the version in the command, and UPGRADING says what
  every update needs.

### Fixed

- `finish` of a `quick` task said to undo every undeclared file, also one that came from another branch by a merge, a pull or
  a rebase. Undoing that takes the work of others out of the result. It says now to keep such work, and names the command
  that shows where a change comes from. It refuses as before.
- A printed command runs as it is printed: `next_action`, the choices of a decision and the refusals name the CLI of
  the project, such as `vendor/bin/agent-loop`, and not `agent-loop`, which a Composer install does not have on PATH.
  Saved records keep the plain name. What people or tests wrote, such as a goal or a finding, is printed as it is.
- An install in a folder that agent-loop did not know, such as a shared `tools/vendor/bin`, is named by the path it was
  started with. Setup named `vendor/bin/agent-loop` there, which does not exist.
- Started in a folder below the project, a command stops and names the command that runs in the project. It took the
  folder as a project of its own: an approved task was `unplanned`, and `quick` and `workflow plan` wrote a second
  `.agent-loop` there. `setup scaffold` still sets up a folder on purpose, except in the folder that only installs
  agent-loop, such as `tools/agent-loop`.
- A project without Git or without a first commit is told so at the start: by `setup host-status`, by `quick` before it
  creates a Contract, and as a warning by `workflow plan`. `enter` refused after the approval, and named an option that
  it does not have.
- `board` in a project without a board names the command that adds one. It named files of another layout.
- `map build` says which PHP extension is missing. It said "could not find driver".
- A standalone install that is not on `PATH`, as in a desktop app that brings one, prints its own path in commands. It
  printed `agent-loop`, which did not run there.
- A standalone install keeps the path in the tracked files of a project that installs agent-loop in a folder such as
  `tools/agent-loop`. It rewrote them to `agent-loop`.
- The installed skills name commands that exist: `agent-learning` and `agent-learning-note` get the path of an isolated
  install, and `agent-loop learn`, `agent-loop learn note` and `agent-loop recall` for a standalone one.
- `AGENTS.md` and a Git hook say how to install agent-loop when it is missing, such as after a fresh clone. The hooks also
  find a program that is only on the `PATH` of the shell that commits.
- `setup install-assets --with-hooks` refuses without PHP on `PATH`. It reported success for hooks that could not run.
- Setup does not write the files of another version than the project's `composer.lock` names, and says which command to use.
  A standalone install and a `vendor/` from before a pull replaced the skills of the project by their own, and
  `setup host-status` asked for that again and again.
- An unknown agent is answered with the names there are, and a missing agent-edit with the command that fits the install.
- A file or folder that cannot be written is one sentence, and no PHP stack trace.
- `workflow status --all` no longer compares every file of the project with the map again for each task that waits for a decision. In a project with 20 tasks, four of them waiting, it takes 0.4 seconds instead of 0.8.
- A stage prompt and a decision no longer tear letters such as "Å", "ą" and "х" apart. A goal with "Åberg" reached the agent as a broken character, a line break and "berg".

## [0.29.13] - 2027-01-02

### Changed

- Requires `voku/agent-map` 0.26.42 and `voku/agent-kanban` 0.6.5. An existing map is renewed once, by `map refresh` or by the next command that needs a current one.

### Fixed

- `map` plans that rename a private property or class constant, and those that remove a private method, property or class constant, said `safe` when another place looks for it by its name, such as `new ReflectionProperty(Order::class, 'total')`. Such a plan is `review_required` now and names the place. The same holds for `map function-rename-plan` in TypeScript and JavaScript when the program uses the name while it runs, such as `total.name` or `'total' in cart`.
- `map rename-plan` knows the class of an object that the same function creates, and asks for fewer reviews.
- `board render --search` also finds a card by its title, its next action and its wave. Before, a search for a word of the title found nothing.
- `--help` and `-h` show the help of a `workflow`, `repair` or `pipeline` command also after a task id. Before, `workflow plan <task-id> --help` failed with `Unknown option: --help`, and `repair <task-id> --help` and `pipeline run <task-id> --help` did their work instead.

## [0.29.12] - 2027-01-02

### Added

- `tool` in `map.readers` names a program of the project that answers `map callers` and `map function-rename-plan` for its language, for a language without a server or with something better.
- `quick` names the command that lists the callers of a declaration in the goal for other languages than PHP too.
- `map callers` takes a function of PHP. Before, it only took `Class::method`.

### Fixed

- `map function-rename-plan` of a PHP function said `safe` for plans that break the program: a call in other letter case, `total(...)`, the name as a text as in `array_map('total', ...)`, or a new name that means something else already. The plan has these uses now, or it is `review_required` or `blocked` and says why.

## [0.29.11] - 2027-01-02

### Added

- `map callers` and `map function-rename-plan` work for Go, Python and Rust when their language server is installed (`gopls`, `pyright-langserver`, `rust-analyzer`). `server` in `map.readers` names the server of any other language.

### Changed

- Requires `voku/agent-map` 0.26.40. An existing map is renewed once, by `map refresh` or by the next command that needs a current one.

## [0.29.10] - 2027-01-02

### Added

- `analyzers` finds slop-scan by its configuration file: the one for PHP and the one for JavaScript and TypeScript.

### Changed

- The setup skill is called `agent-loop-setup` and says that it is for projects in every language. Its name was `agent-loop-php-setup`, and an agent told the developer of a Go project that it is not needed there. The next `setup install-assets` replaces the old one. A setup page such as the one of agent-ui does not remove an installed skill: it stops there and names that command.
- Requires `voku/agent-map` 0.26.39. An existing map is renewed once, by `map refresh` or by the next command that needs a current one. Since 0.29.9, `edit refactor` needs `voku/agent-edit` 0.9.1: a project whose `composer.json` names exactly 0.9.0 has to allow 0.9.1 before it updates.

### Fixed

- The standalone distribution reads TypeScript and JavaScript: the map, `map callers` and `map function-rename-plan` work there too. Before, `map build` stopped with `TypeScript extraction helper is missing from the agent-map package`.

## [0.29.9] - 2027-01-02

### Added

- `map function-rename-plan` and `edit refactor` rename a function in Blood, TypeScript and JavaScript too, such as `src/cart.ts#total`. The compiler of the project finds the places, for TypeScript up to version 6. The plan is `blocked` when the new name is taken, and `review_required` when a use is unclear. Nothing checks the changed files afterwards, so run the compiler and the tests. Not in the standalone distribution for TypeScript and JavaScript, which cannot read these languages yet.

### Changed

- Requires `voku/agent-map` 0.26.38. `edit refactor` needs `voku/agent-edit` 0.9.1 when that optional package is installed. A project with 0.9.0 updates both together: `composer update voku/agent-loop voku/agent-edit --with-all-dependencies`.

### Fixed

- The map has no files below `.agent-edit` and `.agent-loop` any more. Before, a map of the whole project held the copies that an edit keeps, so a second rename was only `review_required`.

## [0.29.8] - 2027-01-01

### Changed

- The map of a project in any language stays current: `map refresh` and every command that reads the map renew it, and so does the Git hook after a pull or checkout that changed a file of a declared language. Before, such a map was renewed only by `enter` or a full `map build`. The hook also works in a project without Composer, with the standalone `agent-loop`. It requires `voku/agent-map` 0.26.37. Run `agent-loop setup sync-githooks` once to take the new hook into a project, with `--hooks-dir` if its hooks stand elsewhere than in `.githooks`.
- `map callers` names who uses a declaration in Blood, TypeScript and JavaScript, as the compiler answers it.
- `map changed` lists the changed files of every language. Before, it looked at PHP files alone.

### Fixed

- `analyzers` reads what slop-scan prints, the PHP and the JavaScript one. Before, a configured slop-scan was shown with 0 problems, whatever it found.

## [0.29.7] - 2027-01-01

### Added

- Projects written in Blood, Go, Python, Rust, Java and Kotlin get a map. The setup suggests the language and the directories that hold the files, also beside PHP and TypeScript, and `enter` then finds the declarations of the files in the scope of a task. Blood needs no program for it, the others need Universal Ctags; where it is missing, the setup says so. In a project that was set up before, add the names and the `paths` to `map` in `.agent-loop/init.json`. It requires `voku/agent-map` 0.26.35. Maps that are there count as stale after the update; `enter` builds them again, or run `agent-loop map build` once.
- `map.readers` in `.agent-loop/init.json` adds any other language to the map, with the ends of its file names, and with a command of the project where ctags is not enough. Nothing in agent-loop has to change for it.
- `quick` also shows where a function or type of these languages is when the goal names it as the map does, such as `Order.Total`, or `Total()` when only one declaration has that name.

## [0.29.6] - 2027-01-01

### Fixed

- Requires `voku/agent-map` 0.26.34. Before, `map rename-plan` was `safe` in seven cases in which the program broke after the rename.
  - It is now `blocked` when a related type already has the new name: an anonymous child class, an interface that the class gets through another interface, or a parent class of PHP itself, such as `ArrayObject::count()`. It is also `blocked` for a private method that is called with `static::` when a child class has its own, and for a class that one file declares twice.
  - It is `review_required` for `$item->$name()` when `$item` can be the renamed class, and for `self::save()` in a closure that is bound to that class later.
  - Maps that are there count as stale after the update, and plans on them are `blocked`. Run `agent-loop map refresh` once, and `agent-loop map search-index refresh` if the project has a search index.

## [0.29.5] - 2027-01-01

### Fixed

- The setup suggests the folders that the `tsconfig.json` of a project names in `include`. Before, a project with PHP in `src` and TypeScript in `web` got the suggestion to map both languages but only the folder `src`, so the TypeScript files were missing from the map without a word. In a project that was set up before, add the folder to `map.paths` in `.agent-loop/init.json`.
- Workflow commands start fewer Git processes. One command read the project settings of its base commit again for every question, each time with a new process. Now Git is asked once per commit and file: `quick` starts 26 instead of 44 Git processes, `finish` 29 instead of 36.

## [0.29.4] - 2027-01-01

### Fixed

- `agent-loop workflow context` no longer waits for generated files. To say which files load a page, a stylesheet or a script of the task, it read the output of a build and generated pages too: in a real project that took 2.1 seconds per file and now takes 0.1. It requires `voku/agent-map` 0.26.33, which leaves out the files that Git ignores. Existing maps stay valid.
- Explanations of decisions stay out of Git. They are local by design, but nothing ignored them, and each HTML page holds 1.7 MB. `.agent-loop/explanations/` now has its own `.gitignore`, also in a project that was set up before. Explanations you committed earlier stay tracked until you run `git rm -r --cached .agent-loop/explanations`.

## [0.29.3] - 2027-01-01

### Fixed

- The setup suggests `resources/js` for the map of a Laravel project with a `tsconfig.json`. Before, it suggested the TypeScript map but only the folders of the PHP code, so the whole frontend was missing from the map without a word. In a project that was set up before, add the folder to `map.paths` in `.agent-loop/init.json`.
- The roles `agent-loop-investigator` and `agent-loop-surgical-builder` no longer call themselves PHP-only. A host that chooses a role by its description could skip them for a change in another language, although their steps fit any. After the update, run `setup install-assets --agent=<agent>`.

## [0.29.2] - 2027-01-01

### Changed

- Requires `voku/agent-map` 0.26.32. Existing maps stay valid.
  - `agent-loop map rename-plan` and `map method-removal-plan` are much faster in large projects: a rename plan for agent-loop itself takes 4 seconds instead of 62.
  - `map rename-plan` is `review_required`, and no longer `safe`, when a mock or a reflection call names the method as a text, or when the source has a call of that name that PHPStan did not analyse. Before, such a rename was applied and could break tests or the program. `blind_spots` names each place.
  - `map method-removal-plan` is `blocked` for a private method when PHPStan did not analyse a call of its name. Before, it offered to delete a method that the source still calls.

## [0.29.1] - 2026-12-31

### Changed

- The `agent-loop-task-start` skill is a tenth shorter and says once what it said twice: how to restore a fresh checkout, how to find affected tests, and when an added file needs a new approval. After the update, run `setup install-assets --agent=<agent>`.

### Fixed

- A task that began without a board goes on when the project gets a board later. Before, `enter` and `finish` stopped with `board.task_card_missing` and asked a person about a card that had never existed. Agent-loop now records per task whether it saw a card (`.agent-loop/contracts/<task-id>/board-link.json`). A card that was there and was deleted still asks a person, and so does a task that an older version planned.
- A task whose card was on a board does not go on when that board is not configured any more. Before, agent-loop treated it as a task without a board. `enter`, `finish`, the review, Learning and pipeline steps and the close now stop with `board.unreadable` until the board is back. A person can still give the task up with `workflow retire`.

## [0.29.0] - 2026-12-31

### Added

- `workflow explain <task-id> --saved --format json` returns the explanation that the agent saved for a decision, checked against the decision that is pending now. It writes nothing, so an app can show the explanation beside the decision.

### Changed

- **Breaking:** The JSON of `workflow status --all` names a pending decision only by its `type` and `brief.question`, and is no longer indented. For two waiting tasks that is 2.5 KB instead of 81 KB. Before you ask a person, read the brief with `workflow status <task-id>`. An app that shows every decision adds `--details`, which returns what came before.
- **Breaking:** The short JSON of `enter`, `finish`, `quick`, `workflow plan` and `workflow status <task-id>` has the text of a decision once, as `human_decision.brief.markdown`, with the question as `brief.question`. A Contract approval repeated it three times. `lines`, `human`, `render` and `width` come with `--details`. After the update, run `setup install-assets --agent=<agent>`, so that the instructions and skills of the project name the new fields.
- The `agent-loop-workflow` skill is a quarter shorter. What only some tasks need, the required developer interview and reflection, future work and handoff, stands in `references/` next to it, and the skill says when to read it.
- The before/after diagram of a Contract approval shows the logic of the code that changes: its functions, conditions and calls, today and after, with their places. The agent leaves it out only when no logic changes. Before, it was left out of most approvals. After the update, run `setup install-assets --agent=<agent>` and start a new agent session, so that the agent gets the new skill.

### Fixed

- The error for a quoted label of an arrow in a diagram says to leave the quotes out. It asked for the quotes that it had just refused.

## [0.28.0] - 2026-12-31

### Added

- An analyzer in `.agent-loop/init.json` can have the format `sarif`, the standard output of Semgrep, Gitleaks, Trivy and most other security scanners, also of Ruff, Clippy and ESLint. Their problems stand on the lines like those of every other tool. What a log lists as passed, suppressed or gone is left out.

### Changed

- The results in `.agent-loop/analyzers/` no longer hold a copy of the lines that an analyzer named, which may be a password, but a hash of each. A result of an older version counts as not run and is removed when any analyzer runs next.

## [0.27.2] - 2026-12-31

### Changed

- When a person moved the card of an open Run out of work, the short text of the decision says who moved it, and from which lane to which. It no longer repeats that with the id of the Run and the commands of the choices; the full card still has them. `task_validity.moved` holds the same facts.

### Fixed

- The files that a task's context names for a Vue component or a page include the `<template src>` and what stands behind a `<style … />` or `<script … />` without a body, and the loader of a file is found through a symbolic link or an ending in capitals. This needs `voku/agent-map` 0.26.31, which is required now.

## [0.27.1] - 2026-12-31

### Added

- The context of a task (`workflow context`, `quick`) names the files that its pages, stylesheets and scripts load, and the files that load them, for example the page and the stylesheet beside a script. It marks a file that is only possible, and lists every address it could not resolve. `map file-links` answers the same for one file. This needs `voku/agent-map` 0.26.30, which is required now.
- `workflow sync-board` lists where the board and the workflow differ, for every task. `--apply <plan-sha256>` settles what nobody has to decide: a waiting card of an open Run, the card a closed Run left behind, and the Run of a card that a person archived. A card that a person moved or holds is listed as a conflict and stays as it is.

### Fixed

- The commands that the setup wizard, `setup recommend` and the hints at the start of an agent session name are the ones the project has. A project with the standalone distribution or an isolated tool install was sent to `vendor/bin/agent-loop`, which is not there.

## [0.27.0] - 2026-12-31

### Added

- A project with TypeScript 7.1 or later gets a map of its TypeScript and JavaScript files, and `agent-loop map symbols <name>` finds their declarations too. This needs `voku/agent-map` 0.26.29, which is required now.

### Changed

- **Breaking:** `voku/agent-edit` is no longer installed with agent-loop. Only `agent-loop edit` needs it, for PHP. A project that uses that command runs `composer require --dev voku/agent-edit` once; without the package the command stops and names this line. The standalone distribution still has it, the Docker image has not.
- The project instructions no longer send every PHP rename, move and removal through `map <kind>-plan` and `edit refactor`. One sentence for every language replaces the paragraph: the agent finds every use, changes them all and runs the project's tests and checks. The skills `agent-loop-surgical-edit` and `agent-loop-l2-context`, the surgical-builder subagent and the message of the sed hook no longer prefer `agent-loop edit` either. The steps and limits of a plan are now in `edit refactor --help`. Run `agent-loop setup install-assets --agent=<host>` to get the new texts.
- Guidance corrections from an audit of the shipped skills. The task-start skill names `--verify` for `quick`, without which a PHP file is only syntax-checked. The dream skill names its table columns in English instead of German, and the investigate skill drops references to this repository's issue numbers.
- Six shipped skills drop their examples of good and bad behaviour; each rule an example showed is still stated in the skill's text or, for the ban on invented approvals, in the project instructions. To keep those rules, the l2-context skill now says that generated artifacts are not hand-edited, except the outcome draft that is meant to be completed, and that a task which requires an L2 execution contract is not implemented before it is `ready`, which does not replace Contract approval. The task-progress skill now says when "Ready for review" may be recorded, and the review-close skill states at the close step that a manual `workflow close --accept-risk` does not replace `finish`.

### Fixed

- `repair` and `finish` name the file and line of a failed check in every language `agent-loop analyzers` can read, for example `tsc`, `go vet` or ESLint. Before, only PHP tools had a place, and others got the last lines of their output.
- `repair` and `finish` name the tests that failed under `node --test` or another tool that prints TAP, with place and message, and why a run stopped early. Before, they gave the counters at the end of the output.
- When a check of the pipeline fails with a long output, the build stage gets the failed tests or lines before the end of that output. It got only the last 2000 bytes, which often show nothing but the tests that passed after the failed one.
- A failed `go test` names the test and its package, and for a panic the line of the project that caused it. Before, a panic was not mentioned.
- `agent-loop analyzers` runs `golangci-lint` in a project that has a configuration for it, and leaves the line of code that it shows out of the message.
- `workflow plan` warns when the board has no card for the task and names the command that creates it. Before, only `enter` stopped there, after the approval.
- `workflow scope` no longer says that no file outside the scope notices a change when the project map does not hold who uses the file. That is so for every language but PHP, and for a map built without types. Such a path has `files: 0`, which means unknown, unless the map names a type that extends or implements one in it.

## [0.26.12] - 2026-12-31

### Added

- `setup recommend` and the setup wizard see every language of a project, not only PHP and a `package.json` in the root. They name the languages, and offer the checks the project's own files declare: scripts of a `composer.json` or `package.json` one directory down, tests that no script calls, for PHP, Python, Go, Rust, Java, Kotlin and Blood, and the analyzers no script calls. A language without a check is asked about. The new question `checks.project_checks` makes the wizard version 15; older answers files stay valid.

### Changed

- The evidence digest of `setup plan` no longer covers `questions`, which only restate the other evidence. Review a saved plan again after the update.

### Fixed

- `analyzers` runs `go vet` in every Go module one directory down, also when the root is a module, and reads the mypy settings of a `setup.cfg`.
- `setup recommend` and the setup wizard propose the map for the languages the project has. A web part in a directory of its own is proposed with `typescript`, and a project without PHP and TypeScript/JavaScript is no longer asked for directories to map, which it could not answer.
- A directory whose name is not UTF-8 no longer ends `analyzers` with an error.
- The terminal setup wizard accepts an option that holds a comma.

## [0.26.11] - 2026-12-31

### Added

- `agent-loop line-notes` keeps what a developer says about single lines of a change until the agent has dealt with it: `add`, `list`, `done` with an answer, and `remove`. A note follows its line while the file changes, and says so when the line is gone. `enter` and `finish` warn about open notes of their task. A note approves nothing and blocks nothing, and notes stay out of Git.
- `agent-loop analyzers` runs the tools that find problems in the code of a project, in all its languages, and shows what they say on the lines it is about. It finds PHPStan, TypeScript, ESLint, Stylelint, html-validate, Ruff, mypy, `go vet`, Cargo and Blood by their own configuration. The new setting `analyzers` names any other tool, with the same fields for every language: name, command, directory and output format. The results are no validation evidence. See `docs/reference/analyzers.md`.

## [0.26.10] - 2026-12-31

### Fixed

- `THIRD_PARTY_NOTICES.md` of the standalone distribution has the licences of the code that PHP and the toolchain bring along: PCRE2 with sljit, libmagic, libmbfl, timelib, the other parts PHP names in its `README.REDIST.BINS`, and for Linux LLVM's libc++, libc++abi, libunwind and compiler-rt. They were missing before. The build stops when one of them is not found.

## [0.26.9] - 2026-12-31

### Added

- Every entry of `workflow status --all --format=json` has a `title`: that of its card, or the goal of its Contract when no card is on a board. A finished task whose card is in the archive was only an id before.
- `agent-loop setup apply --answers=<file.json>` writes the project changes of a setup wizard run into `.agent-loop/init.json`, so nobody has to merge fragments by hand. Without `--yes` it prints each change with its value before and after. `--yes` needs `--accept=answers` and the printed `--evidence-sha256`, and refuses when the file or the result changed since. It writes only what the wizard proposes and keeps every other setting. `setup wizard --answers` names the preview command in `apply_answers`. The preview also names stored values the wizard cannot use and the write removes, and `planning.prose_review_profile` `manual` together with `review.required_reviewers` is refused.
- Every question of `setup wizard --format=json` carries its `consequence`, which only `--next` printed before. The texts say what a setting does instead of proposing a fragment to merge by hand.

### Fixed

- The `review` fragment of the setup wizard left out a configured `review.documentation_paths`, although the wizard says to replace the whole section with it. Whoever followed that lost the setting.
- `setup apply` keeps an indentation of two spaces or a tab in `.agent-loop/init.json` and writes non-ASCII text as it was. Before, it reformatted the whole file.

## [0.26.8] - 2026-12-30

### Added

- `agent-loop map symbols <name>` finds types, functions, methods, properties and constants by a part of their name (`UserServ`, `US`, `UserService::find`, `App\Service\User`), best match first and each with its current line, for a search that answers while somebody types. It reads the map that is there and never builds or refreshes it. It says `partial` with a reason when the project has no map, or one that lacks names. Requires `voku/agent-map` 0.26.28, and the standalone file carries that version.

## [0.26.7] - 2026-12-30

### Changed

- Requires `voku/agent-map` 0.26.27. Before, `map search-index refresh` renewed only files whose own source had changed, so the search index could keep a signature whose type comes from another file, and Search ranked on it. Every existing search index is stale once after the update: run `agent-loop map search-index refresh`. Until then `enter` warns and goes on without ranked evidence. With semantic search that run also embeds every chunk again. `composer update voku/agent-loop --with-dependencies` also updates agent-map.

## [0.26.6] - 2026-12-30

### Added

- `agent-loop map file-links <file>` says where the names in a PHP file lead: its declarations with the places that use them, and for every name on a line the file and line of what it means. It says `partial` with a reason when the project has no map, or one that does not fit the file. Requires `voku/agent-map` 0.26.26, and the standalone file carries that version.

## [0.26.5] - 2026-12-30

### Changed

- Requires `voku/agent-map` 0.26.25. A map that another version of the mapping code built now counts as stale: `map stale` lists its files with the reason `builder`, and plans on it are `blocked`. Before, a plan on such a map could be `safe` although a call was missing. Run `agent-loop map refresh` once after the update; the `map build` that 0.26.4 asked for is no longer needed. `composer update voku/agent-loop --with-dependencies` also updates agent-map.

## [0.26.4] - 2026-12-30

### Changed

- Requires `voku/agent-map` 0.26.24. Versions before 0.26.23 could call a rename `safe` that breaks code, for example if a value is `A|B`, `A` has the method and `B` answers it with `__call()`. Run `agent-loop map build` once after the update: a map that an older version built still gives the old answer, and `map stale` does not report it. `composer update voku/agent-loop --with-dependencies` also updates agent-map.

## [0.26.3] - 2026-12-30

### Fixed

- CLI `setup install-assets` writes precise Git ignore rules for reproducible package-owned skill and subagent files in project-local target directories instead of leaving them in the consumer's untracked changes. Custom and adopted assets, mixed ownership manifests, user ignore rules, and already tracked files stay visible under their existing Git policy. If the setup notices that someone saved an ignore file while it updates it, it keeps that edit and fails with a message. Dry-run writes nothing; a new scaffold also ignores the local init override. Existing scaffold policy and typed setup install/uninstall plans are unchanged.

## [0.26.2] - 2026-12-30

### Added

- `agent-loop workflow propose` lets a person write the Contract of a task in a form of a user interface, or its next revision. It takes the revision that the form showed and refuses a newer one, takes every list as it is given and keeps the fields that a form does not have. `--draft` prints what the form starts with. The result waits for approval like every candidate. An agent still uses `workflow plan`.
- `agent-loop workflow scope <task>` names the files outside the scope of the Contract that can notice a change inside it, as the project map knows them. A directory in the scope counts with all its files. It says how many files the map covers, and when the map is missing, damaged or older than the files.
- `agent-loop workflow context <task> --explain` says why the agent got its context: which guidance, rules and earlier cases Recall took or left out and for which reason, and what could not be read or had no room. It says when Recall compiled that for another revision of the Contract.

## [0.26.1] - 2026-12-30

### Added

- `workflow history <task> --format json` has two new parts. `events` is what is recorded about the task in one list, the newest first: its card, every Contract revision and the decision about it, the Run of each revision with its stage results and the stops a human answered, and what was learned. An event whose owner recorded no time has `at: null` and stands at the end. `flow` is the plan of the current Run as a graph: its stages with their status, the routes the plan allows and the ones the Run took. `unreadable` names the parts that could not be read.
- The same command answers for a task that has a card but no Contract yet, and reports an error as JSON. Its document has `schema_version` 1.0 now.

## [0.26.0] - 2026-12-30

### Added

- `workflow status <task> --format=json` reports in `human_actions` what a human can do without being asked: the board move that pauses the task and the Run to give up. The decision of a paused task names the move that continues it as `task_validity.resume`. A user interface can offer both without reading a command text.

### Changed

- **Breaking:** A card a named human moves from a lane of work to BLOCKED pauses its task, as a move back to READY does. The default board permits no move from DOING back to READY, so a running task could not be paused there, and the agent went on while the card was in BLOCKED. A task whose card is in BLOCKED that way asks for a decision at the next `enter` or `finish`.
- Requires `voku/agent-kanban` 0.6.1. With it, `agent-loop board card update --clear=<field,...>` empties a card field, and a brief with a line that starts with `## ` is refused instead of being cut off there.

## [0.25.1] - 2026-12-30

### Changed

- Requires `voku/agent-map` 0.26.22. With it, `agent-loop map impact`, `map context` and `map tests` of a constructor find the `new` that runs it, also in a parameter default, and `map tests` finds the tests that call a function.

### Fixed

- `enter --target <Class>` lists the files that only read a constant or an enum case of the class. Before, a file that used nothing but `Limits::MAX` was missing, because the project map did not record such reads. Run `agent-loop map build` once: an older map gives the old answer until a source file changes.

## [0.25.0] - 2026-12-30

### Added

- `agent-loop setup migrate` rewrites every file on disk that has the format of an earlier version: the board (cards, directories and `kanban.config.json`), the Learning outcome history and the manifests of the installed agent assets. The package that owns a file decides what changes. `--check` changes nothing, prints the list and exits with 1 when something is to be done; `--format=json` prints both as JSON. If one file needs a person, nothing is changed.
- The check runs by itself. `enter`, `finish` and `quick` stop with `<command>.migration_required` and name `agent-loop setup migrate` as the next action. `setup status`, `setup doctor` and `setup host-status` name it too.

### Changed

- **Breaking:** Requires `voku/agent-kanban` 0.6, `voku/agent-learning` 0.28, `voku/agent-recall-compiler` 0.32 and `voku/agent-session` 0.7.8. The first three no longer read the files of earlier versions. Run `agent-loop setup migrate` once after the update; see [UPGRADING.md](UPGRADING.md).
- `agent-loop session list --format=json` prints JSON, `agent-loop session <command> --help` prints the help instead of running the command, and an unknown option is refused.

### Fixed

- Every `agent-loop workflow` command reads `--by=me` as well as `--by me`, and `--format=json` as well as `--format json`. Most of them refused the first form as an unknown option, `workflow report` and `workflow history` even for `--format`, although `quick`, `enter`, `session` and `setup` accept it.
- `setup doctor` names the PHP extension `pdo_sqlite` when it is missing. Without it `map build` fails with `could not find driver`.
- A manifest of installed assets that is damaged or cannot be read stops `enter`, `finish` and `quick`, and `setup migrate` and `setup host-status` name the file. `host-status` ended with exit code 1 and without JSON. The typed install plan is blocked too, because nothing says which files were changed locally.
- A command that refuses the files of the project, for example `board summary` on a board with a symbolic link, prints the reason. It printed a PHP stack trace.

### Removed

- **Breaking:** A manifest of installed assets with version 1 or 2 is refused. `setup migrate` rewrites version 2. Version 1 never recorded where a file came from, so the command removes that manifest, keeps the installed files and names the `install-assets` command that takes them over.
- **Breaking:** Compiled Recall output in a shared `current` directory is no longer read. Each task has its own directory, `<recall root>/<task-id>/`. Delete an old `current`: `verify` without a task id still checks it.
- `kanban.config.json` no longer knows `legacyCardDirectory`.

## [0.24.14] - 2026-12-28

### Fixed

- `agent-loop map discover` and `map impact` read the project map at `ProjectLayout::mapRoot()` (`.agent-loop/map` by default, or `paths.map_root`). The binary used to intercept those commands and look under `.agent-map/`, so the investigate skill's `map discover --limit=10` failed on a default layout unless `--index` was passed. `map help` also printed the architecture-discovery overview twice.
- `enter`, `finish`, and `quick` treat `--help` or `-h` anywhere in the arguments as a help request. `enter ABC-123 --help` used to fail with `Unknown option: --help`. `enter --help` and `finish --help` now include a working `--format=json` example.
- Top-level help names the map commands agents actually run (`scope`, `context`, `discover`, `impact`, `tests`, `history`, plan commands, `help`) and the pipeline commands `recover` and `remote-validation`. `edit help` says `--map-index` defaults to `ProjectLayout::mapIndex()` under the umbrella map root. `workflow help` describes `interaction`, `history`, and `process-review`.

## [0.24.13] - 2026-12-28

### Fixed

- `finish` of a `quick` task in its own worktree (`contract.workspace: "isolated"`) judges only that worktree. A file outside the scope that was changed there passed if the same file already had uncommitted changes in your checkout, and earlier changelog lines in your checkout made room for more lines of the fix. In the other direction, `finish` refused a correct fix when you kept working on such a file. `finish --workspace` of a fast-path task follows the same rule.
- After you approve a follow-up change to a finished task, `enter` no longer asks whether the board still wants the task just because `finish` had archived its card. It recognises that card by the new note `Archived by: standing:agent-loop`, brings it back, to the active lane where the board permits the move, and says so in one line. If the board refuses to restore the card, the question stays. A card that a person archived still leads to the same question or result as before, and so does a card that `finish` archived before this version.
- The result of a quick fix no longer lists files that you had already changed before it started, such as those of an earlier fix that is not committed, as its own changes outside the Contract scope. `finish` and the review page show them on their own as `Already changed before this task` and leave them out of the number of changed files. A file that was edited again since the start still counts as outside the scope.
- `finish` names each LearningNote that the task got at its start and whose recorded evidence in the task's scope has changed since then, for example because the task added a case to the test that proves the note. It names the changed files and says how to repair or retire the note. It said nothing, and Recall withheld the note from the next task, or blocked that task when the file was gone. `quick` and `enter` warn when Recall withholds matching notes, with title, id and state; only the `finish` of that task named them. `workflow plan` does not name withheld notes yet.
- A build that `agent-loop pipeline recover` reopened is told so: its prompt names the changed files, the `git diff` command that shows the change, and what the reviews of the earlier candidate remarked, marked as from before the change. An agent in a fresh context got an ordinary build prompt and could not know that the workspace already held a new edit. There, `on_current_candidate` of a note now goes by the changed workspace, not by the earlier candidate.

## [0.24.12] - 2026-12-28

### Changed

- The code-review, simplify-review and simplify-audit skills point to `agent-loop-investigate` for the choice between text search and the map when they look up callers and code; they named only or mainly map commands. The example for same-named methods in `agent-loop-investigate` shows the map as an alternative to reading each match, not as a second step. What a review or audit must check is unchanged.
- Pull-request CI cancels a superseded run of the same workflow, and Skill checks, the guidance-consistency dogfood and the release-upgrade proof run only when their inputs change. `ci.yml` still runs on every pull request, and a main, tag or release run is not cancelled. A typical source pull request no longer starts Skill checks unless `resources/skills` changed.

### Fixed

- The `agent-loop-investigate` skill searches a name with `rg -F`. Without it, the backslashes of a qualified PHP name are regex syntax, so the search failed or found nothing.
- `workflow plan --supersede` drops the two acceptance criteria that `quick` writes into its Contract when the new revision leaves the fast path. The approval card asked you to approve "Surgical change applied within declared fast-path scope" for a task that no longer has such a scope, and the build and the reviews then had to meet it. Without `--acceptance` the card now says that no criteria are stated and lists the two as removed, with the observations that belong to them. All other criteria stay. A criterion with exactly the same text as one of the two goes too, even if you stated it before; give it again with `--acceptance` to keep it. As before, `--acceptance` replaces the whole list. Contracts of `quick` itself are as before. `TaskContractStore::reviseKeeping()` follows the same rule.

## [0.24.11] - 2026-12-28

### Added

- `ExecutionFlowProjector` gives embedding hosts such as agent-ui the execution plan of a Run as a graph: its stages with their state, the routes the plan allows, and which of them each accepted result took. The reviews of a review round are independent there. The plan stores them as a chain, so a host that drew the transitions of the plan showed parallel reviews one after another.

### Changed

- One skill, `agent-loop-investigate`, says when an agent uses text search and when the map. For a known file, name or literal, text search is enough; the map is a choice for relationships that text search cannot establish. It required the map for a PHP name before, and the investigator subagent, the surgical-builder subagent, the surgical-edit and task-start skills, the agent assets reference and the discipline hook each carried their own version. Task start still asks for the affected callers and tests before planning, and for other readers of a changed persisted field. When `agent-edit` is required and what governed preparation needs from a map are unchanged. Projects get the new texts with their next `setup install-assets`.

## [0.24.10] - 2026-12-28

### Added

- The planning skill tells the agent when a fresh reviewer should challenge the plan before you approve it: when an important requirement leaves open what it covers, what should happen or how it is checked, when requirements conflict, or when it touches access, personal data, money or deletion, even if it is clear. The agent then has the plan reviewed before it asks you. The workflow skill, often the only one that agents load, now leads to this advice. The agent judges the meaning: words such as "all", "any" and "no" are never a reason on their own. It is advice and no new stage. The blind-spot skill says what blocks a plan: a missing file, an undecided requirement (shown with a counterexample), a contradiction, or a goal that the criteria do not reach. Its rule fitted only finished changes, so a reviewer noticed an endless criterion and still let it pass. After the update run `setup install-assets --agent=<agent>` and start a new agent session.

## [0.24.9] - 2026-12-28

### Added

- After the investigation agent-loop says that the same agent context may go on with the first build, and which one it is. It named only the stages that need a fresh context, so a new agent read the same files again: 88 % of the lines the build read in a recorded Run. `pipeline stage --context-id <id>` with the id of the investigation leaves out the Recall text that this context already has. The reviews keep their own fresh contexts, and a repair gets no such hint.

### Changed

- A repair, and any other stage that changes code after a build of the same Run, gets the short Recall briefing that reviews already get. Recall is usually compiled before the first build, so the method list of the full briefing had wrong line numbers by then. In a recorded Run that is 26 instead of 42 KB, and the repair prompt shrinks from 70 to 54 KB. The prompt names the file with the full briefing. A Recall compilation without the short briefing is used as before.
- When a check runs on an exported copy of the candidate, its message also names the way out after a merge of main: move the Contract's base commit. It named only the preparation of ignored files, which changes the Contract and needs a new approval.
- Requires `voku/agent-edit` `^0.9.0` (was `^0.8.6`), which no longer supports `voku/agent-map` before 0.26.15. agent-loop already needed that version, so nothing changes for your project unless it requires agent-edit itself: then allow `^0.9.0` there.

### Fixed

- A review finding stays open when its repair fails the validation. The next attempt, which can run in a fresh context, got only the output of the failed command and no longer the finding it was started for. It now gets both, and the finding is marked as one on the rejected candidate that no review has judged since. When the repair goes back to the rejected candidate, the review gets its finding again, with the rebuttal if there is one; it reviewed that candidate as if for the first time.

## [0.24.8] - 2026-12-27

An agent that continues a task gets what is already known about it: findings, answers and notes, also after a question or a new Contract revision. A stopped decision and `workflow report` show what is open. After the update run `setup install-assets --agent=<agent>` and start a new agent session, so that the agent gets the new instructions.

### Added

- A task names the architecture rules that are linked to its code. When a PHP file of the scope carries `#[Rule(...)]` of `voku/itp-context` and the project has `vendor/bin/itp-context-summarize`, `quick`, `workflow context` and every stage of the pipeline name that command for the file. It prints the rule with its reason, its decision record and what to check before a change. An agent had to notice the attribute by itself. agent-loop does not run the command and does not read the rules; a directory or a pattern in the scope is not searched.
- `workflow report <task-id> --format card` prints the short form of the report, to pick a task up again after a break or in a new context: goal, Contract revision, last accepted state, the files its results name, the latest result of every check and review, and what a review that did not pass asks for. It comes from the report data, needs no file of its own and changes nothing. It marks a result from before the latest build, a hardening that changed files, or a recovery, counts the results, findings and remarks it leaves out and never says that a finding is resolved. When the history is damaged, lacks an evidence record or names another Run, Contract revision or plan, it shows no result.
- The verification receipt in `workflow report` names its Contract revision when that is not the current one; it read as if it belonged to the task as planned now.
- `workflow report` now shows what the pipeline of the Run recorded; a Run with several build and review rounds showed only `Review: stale`. The text lists the latest result of each review. JSON, additive: `pipeline` with `status`, `retired_as`, `current_stage`, `current_attempt`, `attention`, `accepted_state`, `files`, `excluded_files`, `stages` and `results`.
- The page of `workflow report <task-id> --format html` starts with `Where the Run stands`: the last accepted state, the latest check and review results, and the findings that are still open. It showed the plan, the checks and the history, and nowhere what is open now. It is the pipeline part of `--format card`, from the same report. ([Offline Run report](docs/workflow/decision-explanations.md#offline-run-report))

### Changed

- The learning guidance names a place for a lesson that no test and no PHPStan rule can hold: an ADR in the project's folder for them, linked with `#[Rule(...)]` of `voku/itp-context` to the class or method it is about. It named only a deterministic check, so such a lesson stayed a Finding that a later task gets only when its scope matches. ADR 0001 is the first one, made from three Findings of this repository.
- The managed block in a project's `AGENTS.md` states the rules of `quick` itself. It told agents to read `quick --help` first, and in four of six measured small fixes that was a step of its own, which sends the whole context again; with the rules in the block it was none in six. The block is about 600 characters longer; run `setup install-assets --agent=<agent>` to get it.
- `quick` leaves room for the changelog entry of a fix. It allowed two files, which the code and its test fill, so none of six measured small fixes got an entry; when only the limit was lifted, three of three agents wrote one afterwards and were refused by `finish`. Now `quick` puts the project's own `CHANGELOG` (`.md`, `.markdown`, `.rst` or `.txt`) into the scope by itself, or says why not, for example because it is not committed yet. It does not count as one of the two files. Its lines count towards the limit of 60, except those that were uncommitted before the fix began. Without `--verify` it brings only a check for conflict markers and no longer the project's declared checks, also when it is named beside PHP files with `--file`.

### Fixed

- `finish` says when it did not record the Recall outcomes it was given. On a closed or retired Run, or while another decision comes first, it dropped the `--recall-outcome-draft` without a word and reported success. It now names them as `Not recorded`, with `finish.answer_not_recorded` in the JSON, as it already does for the review acknowledgement and the Learning decision. The same draft again is not refused once Recall has logged it.
- `quick` and `enter` say when nothing checks your commits. Git does not copy hooks into a new clone, so a fresh checkout had the commit rules of `.agent-loop/githooks.json`, such as the required `WHY:`, but no hook that applied them; only `setup doctor` said so. The warning `quick.git_hooks_inactive` or `enter.git_hooks_inactive` names the command that activates the hooks, to be run after `finish` and before the commit. It stays silent when Git runs any `commit-msg` or `pre-commit` hook.
- After all stages of a Run passed, `enter`, `workflow status` and `workflow status --all` name `agent-loop finish <task-id>` as the next command. They said `perform the approved host-native implementation` and called it host work, although the change was done and reviewed; an agent that edited something because of it had to repeat the checks and reviews. A failed validation, other gates and the `manual` profile keep their next step. When `finish --format=json` stops there with an error, it names the reason and not itself.
- The stage that changes the code gets what the earlier stages of its Run noted. The prompt of a `build` carries the accepted summary of `investigate`, and the prompt of a repair also those of every build before it, as untrusted data of at most 4 KB each and 16 KB in all. Until now neither reached any later prompt, so a build in a fresh context started without the investigation. `investigate` and `build` are told who reads their summary and what belongs in it. Reviews do not get these summaries, so that they judge the change and not its explanation. What each stage gets and adds is in `docs/execution-runner-boundary.md`.
- `pipeline recover` prints no PHP message on PHP 8.5. The first recovery of a Run, and one of a Run without an accepted result, triggered `Using null as an array offset is deprecated`; where PHP writes messages to stdout, that made the JSON output unreadable.
- `finish`, `enter` and `workflow status` say why a declared check failed. They said only `(failed)`, although `finish` had stored the output, so an agent ran the check again to see it. The next action now has one line of details: the first error that `finish` recognised, else the end of the output. When `agent-loop repair <task-id>` has more, it names that command; the default JSON has it as `verification.repair_action`. For a PHP script that dies, the message is stored and no longer only its stack trace. A failure of an earlier Run, another Contract revision or another check is not shown, and `repair_action` is no longer given for it in the `--details` JSON either.
- A review that asks a question still knows what it had found. When a re-review stopped to ask, its next attempt, which runs in a fresh context, got the answer but neither its own open finding nor the changes since, and it was told to review everything as if for the first time; an answer of the repair that disputes the finding was lost as well. The last verdict counts now, and a question does not replace it.
- The approval of a new Contract revision says where the work so far stays when each Run has its own worktree (`contract.workspace: isolated`). The new Run starts in an empty worktree, and the changes made under the earlier revision stay in the old one; neither the approval nor `enter` said so. The approval now names that worktree, and `enter` warns with `enter.earlier_worktree_holds_work` until the new Run has changes of its own.
- `quick` says at the start when its files already have uncommitted lines, and `finish` no longer asks to undo them. All uncommitted lines of a file except a changelog count towards the limit of 60, also those that were there before, because agent-loop cannot tell who wrote them. With 63 lines of unfinished work in the file, `finish` refused a one-line fix and said to undo lines, which meant that work. `quick` now warns with `quick.earlier_lines` how many of the 60 are left, and the refusal says up to how many lines were there when the task started and to keep them. The limit itself has not changed; `docs/adr/0002-every-uncommitted-line-counts.md` says why.
- A repair is told which line numbers of its Recall briefing can be wrong. The briefing lists classes and methods with their line ranges and is not compiled again after a build, so the ranges of the changed files no longer fit: in one recorded repair prompt 129 of 457 method positions were wrong. The stage prompt now says so and names the changed files that the briefing lists. A build that starts again after a question gets the sentence too, because its earlier attempt can have edited files.
- A change request keeps its reason until the Contract is planned again. `enter`, `workflow status`, `workflow context` and `workflow report` (text, card and JSON) now say who asked for changes on which revision, and why, marked as the person's own words; `enter` and `workflow status` have it in the JSON as `change_request`, the report as `contract.change_request`. They said only `rejected`, so an agent in a new session planned again without knowing what was wanted. The next approval says that its revision follows the change request; it said that it answers the request, even when no Contract field had changed.
- `quick` and `workflow context` show the validated Findings about the files of the task. Recall selected them and wrote them into its briefing file, but neither command printed or counted them, so an agent read `Project rules for these files: none recorded` and did not learn what an earlier fix had found. Each of at most three now has one line with its conclusion, id and date, the best match for the goal first, marked as an observation to check against the source first. A small budget leaves them out first and counts them; when agent-learning could not list them, `workflow context` says `unknown`.
- `quick` counts every changed line towards its limit of 60. A line that starts with `++` or `--`, such as `++$i;`, looks like a file header in a patch and was not counted, and neither was any line of a file marked `-diff` or shown through a `textconv`, so a larger change could close without a review. The count now comes from Git's own numbers. For a binary file or one marked `-diff` Git has none, so `finish` refuses to close such a change as a small fix and names the file.
- A new Contract revision still knows what the task had found out. It usually starts a new Run, and the agents of that Run got neither the review finding that had made the revision necessary, nor what a person had answered, nor the investigation; the text existed only in the archive, which nothing named. The prompts now carry the findings and remarks that no review judged since, the questions with their answers and the notes, each with revision, Run and stage, as data to check against the new Contract and the current code. No passed check or passed review is carried over.
- A `quick` fix says that nobody reviewed it. Its report read `approved by fast-path-preapproval` and `Review: warn`, which sounds like a decision and a review. `finish` now states it in the text and, as `not_reviewed`, in the JSON; `workflow report` states it beside the approval and the review, and `--format card` beside the approval. A review that a person acknowledges by name reads as before.
- The text of a complete `finish` suggests a Finding that later tasks get. Its `learn capture` command had `--scope` only as an option, and a Finding without it reaches no later task; nothing said so. The command now names the files of the task, without the CHANGELOG, and says to change them to where the lesson applies. When the Run has just recorded a Finding, the text names its id and the command to classify it; it asked to record one, and only the JSON had these facts.
- The decision about a stopped stage shows what you have to judge. When the review budget is used up, the text, `human_decision.brief` and the decision page quote the blocking findings of every review that asked for changes in the last round, each with its id, its message and where it is; the text and the brief had only the summaries of these reviews, and the page had neither. The decision page (`enter --visual`, `workflow explain --card`) also quotes the message of the stage, a question in full; it asked for an answer without showing the question and pointed to `subject.message`, which a page does not have. `Inspect first` then names `workflow report <task-id> --format card`, which lists the findings; it named `pipeline status`, which does not. JSON, additive: `human_decision.subject.blocking_findings`. An explanation saved for such a decision before the update counts as outdated when a review recorded a blocking finding.
- `workflow process-review` and the HTML report no longer count the automatic approval of `quick` as a decision. They reported one recorded decision for a task that no person had decided about. A person who approves a later revision still counts once, and the history keeps the automatic approval.
- `workflow report` shows what a person answered to a question of the Run. The card and the page printed the question as if nobody had answered it, and no report had the answer; only the prompt of the next stage did. The card and the page now say who answered and print the answer below the question, the text lists every answer of the Run, and a record that cannot be read is named. JSON, additive: `pipeline.results[].answer` and `pipeline.unreadable_answers`.
- An answer that a person gives in a Run stays known for the rest of it, together with the question. Until now a `build` that asked got the answer without its question, a second question replaced the first answer, and an answer to `investigate` reached no build. `investigate`, `build` and `hardening` now get every stop with its answer, also the answers to a review budget or a failed validation; a review gets those it had a part in. Each question and each answer takes at most 4 KB, all together at most 16 KB; when that is not enough, unanswered stops and long reports give way before an answer does. An answer that is due now has its own section in the prompt and stands only there; the question names that section. With the answer beside the question too, as in #2118, the prompt after a question of a `build` had 5,856 bytes with an answer of 126 bytes and has 5,742 now; with one of 2,031 bytes it had 9,666 and has 7,647. An answer of 126 bytes saves the same 114 bytes after a question of `investigate` or a review, an exhausted review budget and a failed validation. In tokens, the reference included, that is about 25 for the short and 420 for the long answer, an approximation with two public tokenizers. An answer of one word saves next to nothing, and costs up to 9 tokens more where the heading of its section is long. A list that is shortened for length fills the freed room with older stops, so such a prompt can also grow.
- `workflow report` counts only the checks of its own Run. A verification receipt of another Run with the same task, revision and command counted as passed when the Session was gone. The report still shows such a receipt, says that it does not belong to this Run, and has `verification.belongs_to_run` in the JSON.
- When a declared check fails, the pipeline names the checks after it that did not run. It stops at the first failure and named only that one, so a repair could take the other checks for passed and learned of a second failure only after another build and validation. The new line `Not run after this failure: …` stands in the output, in the repair prompt and in the recorded result.
- The HTML page of `workflow report` says when nobody approved or reviewed a `quick` change, as the text already does. It showed only `fast-path-preapproval` and `warn`. It now also names who approved the Contract and who acknowledged the review.
- A repair that stops still knows what it has to repair. When a `build` or `hardening` that a review sent back asked a question, reported a blocker or failed, its next attempt got the human answer but not the findings, so an agent in a fresh context did not know what was broken. It now gets the findings again, with the remarks of the reviews that passed, also after several stops in a row. A finding is not shown once the repair registered another candidate, and no longer after `pipeline recover` reopened `build` for a changed workspace. After an exhausted review budget the repair now also gets the remarks of a review that passed in the last round.
- A build is told that its checks run by themselves right after it submits. By default its prompt said that `verify` runs them, which comes after the reviews, and no prompt asked the agent to leave long checks to that run. In two measured Runs the agent first ran the full test suite itself, and agent-loop then ran it again on the same files; in one of them the wait was longer than the prompt cache lives, so the whole context was paid for again. The prompt of a `build` or `hardening` now says when the checks run and that a failure comes back with its output. It asks the agent to run the checks that cover its change and to leave long ones to that run, and says when an acceptance command is not part of it.

## [0.24.7] - 2026-12-27

### Changed

- Require `voku/agent-recall-compiler` `^0.31.7` and `voku/agent-skills` `^0.3.8`. The continuation recipe asks agents to recheck repairs and seek a fresh review when permitted. The evidence report highlights what a human should inspect first.

## [0.24.6] - 2026-12-26

### Fixed

- `setup apply --accept=planning` warns on stderr when another planning setting remains invalid or a `manual` prose review recommendation conflicts with required reviewers. Previously it could report success without drawing attention to the remaining problem. The warning also appears in dry runs; JSON, exit codes and saved sibling settings are unchanged.

- The short text of a Contract approval no longer asks you to clarify something when there is nothing to clarify. `Clarify before approval: Compare the self-asserted attribution text …` came with every revised Contract; now it comes only when a revision was approved before. `human_decision.brief` leaves the note out in the same cases. The full card (`--details` and `human_decision.card`) still has it for every revised Contract.

## [0.24.5] - 2026-12-26

### Added

- A Contract approval shows a small before/after table from the agent's explanation: the situation, how it is today and how it will be. It showed no table; you had to open the explanation to see one. Markdown gets columns; in a terminal the cells stand below each other, and `Before = After` marks what stays the same. A table with more than 3 columns or 8 rows stays on the page, and the approval says so. `workflow explain --template` starts with such a table for a Contract approval, and `brief.rewrite` asks the agent for one when it explains a decision whose outcome is known. The agent writes the content and agent-loop does not check it. JSON, additive: `decision_visual.agent_explanation.table`, and `table` (its rows as text) on an entry of `brief.human.blocks`.
- The approval says how to get a diagram: tell your agent "Draw this change as a diagram." When the page already draws one, it says that instead; with `interaction.human_explanations: never` and no saved explanation it says nothing. The agent offers one with other decisions too. [Decision explanations](docs/workflow/decision-explanations.md#ask-for-a-diagram) describes it.

### Changed

- `workflow explain --format text` prints a table in the same way, cells below each other. It printed each row as one long line, `Column: x | Column: y`.
- The before/after diagram of a Contract approval is optional now: the agent draws it when a flow or a structure changes, or when you ask. `decision_visual.agent_explanation.diagram` stays. After the update, run `setup install-assets --agent=<agent>` and start a new agent session, so that the agent gets the new skill.

## [0.24.4] - 2026-12-26

### Fixed

- `finish` says when it did not record your review acknowledgement or your Learning decision. It dropped the answer without a word and reported `mutation_status: accepted` while another decision was open (a changed `.agent-loop/init.json`, a dropped card, a new Contract revision without approval) and after the Run was closed or retired. The text now names the answer as `Not recorded` with the reason; the JSON has `mutation_status: refused` and `error.code: finish.answer_not_recorded`. An answer that is recorded already is still accepted, and these cases keep their exit codes. `finish --finding` also records nothing and closes nothing when the review acknowledgement in the same call is refused, for example because someone else gave it before, or when `finish` refuses another option of the call, for example a mistyped one, and exits with 1 then; on an open Run it closed the Run, reported `accepted` and exited with 0.

## [0.24.3] - 2026-12-26

### Fixed

- When a changed `.agent-loop/init.json` stops a task, the decision asks whether to undo the change or to keep it. It names every place that changed, a commit and the working tree each on its own, with the command that shows the change there. When Git cannot compare, it says why. For a link it names the target; otherwise, if a commit has the file, it names the command that prints that version. The approval of the revision that keeps the change shows the same. When a review report was already stored, 0.24.2 asked for the acknowledgement of that report instead, and that answer did not let the task go on. Without a report it offered only to perform the reported action.
- While that question is open, `finish` records no review acknowledgement or Learning decision and shows the question instead, and a host offers no form for them.
- `workflow status` reports `blocked` with exit code 2 for that question also while the generated Recall files are missing. It reported `incomplete` with exit code 0, although `enter` and `finish` already stopped.
- The card page of `agent-loop workflow explain --card` says that approving a revision also accepts a changed `.agent-loop/init.json`. Before, only the text output and `human_decision.brief` said it.
- JSON: `human_decision.subject` of this decision has `project_config_changed`, `project_config_change` (`in_working_tree`, `in_commit`, `checkout`, `new_worktree`, `edited_before`, `views` with `place`, `shows`, `command` and `link`) and `fast_path`; the subject of the approval, which already had `project_config_changed`, now has `project_config_change` too. New choice id: `undo_config_change`.

### Changed

- Lock `voku/agent-map` 0.26.20 → 0.26.21; the constraint is unchanged. `agent-loop map tests` suggests `--filter` only for methods that PHPUnit runs as tests; it also suggested data providers and helpers, with which PHPUnit ran no test. On a map without call data (built without PHPStan), it says `Tested: Unknown` with the reason instead of `No tests found`. When `map query` finds nothing on a map of single paths, it names these paths. In the JSON of `map file`, `map query` and `map context`, `native_return_type` holds only the declared type; a type from PHPDoc is in `phpdoc_return_type`, parameters likewise. This concerns maps built without PHPStan, and plain functions in every map. A stored map keeps the old values until you run `agent-loop map build` once.

## [0.24.2] - 2026-12-25

### Security

- An agent could change who approves its work, in a task that no human approved. `.agent-loop/init.json` decides this (`contract.approval`). `agent-loop quick` approved a Contract for that file by itself, and `workflow approve --delegated` did so when the scope named a link to it. A change of the file during any other task was hidden: `finish` reported `complete`, and after a commit the agent could approve the next task. Now `quick` creates no Contract for the file, and `--delegated` refuses links to it, and also a Contract whose base commit has another version of the file than HEAD. Both approvals record what the file holds, and the Run does not close once that changed: undo the change, or let a named human approve a new revision. `finish` lists a change of the file, and of `.agent-loop/githooks.json`, as outside the scope; a `quick` task is refused then. A Run that a named human approved still completes with such a change, and after a commit the new setting counts for the next task: look for `.agent-loop/init.json` in the change before you merge it. [Human authority](docs/workflow/humans.md#the-project-config-needs-a-human) has the rules. An agent with commit rights can still commit the setting outside of a task; as before, Loop does not check who made a commit. For a Run that was approved before this version, only the list of changed files shows the change.

### Added

- Before a Contract approval, a developer first reads what the change is about. `human_decision.brief.human` is the brief for the person who decides: the agent's saved explanation (why, what is built, why this way, what stays open; marked as unchecked), then the Contract. When no explanation is saved for the current state, a row says so and names the command for the agent; you can approve without it. `interaction.human_explanations: never` in `.agent-loop/init.json` turns the row off. The brief leaves out only what is the same on every approval of the project or names test files: test files and their patterns, commands that only run them (when the project runs all its tests before each review anyway), the project's own checks, review and workspace settings, and one-word names of who planned. One row counts that by kind. Limits, criteria, warnings, unknowns, waived interview questions and every other check are shown. When `.agent-loop/init.json` changed since the earlier revision, none of its settings is left out as usual, and a sentence says so: look at the file then, because no card shows all of them. The text output of `enter`, `finish`, `workflow plan` and `workflow status` prints this version, and agents get it as context for theirs. `brief.lines`, `brief.markdown` and `brief.blocks` are unchanged. The text output of `enter --visual` opens the saved explanation when there is one, as the JSON answer does. See `docs/workflow/humans.md`.

### Changed

- An agent explains a decision before it asks you, instead of pasting the card. `human_decision.brief` is now its context (for a Contract approval the part `human`, see above), and the new field `brief.rewrite` is the reply a person would give to it: "What?" ("Was?" in German). It asks for the decision again in the agent's own words, written with the `developer-communication` skill: what it is about, what happens today and why it needs an answer, what changes, what a yes allows, and every limit, warning, risk and open question that could change the answer. Tests, experiments, checks, file lists and identifiers stay out unless the answer depends on them. The text closes with the exact question, what each choice does and the full-card command. agent-loop does not check the agent's version, so a fact can be missing there; the text says that these are the agent's words and that the answer applies to the full card. Ask for the original or run the full-card command when in doubt. A terminal still prints the card itself, for a Contract approval the version described above. The choice commands and what an approval covers are unchanged. After the update, run `setup install-assets --agent=<agent>` and start a new agent session: the skill that 0.24.1 installed still tells the agent to paste the card, which keeps working.
- The `agent-loop-workflow` skill lets an agent choose the task ID in a project without a board and without a ticket: a short, descriptive one that is not used yet, such as `fix-nth-split`, which it names when it asks for the Contract approval. It said to stop and ask for an ID, so no plan was written. With a board or a ticket the ID still comes from there.
- Require `voku/agent-recall-compiler` `^0.31.6` and `voku/agent-learning` `^0.27.3`. The Recall briefing of a task shows up to three validated Findings about its paths; until now a Finding reached a task only after somebody had made a LearningNote or a Proposal from it. A task on a directory gets the LearningNotes on files inside it. It stops at such a note when the evidence file is missing; [UPGRADING.md](UPGRADING.md#stricter-checks-for-tests-and-for-agent-loopinitjson) links the repair. A briefing for a task without files has the project-wide rules.

### Fixed

- A repair after a review gets what the reviewers remarked without blocking. When one of the two reviews passed with remarks and the other asked for changes, the repair saw only the second one; the remarks went to the Learning step after the code was done. The repair prompt now also holds the observations and the INFO and WARN findings of each review that passed the same candidate, and asks the repair to fix what this change causes and a small change in the approved scope removes, and to name a reason for each remark it leaves. A repair that only disputes the finding is told to change nothing, because the fresh review gets the rebuttal only for the unchanged candidate. A review that asks for changes is told to record its remarks as `--finding` with INFO or WARN; `--observation` stays limited to a passing review, and its refusal now names that way. The blocking findings come first in the prompt, and the limit for the findings and for the observations of one review is 16 KB each instead of 4 KB; what does not fit is still counted as omitted. It adds no stage, no reviewer and no approval, and the Learning step still gets every remark. Not covered: a repair that a person sent on after the review budget was used up, a repair that goes on after its own question was answered, and the re-review of a disputed finding do not get the remarks of the review that passed. After a dispute that the fresh review upholds, the next repair gets an INFO or WARN finding of the rejecting review only when the fresh review records it again, as before.
- `agent-loop edit verify` finds the target of the edit. Its `target_resolvable` check failed after every edit, with "Method target not found" and the same method as candidate, because it looked for the symbol ID `method:Class::method` as a class name. It still fails when the edit removed or renamed the method. The check could not pass before for an ordinary method, so these cases are closed as well: an edit removes the records and the verdict of the edit before it; a runner that leaves no uncommitted change of a PHP file, and an edit with `--map-root` in another directory, do not pass; and a task does not close when a mapped file changed after its edit was verified, the message names the command to run again.
- `agent-loop edit` keeps the paths and excludes of a stale map unless you name `--map-paths`, `--map-exclude` or `--rebuild-map`. It rebuilt the map for the whole project without excludes, so an excluded copy of a class made the edit fail with "Cannot use conflicted map symbol as edit target". An edit of a class outside the recorded paths is now refused for a stale map as it was for a fresh one, and the message says how to add its directory, or which excludes may hide the class. A map of single files is still replaced by one of the whole project.
- `agent-loop setup host-status` says what `setup sync-policy` changes when it names this command as the next action. It named the bare command, so agents stopped there and asked. `next_action_effects` was `null` there; it now names the commands that the rules block and the files that the step writes, and says that tasks also work without it.
- The Standalone distribution workflow loads its test image `debian:bookworm-slim` from `mirror.gcr.io` when `public.ecr.aws` refuses it. On 2026-12-25 ECR Public answered `toomanyrequests: Data limit exceeded` to several runners, for all three attempts, which failed `Package and accept (linux-x86_64)` on four pull requests. Both mirrors serve the same official image.
- The warning about a missing Search index names at most three files of the map and then the number of the others, such as `and 3 more`. After `agent-loop quick` on a project without a map it listed the files of all earlier tasks, so it grew with each task.
- `agent-loop repair` shows the diff and the `file:line` of a failed PHPUnit test. It read only the first line of the message, so a failed `assertSame()` on an array said no more than "Failed asserting that two arrays are identical". Each of the first five failures now shows up to 18 further lines of its message; where lines are missing, `(more lines: N)` says how many. For a script: `errors[].message` in the JSON answer can have several lines, and `repair_instruction` keeps the first one only. A message with a blank line of its own is cut there.
- A test command that executed no test no longer counts as passed validation. PHPUnit and Pest can exit 0 without a test: for a folder without tests, when every test is skipped, and before PHPUnit 12 for a `--filter` or `--group` that matches nothing. `finish`, the validation stages and `agent-loop edit verify --run-commands` now record such a run as failed, with the note `exit 0, but no test was executed`, and `agent-loop repair` says what to check. `finish` names the note in its next action, and `workflow report` prints it. [Validation evidence](docs/workflow/lifecycle.md#validation-evidence) has the rules.
- `agent-loop workflow <command> --help` shows the usage and the description of that command only. It printed the whole help of `agent-loop workflow help`, about 11,000 bytes, for every command.
- `agent-loop quick` starts a task although the stored proof of a learned rule is out of date. This happens after each edit of `MEMORY.md`: the rules are still in the file, but its stored hash is old, and then agent-learning reads no learning at all. `quick` approved its Contract first and then failed. Now the task runs without learned notes and rules, and one warning (`quick.learning_not_read`) names the changed file and the repair, for example `vendor/bin/agent-loop learn proposal-reanchor --auto`. The `Context:` block, `workflow context` and the Recall briefing say that learning was not read. `finish` and `verify --task-id` accept the old hash for such a task; `verify` also warns. `enter` goes on with a `quick` task in the same way (`enter.learning_not_read`). Every other task still stops at an out-of-date proof, and another error in a learned rule still stops `quick`. An error that is found only after the hash, for example in the learning history or a note without its evidence file, stops the next `quick` after the repair. If agent-learning still has its cache `.derived` from an earlier run, `quick` reads the notes from it without this warning, and `finish` asks for the repair as before.
- The list of changed files in the review names a moved file under its old name, too. Before, `git mv` of a file outside the scope to a path in the scope showed only the path in the scope. The list also has a file with a staged or committed change that the working tree no longer shows, and `agent-loop quick` refuses to finish when such a file is outside its scope.
- After `finish` refused a `quick` task because of more than 60 changed lines, a changed file outside the scope or a missing diff, `finish --format=json` and `enter` named `finish` as the next action, and it was refused again. They now name the command that leaves the fast path: `workflow plan <task-id> --supersede`. `enter` also prints the reason as a warning (`enter.fast_path_refused`). As for a new plan, its text then shows the acceptance-criteria recipe, and its JSON has `references` with the key `acceptance_criteria_prompt`, and `project_planning` and `external_ci` if the project configures them. The text of `enter` now shows all warnings before that recipe, not after it. With `contract.workspace: isolated`, both commands check the change in the worktree of the Run; there `enter` returned exit code 0 after such a refusal and now returns 1. For an undeclared file or too many lines, the refusal text now also names the simpler way: undo your change there, or the lines that the task does not need, and run `finish` again. The start of the text, the limits and all other exit codes are as before; a script that reads `next_action` gets the other command.
- `workflow plan --supersede` drops the three non-goals that `quick` writes into its Contract when the new revision leaves the fast path. The approval card said "No breaking changes" and "No modifications outside declared fast-path scope" although nobody had stated it, also for a requested breaking change. All other non-goals stay. A non-goal with exactly the same text as one of the three goes too, even if you stated it before; give it again with `--non-goal` to keep it. As before, `--non-goal` replaces the whole list. Contracts of `quick` itself are as before. `TaskContractStore::reviseKeeping()` follows the same rule.
- `agent-loop finish` writes the stored review report again after the pipeline review passed. A `finish` before the review stored a report with the warning `missing_review_checkpoint`, and each later `finish` showed "review: pass" and still this warning. Now the next `finish` replaces that report: the warning is gone, and the report names the review, for example `review (context ctx:review)`. The digest of the report changes with it, so use the command that this `finish` prints; the old digest is refused from then on. A report that somebody already confirmed is never replaced, and neither is one that a decision of `workflow learn` is based on. `finish <task-id> --reviewed-report-sha256 <digest>` confirms the stored report as before, without replacing it first. A review that failed, or whose reviewed code is not the code that `finish` sees, does not start this.
- `agent-loop quick` prints the goal, the scope and the validation on one line each. A line break or a terminal escape code in the goal, for example in a goal copied from an issue, could print a second `Next (your change):` line or change the colour of the output. A line break is now shown as `\n` and control characters are removed, as in the `Context:` block. `workflow status` removes control characters from the goal and the acceptance criteria and keeps each `Lifecycle:` row on one line. The next action in the text of `finish`, `enter` and `workflow status`, which can name a failed check, and the check in the text that refuses a pipe in `--verify` are now on one line without control characters too. JSON output is as before.
- `agent-loop repair` counts an attempt only when `finish` recorded a new failure. Before, each call counted. An agent that read the same failure three times got `Bounded repair limit reached` and the order to ask a person, without a second repair. The limit of two attempts for each Contract revision is as before.

## [0.24.1] - 2026-12-25

### Changed

- `agent-loop finish` names the reasons below a `Blind-spot audit:` that is not `ok`, at most five. It printed only the status, so agents searched the full report for them. After `agent-loop quick` it says that the Run plans no review stage. The status, the exit code, the acknowledgement and its digest are as before. In the JSON answer only `review_presentation.summary.lines` changes, by these rows.
- `agent-loop quick --help` and the `agent-loop-task-start` skill say what "no change to a public interface" means: names, parameters and types stay, even if their change is requested. A requested correction of behavior is allowed if it keeps security, compatibility requirements and all unrelated results, exceptions and side effects.
- The managed `AGENTS.md` block says to read `quick --help` before the code "or any skill". Projects get it with their next `setup install-assets`.
- Require `voku/agent-recall-compiler` `^0.31.5`. `agent-loop recall compile`, `recall log-outcome`, `recall prompt future-work`, `recall prompt approval-queue`, `review code` and `review blindspots` refuse an option that they do not know and name it. `recall compile` also refuses an extra argument. The version before ignored both, so a mistyped option with a value went unnoticed. A project that sets `paths.learning_root` in `.agent-loop/init.json` now gets its `MEMORY.md` and the PHP constraint of its `composer.json` in the briefing of `recall compile`. The `agent-recall-consumer` skill names this setting, not only `.agent-loop/learning`.
- Lock `voku/agent-map` 0.26.19 → 0.26.20 and `voku/agent-skills` v0.3.6 → v0.3.7; the constraints are unchanged. `agent-loop map context` shows the constructor of a type that the target signature references, if the type declares one itself. The header of the skill `code-slop` is valid YAML again.
- The packaged agent-ui image (`docker/agent-ui`) contains voku/agent-ui 0.34.0 and agent-loop 0.24.0 (was 0.33.2 and 0.23.4).

### Fixed

- `agent-loop quick` refuses a `--verify` value with an unquoted `|` inside a word, such as `--filter Nth|Split`, before it creates a Contract. The shell read such a pattern as a pipe. The check then never passed, and the task could not be finished without a new Contract that a person approves; or, if the text after the `|` was an existing command such as `sort`, `finish` reported a broken change as validated. The message shows how to quote the pattern. A pipe that you mean needs spaces now: `a | b` works as before, `a|b` is refused (#2064).

## [0.24.0] - 2026-12-25

This release has one breaking change: scripts that read `context.lines` from the JSON answer of `agent-loop quick` get the new, shorter lines, or add `--details` for the former ones. [UPGRADING.md](UPGRADING.md#short-context-from-quick) shows both.

### Changed

- An agent can use `agent-loop quick` without reading a skill. `quick --help` says when it fits, in which order to work, and how to change to a normal task with `workflow plan <task-id> --supersede` when the code shows that it does not fit. One new sentence in the managed `AGENTS.md` block points to this help; projects get it with their next `setup install-assets`.
- `agent-loop quick` prints a short `Context:` block that an agent can act on: the location of the methods that the goal names, their callers and tests, the text of the matching project rules, and matching learning notes. Before, it listed the methods of the files in their order until the limit was reached, which could leave out the one to fix, and it did not print a rule that `MEMORY.md` also holds. What is not known is `unknown`. The same lines are in `context.lines` of the JSON answer; `--details` still prints everything from before after them. See [UPGRADING.md](UPGRADING.md).

## [0.23.5] - 2026-12-25

### Fixed

- A skill or role of the project itself was recorded in the asset manifest (`.agent-loop-manifest.json`) with its full local path. A committed manifest named one developer's directory, and installing in another checkout changed it. The path is now relative to the manifest. The next `setup install-assets` rewrites an old entry. A manifest outside the project keeps full paths. 0.23.4 and older report such a skill as missing until their `install-assets` writes the full path back, so commit `composer.lock` together with the new manifest.

## [0.23.4] - 2026-12-24

### Fixed

- `agent-loop edit` works after `quick` or `enter` prepared a project that had no map. Such a map holds only the files of that task, so an edit of any other class failed with "Method target not found", although the same edit works without a map. `edit` now builds the map it needs. A map of directories is kept: if it does not cover the class, the message names what it covers and the options that add a directory without losing its present ones.
- `agent-loop edit` and `edit verify` no longer write PHPStan caches to `.agent-map/` in the project root. They belong to the map folder in `.agent-loop/`. A quick task that was open at the same time failed its `finish` with "Fast-path scope violated" because of these files.
- `agent-loop quick` prepares the map before it creates and approves the Contract. A file with a syntax error, or an invalid `contract.validation.remote_acceptance`, left an approved Contract behind, so `quick` refused to run again after it was fixed. If a later step fails, the message and the JSON answer name the task and `agent-loop enter`, also for a generated task id.
- A `quick` task whose changes outside the scope cannot be recorded, for example because of an untracked link, stops before its Run exists. `enter` continued it as ready, and `finish` then refused every other change that was there before the task.
- The warning about a missing search index says when the map holds only the files of the task, and names the map build that has to come first. The index would otherwise cover only these files.
- The discovery evidence before PLAN keeps the found methods when their context exceeds 12 excerpts, and `omitted` names what was left out, up to its limit of 12 entries. The context of the first method could push the second and third one out without a sign.
- `agent-loop recall compile --help` does not report written artifacts once the installed Recall has a help for `compile`.

### Changed

- When `agent-loop quick` refuses and has created no Contract, `next_action` in the JSON answer is the message itself (`host_work`), which says what to fix. It named `workflow plan`, the way to a governed task.

## [0.23.3] - 2026-12-24

### Fixed

- `githooks.json` stays in `.agent-loop/` when `paths.state_root` moves the state folder. The Git hooks always read it there, but agent-loop took `workflow_hooks` from a `githooks.json` in the moved folder. Those `workflow_hooks` no longer run, and there is no message about it. If your project has such a file, move it to `.agent-loop/githooks.json`, or move only its `workflow_hooks` if a file is already there, and run `vendor/bin/agent-loop githooks trust`. `workflow_hooks` that were already in `.agent-loop/githooks.json` were ignored in every project with a moved state folder. They run now, once the file is trusted; until then agent-loop stops with an error that names the trust command. Projects without `paths.state_root` need no change.

## [0.23.2] - 2026-12-23

### Fixed

- agent-loop requires agent-session 0.7.7. With older versions, two agents that ran `agent-loop session claim` on the same unclaimed session at the same moment could both be told that they own it (#1868).

### Documentation

- [SECURITY.md](SECURITY.md) says what agent-loop stops and what an agent with the same rights can get past, each case tested (#1868).

## [0.23.1] - 2026-12-22

### Fixed

- The Recall briefing in a stage prompt stands inside a Markdown fence that is longer than any run of backticks in it, and the sentence before it says so. The briefing is untrusted project data. Without the fence, a line in it could pass for a heading of the prompt, for the end of the briefing or for the completion marker.

## [0.23.0] - 2026-12-22

This release has breaking changes: old command names fail and name the new one, and saved state from old versions is refused instead of repaired. [UPGRADING.md](UPGRADING.md) names what to change.

### Removed

- Every command has one name (#1868). `init` is `setup`, `board:verify` is `board verify`, and `prompt` is `recall prompt`. `setup install-assets` replaces `setup sync-skills`, `setup sync-subagents`, `setup sync-instructions` and, with `--dry-run`, `setup install-plan`. `workflow transparency` is gone, because the task page of agent-ui shows the same facts, and so is `workflow retention`, which nothing used. An old name fails and says what to run instead. The file `.agent-loop/init.json` keeps its name. [UPGRADING.md](UPGRADING.md) has the table, also for the Make targets.
- agent-loop no longer continues pipeline progress saved before 0.20.108 (#1868). Those files do not say which human answers still apply, and agent-loop guessed. Every command that would go on with such a task now refuses and says to plan it again. Finished tasks and the history stay readable.
- agent-loop no longer converts Claude hooks installed before 0.20.65 (#1868). That version did not record which entries in `.claude/settings.json` are its own. `setup sync-hooks`, install and uninstall refuse and name the files and commands to remove once by hand.

### Changed

- The mode `legacy_inferred` is called `unplanned`, because it means a task without a plan, not old state (#1868). `run_id` of such a task ends in `:unplanned`.
- The 1.0 promise leaves out `board`, `learn`, `recall`, `session`, `map`, `review` and `edit` (#1868). They may change in any 1.x release, with a release note. The first six show the output of packages that are still 0.x, and `edit` is not frozen yet. [docs/compatibility.md](docs/compatibility.md) has the exact text.
- `setup install-assets` works for a project that switches the package skills or roles off and has none of its own (#1868). It stopped with "No subagents roots configured or found". Now it warns, installs the other kind and removes package copies that are no longer wanted.
- The Make include has one target for skills, roles and instructions, `install_client_assets` (#1868). `AGENT=codex` limits it to one client. It replaces 16 targets.
- Require `voku/agent-recall-compiler` `^0.31.3` (#1868). Its `agent-recall-consumer` skill calls `setup paths`; the version before still told agents to run the removed `init paths`.

### Fixed

- The approval card lists a changed check before each review, and a changed proof of an acceptance criterion. When a new Contract revision changed only one of them, the card said "No Contract field changed".

## [0.22.1] - 2026-12-22

### Changed

- Require `voku/agent-map` `^0.26.15`, up from `^0.26.5`. A map no longer contains the files of agent-map's own PHPStan cache, which made it grow with every PHPStan-backed build; an existing map loses them at its next full build. A search result no longer names a map snapshot that its line numbers do not belong to, for example after an interrupted index refresh; an index that an earlier version left in that state needs one `agent-loop map search-index build`. agent-map now refuses a symbols file and a relations file from different builds. The five refactoring workflows test this version instead of 0.26.5.

## [0.22.0] - 2026-12-22

This release has breaking changes for scripts: the JSON answers of `enter`, `finish`, `quick`, `workflow plan` and `workflow status` are shorter, and two steps of the workflow are gone. [UPGRADING.md](UPGRADING.md) names what to change. Whoever follows `next_action` changes nothing.

### Changed

- The JSON of `enter`, `finish`, `quick`, `workflow plan` and `workflow status <task-id>` is short (#1868). An agent reads every answer, and most of each one was the whole run manifest and the decision card, which the next step does not need. The answer now has the next step, the warnings and blockers, the pending decision with its brief, `state`, `run_id`, one state per owner (`states`, with `reasons`) and `verification` with what the open close gate asks for. `--details` adds `manifest`, the complete `context`, `human_decision.card`, the brief's `blocks` and the storage details. While a decision is pending the context is left out, as in text output. Breaking for scripts that read these fields: add `--details`, also to `workflow status`, which knows the option now.
- `enter` leads straight to the first pipeline stage (#1868). It named `pipeline status`, whose only answer was `pipeline stage`. `finish`, `workflow status` and `workflow close` name `pipeline stage` too while a stage is open. `pipeline status` stays the next step where something else comes first, for example a changed candidate.
- `finish` asks for the review acknowledgement and the Learning conclusion in one step when nothing else is open (#1868). The template has `--reviewed-report-sha256` and `--learning`, and the answer has what both need. Two calls close a task instead of three. The separate calls still work.
- The task-start skill says when an agent may use `quick` (#1868): only for a small change the developer asked for in exactly this form.

### Fixed

- A task whose execution plan file is missing no longer closes without its reviews (#1868). `finish` treated such a task as one from before execution plans existed, asked only for the report confirmation and reported `complete`, also when the approved profile requires two independent reviews. Now `finish` and `workflow close` refuse it, accepted risk does not help, and every command names `agent-loop enter <task-id>`, which restores the same plan, so stages already done stay done. The manifest and `pipeline status` report the state as `missing_plan`; it was `legacy_run`. A task that is already closed stays closed.
- While a task waits for a human decision about its card or issue, `enter` no longer creates a removed worktree again and runs no prepare commands for it (#1868).
- Each release publishes the standalone archives for machines without PHP. Nothing started their build after the automatic tag, so the versions after 0.21.39 had none until 0.21.74, and the documented download answered "not found".

## [0.21.74] - 2026-12-22

### Fixed

- `workflow context` and `enter` give the same reason as `pipeline status` when a completed pipeline is compared with a checkout that still holds the base (#2011). The Git actions line said the active pipeline owned the candidate; now it reads `commit denied until the reviewed candidate is adopted (candidate_not_adopted; …)`.
- Workflow reads no longer hash the whole search index (#2010). For an index of 155 MB that was about 0.8 seconds per read, and agent-ui reads every four seconds. The `search_index` reference in the JSON output has no `source` (path and SHA-256) any more; `path`, `state`, `snapshot` and `reason` stay. The stored manifest of an unfinished task shows as `stale` until its next write; for a finished task, `workflow status` and `workflow manifest` name `search_index` as moved after close. Nothing blocks on either.

## [0.21.73] - 2026-12-22

### Changed

- One governed review reads the triage rule once (#1868). The stage prompt, the review skill and the reviewer subagent each repeated it. The stage prompt keeps it, and the review skills hold it in `references/triage.md` for reviews outside a pipeline.
- The subagents `agent-loop-code-reviewer`, `agent-loop-blindspot-reviewer` and `agent-loop-solution-triager` load their skill instead of restating it (#1868). The blind-spot reviewer and the solution triager had a second result format, and the blind-spot reviewer lacked three of the skill's seams: irreversible external writes, the audit trail and unjustified abstractions. Their result is now the one the skill describes. Run `init install-assets` to update installed copies.
- Require `voku/agent-recall-compiler` `^0.31.2` and `voku/agent-learning` `^0.27.1` (#1868). They carry the other half of the prompt and skill fixes below: reviewers get the Recall briefing written for reviewers and may read the repository, and the Learning skills leave the validation of a Finding to a human and use the same learning root as agent-loop.

### Fixed

- The stage prompts of the pipeline no longer contradict themselves (#1868). They state the approved acceptance criteria, non-goals and behavior anchors as instructions; these stood only in the Recall block, which is untrusted data, and were missing when the task has an L2 recipe. A read-only stage is told to follow only the investigating and reviewing steps of the execution contract, and that it must not change any project file. In an isolated Run every stage prompt names the Run's worktree, so an agent that receives only the prompt does not read the main checkout.
- Texts that led to a refusal or a dead end (#1868): `agent-loop-learning-boundary` recorded a captured Finding before a human had validated it, `finish` proposed `--finding-observation` without saying that a human must have confirmed the conclusion, `agent-loop-task-progress` named the next phase instead of following `next_action`, and `agent-loop-workflow` and `workflow explain` pointed to a document that the package does not contain.
- `finish --revalidate` runs the declared validation again when a blind-spot report exists already (#1868). A failure caused by the environment could not be cleared then: `finish` and `repair` advised `--revalidate`, but it did nothing, and only a change to the code or a deleted report helped.
- `enter` and `finish` compare the indexed files with the code map less often (voku/agent-map#257). With a current map, one closing `finish` compared every file 10 or 11 times, now 2 or 3 times; one `enter` that prepares a Run did it 6 to 8 times, now 2 to 4 times. The number depends on the output format and the search index. The comparison that decides whether the map is rebuilt is always a fresh one.
- `finish` reports the map as it is after it was brought up to date (voku/agent-map#257). The `map` and `search_index` references in its JSON still showed the state from before.
- `commit_authority` no longer says the pipeline owns an uncommitted candidate when a completed pipeline is compared with a checkout that still holds the base, because the reviewed candidate lives in another worktree (#1615). `pipeline status <task-id>` without `--workspace`, `pipeline status --all` and `pipeline run` now report `denied` with the new `reason_code` `candidate_not_adopted` and a reason that says to adopt the reviewed candidate first. Commits stay denied in that state; `pipeline_state`, `status` (`candidate_changed`) and `next_action` are unchanged, and every other state keeps its reason. `docs/workflow/lifecycle.md` lists the new reason.

## [0.21.72] - 2026-12-22

### Fixed

- A project that leaves its full suite to external CI no longer gets misleading warnings (#1974). The approval card reports no `remote_acceptance` problem when the Contract leaves every covered command to external CI. A declared project check that the Contract runs before review is no longer reported as omitted. While a plan is pending, `references.external_ci` of `enter` also names the project's `prepare` commands, so the planner can list the needed one.
- The setup wizard names at most three CI files and the number of the others (#1974). It listed every workflow in one sentence. `external_ci.files` in JSON stays complete.

## [0.21.71] - 2026-12-22

### Added

- A project can leave checks to its external CI without a task waiting for them (#1974). `contract.validation.external_ci` in `.agent-loop/init.json` maps each check to the CI file that runs it. A Contract that does not list the check finishes after its own validation and reviews. The approval card, the `finish` result, the report and the review page name the check as left to external CI and not verified. `enter` tells the planner which checks these are, and the setup wizard names the project's GitHub or GitLab CI files. A check the Contract lists still blocks, and `remote_acceptance` is unchanged.

### Changed

- `SECURITY.md` and `UPGRADING.md` say what 1.0 promises and which versions get fixes (#1868). From 1.0 on, only the newest 1.x release gets fixes, and a change that breaks a documented command, its JSON output, an exit code or a setting waits for 2.0.

## [0.21.70] - 2026-12-22

### Changed

- The filter bar of the HTML review page stands above the reviewer results (#1868). It also filters them, but stood below them in "Review hotspots".
- The compatibility document says what 1.0 promises: the documented commands with their JSON output and exit codes, the settings and the durable state (#1868). PHP classes are internal; the services it listed as stable candidates are no longer listed. agent-ui and agent-loop-runner, which use them, require one minor version from 1.0 on. A pull request that changes `src/` now runs agent-ui's PHPStan and tests and warns when it breaks them.

### Fixed

- A search on the HTML review page that matches a review stage by its name, summary or observations shows the findings of that stage again (#1868). It kept the stage but hid its findings. If the search also matches findings of the stage, only those are shown. The "Stage findings" heading is hidden when a filter leaves none of its findings visible.
- The texts around remote acceptance say when it applies (#1974). `pipeline remote-validation` without `--by`, its help and the evidence check name the condition that the declaration covers exactly the plan's acceptance commands. Where only `pull_request` runs count, the host work at `verify` says that the workflow starts only for an open pull request.
- `workflow history` shows the review rounds of a replaced Contract revision (#1991). It read the Run of the current revision only, so a task whose earlier revision needed several rounds looked as if it had passed the first time. A replaced revision now shows the stages, outcomes and `changes_requested` of its archived Run in text, JSON and HTML, also in the bundle and in the HTML page of `workflow report`. A Run whose stage record is missing or cannot be read shows `unavailable` and does not hide the other revisions. `process-review` still counts the current Run only.
- `workflow history` shows who resolved an Attention of a Run, and when (#1991). JSON gains `attention_resolutions` in `execution`; the bundle, which names no actor, leaves it out.
- `workflow history` shows the stages of a Run that continued under a carried approval (#1991). They were missing, because the Run's state stays bound to the revision its plan was made for.

## [0.21.69] - 2026-12-21

### Added

- Add reviewable project planning choices for confirmed prose and evidence-based blind-spot review (#1974). `enter` delivers the committed choices to the planner, and the task-start skill says how to turn them into a proposed review profile.

### Changed

- `contract.validation.remote_acceptance` no longer blocks Contracts with another acceptance list (#1974). When its `covers` keys are not exactly a Contract's acceptance commands, `verify` runs the complete list locally and the approval card says why; before, `enter` refused the Contract with `REMOTE_ACCEPTANCE_CONFIG`. A malformed declaration is still refused. The reference now says that matrix jobs need their full GitHub name, such as `tests (8.3)`.

## [0.21.68] - 2026-12-21

### Added

- `init install-assets` tells a project that uses Codex how to show skill descriptions to the model. Codex 0.176.0 and later list skills by name only by default. The note names the setting for `.codex/config.toml` and stops once that file names the key; agent-loop does not write it.

### Fixed

- Managed decision guidance now uses one link policy for Codex and Claude. Prefer the served decision URL; on WSL use a browser-accessible local path when available. When the host can only show HTML source, keep the terminal decision brief instead.
- The `agent-loop-review-close` and `agent-loop-l2-context` skills no longer ask for a second correctness review after the pipeline's review stages passed on the accepted candidate. The guidance for every other Run is unchanged. Re-run `init install-assets` to refresh installed skills.
- Review and validation repair prompts distinguish an in-scope repair in the current Run from a change that needs the existing Contract decision path (#1868). The approval and scope rules are unchanged.
- `workflow status` returns a JSON error for case-insensitive or whitespace-padded JSON format values that it accepts on successful requests.
- `workflow status` selects JSON errors according to the final recognised format when format options are repeated, matching the successful-output precedence.
- The HTML review page filters, searches and counts the findings of the reviewer results together with those of the blind-spot audit (#1868). Its severity buttons left them unfiltered and its counter left them out. Their lists are now headed "Stage findings"; the fail and warn totals of the review hotspots still count only the audit.

## [0.21.67] - 2026-12-20

### Changed

- `setup host-status` describes the possible project changes when recommending `install-assets` and gives its matching dry-run command in text and JSON.

## [0.21.66] - 2026-12-19

### Changed

- Require `voku/agent-recall-compiler` `^0.31.0` and use Recall reviewer briefings in review stages (#1960).

### Fixed

- `pipeline stage` names how a review records an outcome that is no verdict (#1958). The Next command of a review stage offers only `pass` and `changes_required`, with the artifact citations a verdict needs, so a reviewer that ended with `needs_clarification`, `blocked` or `failed` had no command to follow. For a review stage the JSON payload now carries `non_verdict_submission` (`outcomes`, `next_action`, `guidance`), and the text output prints it on the lines `Other outcomes:` and `Other outcomes command:`. The command uses the existing submit arguments of the Next command (`--stage` while more than one review is open, `--context-id` when required, the named `--workspace`) without `--artifact`; `--finding` and `--observation` stay refused for these outcomes. The Next command, the `Result:` line and every existing JSON field are unchanged, and a non-review stage gets no new field.
- `init status` and `init doctor` report a subagent entry name that two sources own instead of ending with an uncaught exception (#1868). When the selected subagents root (`--subagents-root`, or `paths.subagents_root` in the project config) holds a file named like a subagent the package ships, resolving the subagent sources raised `Multiple subagent sources own the same entry: <name>` and both commands ended with exit status 255: `init status` stopped right after its `Target manifests:` heading, and `init doctor` printed only its heading. Now both exit with status 0 and every subagent target names the conflict:
  - For a host with a subagent manifest, `init status` prints `[INFO] <host> subagents: stale entries not checked (source invalid)` and, as that target's only line under `Managed asset drift`, `[WARN] <host> subagents: Multiple subagent sources own the same entry: <name>`. `init doctor` prints `[WARN] Managed assets [<host> subagents]: Multiple subagent sources own the same entry: <name>` in place of that target's counts.
  - For a host without a subagent manifest, the target's `no manifest at <path>` line ends with `; source invalid: Multiple subagent sources own the same entry: <name>` in both commands.
  - The lines of every skill and hook target are the ones a run without the duplicate prints.
  - What plans or applies a change still refuses the conflict: with the duplicate in `paths.subagents_root`, `init install-assets --dry-run`, `init uninstall-assets`, `init sync-subagents --dry-run` and `init host-status` end with exit status 1 and `Multiple subagent sources own the same entry: <name>`, and print what they printed before.
- The approval of a revised Contract shows an added scope path whole (#1868). In the block `Changes since revision N`, an added scope path longer than its row was cut and ended with ` …` in the decision brief, in the full card (`--details`) and in the card snapshot of the decision page, so the block did not say which path was added. Now the brief continues on the next row with the whole path, the full card and the card snapshot show the path whole on its line, and the card's `why_now.restated` no longer lists an added scope path. An added non-goal, acceptance criterion or validation command longer than its row is still cut to one row that ends with ` …`.

## [0.21.65] - 2026-12-19

### Fixed

- `init status` and `init doctor` report an invalid subagent definition in the selected source root instead of ending with an uncaught exception (#1868). Since the 0.21.64 change that lists an outdated managed file as `stale`, both compare each installed managed file with what the project would project now. When a subagent was installed for a host from one root and `--subagents-root` selected another root whose file of the same name is not a valid definition, that comparison raised and both commands ended with exit status 255: `init status` stopped under `Target manifests` before the line of the affected target, and `init doctor` printed only its heading. Now both exit with status 0 and report the error on the affected target:
  - `init status` prints `[WARN] <host> subagents: Invalid subagent <file>: <validation error>` as that target's only line under `Managed asset drift`, so its entries are not listed there as current, stale or locally modified.
  - `init doctor` prints `[WARN] Managed assets [<host> subagents]: Invalid subagent <file>: <validation error>` in place of that target's counts.
  - The lines of every other target are the ones a run without the invalid file prints.

## [0.21.64] - 2026-12-19

### Changed

- On Claude Code, a read-only role is offered only the tools it uses (#1868). The Claude projection of a subagent definition with `mutation: read-only` now carries the frontmatter line `tools: Read, Grep, Glob, Bash, Skill`: the four package roles (code reviewer, blind-spot reviewer, investigator, solution triager) and a project's own role with that intent. Before, such a role was offered every tool of the session, and its context started with the schema of each.

  Measured on Claude Code CLI 2.1.353 with the projected code reviewer as the session's agent (`claude -p --agent`), one turn without a tool call. Without a permission flag: 36 tools and 31,773 tokens start context without the line; Read, Bash and Skill and 18,836 tokens with it. With `--allowedTools` naming the five tools: 38 tools and 33,395 tokens without the line; all five and 20,454 tokens with it. Without that flag the build offered Grep and Glob to neither variant. A role started as a subagent of a running session, other Claude versions and other hosts were not measured.

  What changes for such a role: it is offered no tool outside the list, so Edit, Write, the web search and the agent tool are gone. It still reads files, loads skills, and reproduces a finding or runs an agent-loop command through Bash. The line selects tools; it changes no permission setting, and because Bash stays it is no read-only guarantee: `subagent-read-only-enforcement` stays `unsupported` for Claude. The write role and the projections for every other host are unchanged.

  An existing installation receives the line for the package roles with `agent-loop init install-assets --agent=claude`; `init sync-subagents --agent=claude` covers only the roles of a project's own subagent root. `init host-status --agent=claude` names the step (see the next entry). Claude Code reads the agent files again in a new session.

- An existing installation is told when an upgrade left a managed file outdated (#1868). When an agent-loop upgrade changes only how a skill or subagent is rendered for a host, the installed file and its source are still what the last install recorded. `init host-status` therefore kept reporting the kind as `ready` and `init status` kept listing the file as `current`; only `init install-assets --dry-run` listed the update. Both now compare the installed file with what the installed agent-loop projects, as the install plan does. For a target root inside the project:
  - `init host-status --agent=<host>` reports the kind as `missing`, names each such file as `<kind>/<entry>` in the new `outdated` list (an `Outdated:` line in the text format) and returns `vendor/bin/agent-loop setup install-assets --agent=<host>` as the next action. The list also names a file whose source changed since the last install while the installed copy was not touched; for that file `host-status` already reported `missing` with the same command and `status` already listed it as `stale`.
  - `init status` lists the file as `stale` under `Managed asset drift`, and `init doctor` counts it as `stale` in its `Managed assets [<host> <kind>]` line.
  - `enter` names the same command in its existing host-setup warning and does not block.
  - After the install, `host-status` reports the kind as `ready` with an empty `outdated` list and `status` lists the file as `current`. Nothing is installed automatically.
  - A locally modified file and an adopted one keep their state and are not listed under `outdated`. A host or kind whose projection did not change reports what it reported before.

  Seen on a real upgrade: in a scratch project installed with the code of agent-loop 0.21.63, `init host-status --agent=claude` reports `subagents: missing`, the four read-only package roles under `outdated` and the install command. After that command ran, the four files carry the `tools:` line and `host-status` reports `subagents: ready`.

- The repair guidance of a review-routed repair stage asks for evidence before the candidate returns to review (#1868). Under `# Review triage for this repair` one sentence is new: before submit, the repaired code and every functional or technical statement the repair adds or changes (docs, CHANGELOG, comments, messages) are checked against the code, a test or a probe, also when a reviewer worded the statement. In the Run of #1948 one of the two reworks removed a sentence that the first rework had taken over from a reviewer's wording without a check. It is guidance, not a gate.

- A build stage is asked for evidence before its first review (#1868). The prompt of a first build, and of a repair that no review finding routed, carries one new sentence: `Before you submit, check every functional or technical statement this change adds or changes (docs, CHANGELOG, comments, messages) against concrete evidence (the code, a test or a probe).` A review-routed repair prompt is unchanged: its repair guidance (previous entry) already ends with this request in the words of a repair, so every such prompt asks once. The sentence is guidance: the stage accepts the same outcomes and its completion marker asks for the same fields.

- The approval of a revised Contract shows the complete current Contract before what changed (#1868). The brief of a revision after the first listed its differences from the earlier revision above the goal, so it read as a patch on a Contract the reader had to remember. Now `brief.lines`, `brief.markdown` and `brief.blocks` show the question, `Why now:` (which revision this one replaces or answers), then the goal, what may change, what is out of scope, the acceptance criteria and the validation. The differences follow in one block below the Contract, named after the earlier revision (`Changes since revision 1`; German `Änderungen seit Revision 1`), in place of `Changes in this revision` above the goal.
  - In that block an added scope path, non-goal, acceptance criterion or validation command is cut to one row and marked ` …`, because the Contract above states it whole. The row ends at a word; an entry whose first word does not fit on the row, such as a long scope path, is cut inside that word, so the row shows how the entry starts. The replaced goal, a removed entry and every other difference stay whole.
  - The full card (`--details`) lists the differences once: no longer under `Why now:`, only in its last block `Changes since revision N (new revision M):`, where each of those added entries takes one row as well.
  - The decision page (`workflow explain <task-id> --card`) of such an approval shows `Why now`, the goal, the scope, what is excluded, the acceptance criteria (new on this page) and the planned checks before its block `Changes since revision N`, which replaces `Changes`.
  - The card's JSON keeps every field: `why_now.changes` still holds each difference whole. New next to it are `why_now.previous_revision` (the revision compared with) and `why_now.restated` (the indexes of the entries a rendering may cut).
  - A first revision and every other decision type are unchanged. What a revision is compared with, what approval authorizes and the choices are unchanged too.

## [0.21.63] - 2026-12-19

### Changed

- Loop requires `voku/agent-learning` `^0.27.0` and `voku/agent-recall-compiler` `^0.30.0` (voku/agent-learning#260). Recall's `log-outcome` now writes one line per compilation to `history/recall-selections.jsonl`, and agent-learning reads both that record and the older per-event lines, so close readiness and Learning see the same selection events. `agent-learning history-compact` can rewrite an existing selection history into that form without losing an event.
- A reviewer inside a pipeline review stage reviews from the stage prompt and no longer builds a second review prompt (#1868). The `agent-loop-code-review` skill and the `agent-loop-code-reviewer` definition told every governed reviewer to run `review code <task-id>` first. In a pipeline review stage the stage prompt already carries the Contract, the candidate identity with its diff command, the validation that passed and the Recall briefing, so both texts now say not to run `review code` for it and state the first-draft falsification stance themselves. Every other review of a governed task still starts with `review code <task-id>`, and `review first-draft` stays the path without a task. Re-run `init install-assets` to refresh installed skills and agent definitions.
- `pipeline stage` says how an agent stage's result is recorded (#1868). Its prompt asks for a completion marker line and its output names a `pipeline submit` template, and nothing related the two. The text output now prints a `Result:` line directly before `Next:`, and the JSON carries the same text as `result_recording`: the stage's agent ends with the marker line, and the host records that result with the `Next` command (`outcome` as `--outcome`, `summary` as `--summary`, each `artifact_references` entry as one `--artifact`, on a review stage each `observations` entry as one `--observation` and each `findings` entry as one `--finding`; `validation_references` is not passed). A deterministic stage has neither. The prompt, `next_action` and `next_action_kind` of an agent stage are unchanged.

### Fixed

- A review-budget decision after a review round starts every finding in its brief (#1868). The Attention message named each finding, and the decision brief cut the whole message to four rows, so a long first finding hid the second and the developer decided on one of two findings. The message now holds each finding as `<stage-id>: <summary>` on a line of its own after the opening sentence, and the brief (text and markdown) starts the opening sentence and every finding on a row of its own and cuts each one separately. A decision with one finding and every other Attention keep their brief; the full decision card is unchanged.
- `pipeline stage --workspace <path>` at a deterministic stage names the complete command (#1868). It printed `agent-loop pipeline run <task-id> --workspace "<workspace-with-candidate>"` as a template although the caller had just named the workspace; it now repeats that workspace with `next_action_kind: command`. It does not check that workspace at a deterministic stage; `pipeline run` does. Without `--workspace`, for a Run bound to its own worktree and with a pending remote-acceptance publication the output is unchanged.

## [0.21.62] - 2026-12-18

### Added

- A Contract approval asks the agent for an explanation with a before/after diagram by default. Unless `interaction.human_explanations` is `never`, the `enter` and `finish` JSON for a pending Contract approval carries `decision_visual.agent_explanation` (`status: missing`, `diagram: before_after`, `command` = `workflow explain <task-id> --template`) until a current explanation is saved. Asking writes no file and changes no choice command; `decision_visual.status`, `interactive` and `unattended` keep their values. The template for a Contract approval holds a diagram block with two groups, before and after, titled in the card's language. The `agent-loop-workflow` skill tells the agent to draw the code or behavior today and after the Contract there, save it and link the page with the question. Other decisions keep `ask` as before: offered, written on request. The diagram is the agent's reading of the change and approves nothing. Re-run `init install-assets` to refresh installed skills.

### Changed

- The reviews of a new `standard` Run form one review round (#1868). `correctness-review` and `blindspot-review` used to run one after the other, and a `changes_required` from the first sent the Run back to build before the second had seen the candidate. Now both review the same validated candidate, in any order and each in its own fresh context, so a host may run them at the same time; the Run moves on only when both have a result, to `verify` when both passed and otherwise to one rework whose prompt carries every `changes_required` of the round. The same holds for a `surgical` or `standard` plan with two or more reviewers in `review.reviewers`. `pipeline stage` and `pipeline submit` take `--stage <id>` for a review of the open round, and the JSON of `pipeline status` and `pipeline stage` names the open reviews as `open_review_stages`, with a `review_round_guidance` line while more than one is open. A round with findings counts once toward the review budget, and a due budget decision opens when the round's last result is accepted. Two reviews of a round may not share a context id; the close gate checks that again. Runs whose plan was prepared earlier, `hardened`, a plan with one reviewer and reviews appended for required reviewers keep their order.

  What changes for a host that drives the stages itself: after a `changes_required` from `correctness-review` the next stage of a new standard Run is `blindspot-review`, not `build`. `workflow execution-profile` prints the round with `+` (`correctness-review + blindspot-review`).

- The reviews of a review round are easier to start side by side and overlap less (#1868). The text format of `pipeline status` and `pipeline stage` prints the open reviews and the round guidance (`Open reviews:`, `Review round:`), which only the JSON carried, so a host that reads text also learns that it may start both reviews at once. The prompt of a round review names each other review of the round with its lens and asks the reviewer not to repeat that review's checks; a blocking defect outside the own lens is still reported. In the Run that introduced the round both reviewers had probed the same paths independently.

- The human review report draws the Run history as a static SVG that agent-loop builds in PHP from the Run's stages and accepted results (#1936). It no longer inlines the 1.66 MB Mermaid renderer bundle, its page script and their third-party notices. A report with a Run history shrinks from about 1.7 MB to the size of its review; on the test fixture with eleven accepted results it is 20.5 KB. The page needs no JavaScript for the drawing. Its Content-Security-Policy allows only its own hashed stylesheet and script again, without `'unsafe-inline'` styles. The text version and the Mermaid source stay on the page; the text version is folded, since the drawing is always there. Decision explanation pages still use the bundled renderer.

  Measured with the old renderer: rendering and writing a report with the bundle took about 17 ms, so the bundle accounts for the size of the report, not for the time `finish` takes.

### Fixed

- A review-budget decision after a review round shows every finding (#1868). When both reviews of a round returned `changes_required` and the budget stopped the Run, the decision's stage message carried only the summary submitted last, so the developer decided on one of two findings. The message now names each as `<stage-id>: <summary>` in plan order; a round with one finding and every plan without a round keep their message.
- The Run history diagram draws a review-round verdict to the stage the Run moved to (#1868). It used to follow the plan's transition, so after `correctness-review: changes_required` a passing `blindspot-review` pointed at `verify` although the Run went to `build`. When the review budget stops the Run on a round that ends with a pass, that pass points at the review the Run waits at for the human decision.
- A human answer to a review of a review round reaches that review (#1868). The Run kept only the latest answered Attention, so when both reviews of a round asked a question before either ran again, the first answer was replaced by the second and its review never saw it; the same happened when `pipeline recover` reopened build while the other review was current. An answer to a round stage is now kept in `routed_review_attention_ids` until that stage returns its next result.
- A saved decision explanation is linked by the next `enter` or `finish` (#1868). With the default `interaction.human_explanations: ask`, the JSON kept reporting `decision_visual.status: not_generated` after the agent had saved the explanation a Contract approval asks for, so a host had no `decision_visual.path` to link with the question. A current saved explanation is now reported as `ready` with source `saved` under every policy. Its digest stays on the decision and in the choice commands when the archive copy cannot be written (`reference_status: unavailable`).
- `agent-loop workflow <command> --help` (or `-h`) prints the workflow usage for every command (#1868). Only `plan` did; `approve`, `status`, `execution-profile` and the others read `--help` as a task id and failed with "Invalid workflow task id". `pipeline`, `repair`, `retention` and `quick` keep their own help.
- `pipeline status --workspace <path>` at a deterministic stage names the complete command (#1868). It printed `agent-loop pipeline run <task-id> --workspace "<workspace-with-candidate>"` as a template although the caller had just named the workspace; it now repeats that workspace, as it already did for an agent stage.

## [0.21.61] - 2026-12-18

### Changed

- The Composer dist archive ships only what an installed package needs: `src/`, `bin/`, `resources/`, `composer.json`, `README.md`, `CHANGELOG.md`, `UPGRADING.md` and `LICENSE`. Repository-only files are now `export-ignore`d: `docs/`, `examples/`, `tools/`, `phpstan/`, `docker/`, `.agent-loop/`, `.claude/`, `.release/`, the agent instruction files (`AGENTS.md`, `CLAUDE.md`, `GEMINI.md`, `MEMORY.md`), the contributor and security policies, Docker and Compose files, `composer.lock`, the coding-standard, slop-scan, Renovate and commit-template configuration, and the empty `Make-target`.

## [0.21.60] - 2026-12-18

### Added

- `enter` offers Recall's `acceptance-criteria` recipe where it asks for a Contract plan (#1868). Whenever its next action is a `workflow plan` template (no Contract yet, or a change request), `references.acceptance_criteria_prompt` carries the recipe as Recall's catalog renders it (`owner: agent-recall-compiler`, `authority: none`, `level`, `content`, `template_sha256`), and text output prints it. For every other next action the reference is absent. Requires `voku/agent-recall-compiler` `^0.29.35`.

### Changed

- The `agent-loop-task-start` skill says how to propose an execution profile by what the change can break (`surgical`, `standard`, `hardened`), that the agent selects one only on the developer's word, and that a too-wide acceptance criterion is reworded alone in a new revision (#1868). Re-run `setup install-assets` to refresh installed skills.
- The `agent-loop-code-review` skill and the `agent-loop-code-reviewer` subagent follow the stage prompt when a governed re-review asks for a delta re-review; every other review still reads the complete raw diff (#1868).

## [0.21.59] - 2026-12-18

### Changed

- The learning-retrieval lab (`tools/learning-retrieval`, dev-only) reports same-issue carry-over as its own bench B3 (#1868). A relevant unit from another task of the same issue, such as `GH-1403-B` for a `GH-1403-C` commit, used to count as cross-task recurrence in B1 or B2. `all`, `dev`, `holdout`, the bootstrap interval, the paired comparison and the timings now measure cross-task recurrence only. `--issue-pattern` (default `GH-(\d+)`) sets how a task id names its issue. At the 2026-12-02 corpus ref the report is unchanged; on main at `75159a66` the four queries added since then are all B3.
- A review stage is told what it reviews, and a re-review what changed (#1868):
  - The prompt of a review stage names the base commit and the candidate tree, each changed path with its added and removed lines, the `git diff` command for the complete raw diff, and the pre-review validation commands that agent-loop ran itself and that passed on exactly this candidate (a pass imported from a remote run is not listed). In the `surgical` and `standard` profiles it adds that the reviewer runs one of them again only to settle a doubt it names.
  - A re-review also gets the stage's own earlier result as bounded untrusted data, the paths that differ between the two candidates and the `git diff` command for that delta. In the `surgical` and `standard` profiles, when that earlier result is a verdict (`pass` or `changes_required`) and the delta could be computed, it is asked to judge each earlier finding first and then the delta and what it can affect. In every other case, and in `hardened`, the review instruction is unchanged.
  - Accepted outcomes, context separation and what a `pass` must cite are unchanged.
- `workflow process-review` reports where the current Run's time went: the seconds from the first to the last accepted result and, per stage, the accepted results, their seconds and how many ended in `changes_required` (JSON: `current_run_cost`). It names reviewer tokens and turns as not recorded.

## [0.21.58] - 2026-12-18

### Added

- `agent-loop --version` prints the installed package version and exits 0 (#1917).

### Changed

- The generated router text recommends `init host-status --agent=<host> --format=json`. Without `--agent`, several coding hosts on `PATH` led to a `decision_required` that the agent can answer itself. Re-run `setup install-assets` or `init sync-instructions` to refresh the router block (#1918).
- The decision brief no longer reads as one block of text (#1868):
  - `brief.lines` separates its sections with a blank line: the decision, the scope, what is proposed, the facts, the choices.
  - A Contract approval leaves out what every approval says alike: `Blocked:`, the standing note on what agent-loop does not know, and each choice's effect. It names its choices on one line, and its last line is `Full card: agent-loop enter <task-id> --details`. The full card is unchanged.
  - `brief.markdown` is GitHub-flavored Markdown with bold labels, lists, code spans for paths and commands, and the proof as a table. Every other character is escaped. `brief.render` names the format and the constructs it uses.
  - New `brief.blocks` carries the same entries as typed sections (`field`, `text`, `proof`) for a host that renders its own layout.
- A pending decision written straight to a terminal is laid out for that terminal (#1868). Output that is not a terminal (a pipe, a file, a buffer a program reads it into) is unchanged.
  - The question is the first row. From 72 columns on, each label stands beside its value. A label wider than 28 columns takes a row of its own, and on a narrower terminal every label does.
  - Rows wrap at the terminal's width (`COLUMNS`, else `stty size`, else 92). A path, a glob or a command that is a value of its own stays whole, and so does a command inside a sentence (in backticks, an `agent-loop` command, the command a warning names), except in a stage's own message.
  - Each choice prints once with its command. A long command continues near the left edge after ` \`, so pasting the rows runs the same command; a row never ends inside a quoted argument. A choice without a command shows its effect.
  - When the card is taller than the terminal (`LINES`, else `stty size`, else 24), it ends with a short form below the choices and their commands: the question again, the start of the goal, the task and revision, the labels of the choices without their commands, and the full-card command.
  - On a terminal the decision is the last thing `enter`, `finish`, `workflow plan`, `pipeline status` and a pipeline command that stops on Attention print. The rows they print after the decision elsewhere (status rows, review results, warnings, hook results, learning precedents) come before it. `--details` keeps the plain order.
  - Colour marks the question, labels, paths and commands, and warnings. A non-empty `NO_COLOR` prints the same layout without colour.
- When `Approve and continue autonomously` is offered, the Contract approval brief (`lines`, `markdown`, `blocks`) states its effect, including whether later Contracts still need a human approval (#1868).

## [0.21.57] - 2026-12-17

### Changed

- allow "voku/portable-utf8" `^7.0` next to `^6.x` (7.0 requires "voku/portable-ascii" `^3.0`); the tests pass with both

### Fixed

- `setup doctor` no longer reports `.PHONY` as a duplicate package-owned target when the host Makefile includes the package Make file and declares `.PHONY` itself. GNU Make allows special targets such as `.PHONY` to be declared repeatedly. A real duplicate target is still reported.

## [0.21.56] - 2026-12-17

### Added

- `setup wizard` shows a developer's `.agent-loop/init.local.json` value next to the `prompting.language` and `prompting.blindspots.tone` questions it overrides, as `local_override` in JSON and as a line in `--interactive` (German included). The question's current value stays the project's, and the wizard neither reads nor proposes a change to the local file. This closes the wizard part of decision 10; `init status` already showed the source (#1845, #1868).

### Fixed

- `workflow transparency`, and with it agent-ui's task and Work pages, no longer counts Agent Loop's own records under the state root (the Contract, run records, the board card) as changed outside the Contract scope, unless the Contract names a path there. It now uses the rule `workflow review` already applied, shared rather than copied. In the C3 fresh-consumer run on 0.21.55 a clean close showed 26 files outside the scope while `workflow review` said 2, all inside. `observation.changed_files` still lists every path Git reports (#1868).

## [0.21.55] - 2026-12-16

### Added

- `external_issues` in `.agent-loop/init.json` decides whether `agent-loop board` may keep what it read from GitHub or Jira (voku/agent-kanban#89). `persistence` is `none` (default), `local` (attachments at paths Git ignores) or `tracked` (also issue text in card files, and `--details-dir`). `tracked` needs the issue's source in `tracked_sources` and every fetch and push address of the board's repository in `tracked_destinations`. A github.com destination is also asked for its visibility: a public one takes only issues of a public GitHub repository. Whatever cannot be established refuses. `.agent-loop/init.local.json` cannot change the policy.

### Changed

- **`board external-update --refresh-briefs`, `--import-missing`, `--refresh-summaries` and `--details-dir` are refused until the project allows them** with `external_issues.persistence: "tracked"`, and `card context --attachment` writes into a Git work tree only with `local` or `tracked`. 0.21.54 wrote without asking; a script that uses these `external-update` options now gets exit code 3. Reading issues, saving an attachment outside every work tree, and lane and status updates need no setting. Needs `voku/agent-kanban` 0.5.8.
- The `review.documentation_paths` docs say to keep folders with prompt templates out of the globs. Only the five agent instruction file names are excluded by name; a prompt template under `docs/**` would otherwise skip review, against decision 9 (#1868, C2).
- CI and the Docker images pull `composer`, `php` and `debian:bookworm-slim` from the Amazon ECR Public mirror of the Docker official images (`public.ecr.aws/docker/library/`) instead of Docker Hub, and the Dockerfiles drop `# syntax=docker/dockerfile:1`, which made BuildKit fetch its frontend image from Docker Hub before the first `FROM`; Docker's built-in frontend handles the secret mount they use. The pinned digests are unchanged; the mirror serves the same ones. On 2026-12-16 Docker Hub refused the hosted runners' pulls (`unauthorized`, `429 Too Many Requests`), which failed the packaging and image smoke jobs on `main` and every pull request.
- Lock `voku/agent-skills` `v0.3.3` → `v0.3.5` (the constraint stays `^0.3.3`). Of the skills `setup install-assets` projects by default, only `code-review-performance` changes: 3.0.1 has a shorter entry point, puts the ban on load-testing shared systems there, and fixes a stampede example that could cache `false` while the lock was busy. It reports a small collection only when each item costs real time, such as a remote call per item. Its scope and output contract are unchanged. Opt-in skills in this range: `linux-strace` 2.0.0, `testing-best-practices` 3.1.0, `git-workflow` 3.0.0 and `code-slop` 3.0.0. Re-run `setup install-assets` to refresh installed copies (voku/agent-skills#103–#110, #1868 D1).

## [0.21.54] - 2026-12-16

### Added

- `agent-loop board card context <ID>` shows the external issue behind a card: description, comments, status and attachment references, and one screenshot or file on request. `GitHubIssueProvider` reads `github:owner/repo#number` through the GitHub CLI, `JiraIssueProvider` reads Jira Server or Data Center with `JIRA_*` environment settings. Both are read-only and keep no copy; a file is fetched only from the tracker's own hosts, and only Jira's own origin receives the Jira credential. `board external-sync` and `board external-update` use the same providers, so a board that sets `externalIssueSystem` to `github` or `jira` needs no `--provider-class`. `enter` and `finish` are unchanged: they ask no tracker by default. Needs `voku/agent-kanban` 0.5.7; Jira and file downloads need `ext-curl` (voku/agent-kanban#89).

## [0.21.53] - 2026-12-16

### Added

- Contract approval can bind the content that was shown, not only its revision number. `.agent-loop/` is not committed, so two checkouts can hold different candidates under the same revision number. The approval command printed for one then approved the other, recorded under the name of a developer who never saw it (reproduced on 0.21.48 with two consumer copies). Every generated approval command (the lifecycle next action of `enter` and `workflow status`, `workflow plan`, the decision card and its approve-and-continue choice, and the delegated variants) now ends with `--contract-sha256 sha256:<digest>`. That is `TaskContract::contentSha256()`, the canonical digest of the Contract without decision, retirement and clock fields. `workflow approve` and `WorkflowHumanDecisionService::approveContract()` check it under the mutation lock and refuse other content without recording anything. The record stores the checked digest as `approved_contract_sha256`, written only when given, and a carried approval keeps it. The manifest Contract reference carries `content_sha256`. The approval reference and the `workflow approve` JSON report `content_binding`: `verified` with the digest, or `unverified` for an approval that named only the revision number. Such approvals, including every one recorded before this release, are still accepted; whether the binding becomes required is decided before 1.0 from real use. A carried approval reports the binding of the human approval it carries (#1868, #1699).

## [0.21.52] - 2026-12-16

### Changed

- The `agent-loop-learning-boundary` skill says that a Finding's scope decides where Recall later offers the lesson: `finish --finding-*` gives it the Contract scope, where the fix happened, so a lesson that applies elsewhere is captured with `learn capture --scope <where it applies>`. Its capture example now shows `--scope`. In AmysEcho NG-76 the inherited scope kept the lesson from the files it applied to until a second Finding named them (#1868).

## [0.21.51] - 2026-12-16

### Changed

- Setup commands share missing agent validation. The wizard uses the same action rules for displaying choices and validating answers.

### Fixed

- Workflow context now shares one Run manifest between Git commit authority and lifecycle guidance. This restores the task-page file access budgets in agent-ui.
- The lifecycle policy no longer names `workflow status <task>` or `workflow manifest <task>` as the next command for the task itself. Both print the same evaluation again, so a host following them looped. It now returns `host_work`: the first blocker's repair when there is one, otherwise the Run state and its reference states with the manifest to inspect. Reached only by reference combinations the projector should not produce, such as an approved Contract without a current approval. `RunPolicyNextActionCensusTest` evaluates every reference state the policy branches on, one at a time, in each mode (#1868).

## [0.21.50] - 2026-12-16

### Changed

- The `Git actions:` line of `workflow context` and `enter` now follows the task's pipeline `commit_authority` (#1868). While a pipeline owns the candidate (also a candidate changed after the pipeline completed), limits it to publishing the exact candidate, or its state is unreadable, the line names that restriction and its reason code, keeps the project value, and leaves out the standing commit permission; with no pipeline, a complete one or an ended Run, `commit permitted (init.json)` stands as before. push, pull_request and merge are unchanged. `init host-status` no longer asks how agents may commit when `.agent-loop/init.json` already stores a valid `git_actions.commit`; the setup commit still needs the developer's authorization.
- Documentation: `docs/reference/configuration-coverage.md` now says that `git_actions.commit: permitted` is the one permission `git_actions` grants; `docs/reference/setup-wizard.md` raises its smallest-budget example to 768 bytes, which fits the `Git actions:` line with every action permitted; `docs/execution-runner-boundary.md` says that every catalog review stage names its lens, not only selected or required reviewers. The reviewer lens from 0.21.48 also applies to the hardened profile's correctness, architecture and blindspot review stages (#1868).
- `git_actions.commit: permitted` in `.agent-loop/init.json` is now the project's standing permission for agents to commit finished work without asking each time. The protected `Git actions:` context line renders it as `commit permitted (init.json)`, says so and that project policy grants no other execution authority, and the Git action legend names it; `push`, `pull_request` and `merge` configured as `permitted` still read as `not prohibited by project policy`, which is not permission. A pipeline's `commit_authority` denial, approval, CI/merge gates and host and user rules stay binding, and setup defaults never grant it. First-time setup asks once, in the same question as the setup commit, how agents may commit from now on and stores the answer in `init.json`; the wizard's commit question names the three answers (#1868, decision 2).
- The `agent-loop-php-setup` skill no longer runs `init validate --kind=all` in its verify step. That command checks a project's own skill, subagent and hook sources; in a consumer without them it only printed three warnings about missing `resources/` paths (reproduced on 0.21.48). `init host-status` and `init doctor` still verify the installed setup; `init validate` stays available for projects that author their own assets.

### Fixed

- A complete `finish` whose Run was frozen with a Learning root other than the configured one now names that root in the `finding_classify` follow-up (`learn finding-classify … --root <path>`). Before, the command targeted the configured root, where the Run's Findings are not. The `agent-loop-learning-boundary` skill now describes `optional_follow_ups`: the agent may classify listed Findings and author a LearningNote; the Run is already complete and neither step approves guidance.

## [0.21.49] - 2026-12-16

### Fixed

- `quick` reports the same warning as `quick.scope_not_indexed` (owner `agent-map`); it prepared such a fast-path Contract silently before. The warning is computed before the first preparation write, so an error while computing it stops preparation before anything is written and can no longer fail a Run that is already prepared. A file the map's recorded or default excludes match is named as excluded instead of getting `map.paths` advice that the owner would refuse, and several files get plural wording (#1867).

## [0.21.48] - 2026-12-16

### Added

- `.agent-loop/init.local.json`: a developer's own, git-ignored overrides for one project, loaded after `init.json` like `phpstan.neon` after `phpstan.neon.dist` (#1845, #1868 decision 10). Only `prompting.language` and `prompting.blindspots.tone` can be overridden (`InitConfigLoader::LOCAL_OVERRIDE_KEYS`); any other setting there is ignored with a warning, and an invalid value keeps the project value. Prompts, review preparation, the workflow context and decision text use the result; setup, the wizard and Contract evidence keep reading `init.json` alone. The response language now resolves session → `init.local.json` → user default → `init.json`. `init status` gains a *Local overrides* section that names each local value and the project value it overrides, and warns when Git would commit the file.
- `review.documentation_paths` in `.agent-loop/init.json`: repository-relative globs for documentation files (`*` within one segment, `**` for whole segments, so `docs/**` covers a directory). A Contract whose whole scope matches them, as committed at its base commit, defaults to the `manual` profile, so it runs no review stages, and `review.required_reviewers` does not apply to it; its Contract validation still runs. Agent instruction files (`AGENTS.md`, `CLAUDE.md`, `GEMINI.md`, `SKILL.md`, `copilot-instructions.md`) never count as documentation. An explicit `workflow execution-profile` selection still wins. The setup wizard offers the key in `project.advanced` (manual review) (#1868, decision 9).

### Changed

- A validation command that exits 127 now adds a hint to the builder's repair prompt on its first failure, as trusted text outside the untrusted command output: first check whether you changed the command or its script yourself and repair it; otherwise check the environment, preferring the project's committed prepare commands, without changing product code for it; if that cannot be fixed, ask the developer. The retry limit (`MAX_VALIDATION_FAILURES = 3`) and Attention routing are unchanged (#1868, decision 5).
- `workflow contract <task> --status ready --from <file>` warns, and still binds, when the execution contract alone exceeds the default context budget that `enter` shares with the rest of the task context (120 lines, 12000 bytes), and names `--max-lines`/`--max-bytes`. `enter` and `quick` now read those defaults from `WorkflowContextCommand::DEFAULT_MAX_LINES`/`DEFAULT_MAX_BYTES` instead of repeating the numbers (#1868, decision 8).
- The `agent-loop-workflow` skill states that a developer's decision covers only the review report they saw: if the report changed afterwards, the agent records the acknowledgement under its own name and says what is new, or shows the new report and asks again (#1868, decision 4).
- The HTML review page lists each review stage's typed findings (severity badge, id, message, evidence) under *Findings*, escaped and sanitized like observations; a finding of an earlier attempt names that attempt and its outcome. The text review summary prints at most five typed findings per stage like observations, the latest attempt's first, counts the rest (`… (+N more findings; the full report lists them)`) and marks an earlier attempt's finding with its attempt and outcome, e.g. `(attempt 1, changes_required)`. German translations included (#1844).
- Requires `voku/agent-skills` `^0.3.3` (was `^0.3.0`; lock `v0.3.1` → `v0.3.3`). `setup install-assets` now projects `developer-communication` 1.4.0 with its `references/examples.md`; the managed skill directory includes that file, so a re-run restores it. The `agent-loop-workflow` skill states the two presentation layers once: what agent-loop generates (the decision brief, `review_presentation.summary.lines`) is relayed verbatim, and every line the agent writes itself follows `developer-communication` (#1840, #1844 W2).
- Every review stage the reviewer catalog defines now names its lens and skill in its stage prompt, also in a standard plan without `review.reviewers` or `required_reviewers`. Until now such a plan gave `correctness-review` and `blindspot-review` prompts that differed only in the role name; in two 0.21.46 consumer runs both reviewers re-verified the same criteria and about half of their findings overlapped (#1699, #1868). The correctness focus also names regressions ("breaks no existing behaviour"). The review chain, fresh-context independence, blocking rules and outcomes are unchanged; stages outside the catalog get no lens.

### Fixed

- The `agent-loop-php-setup` skill no longer calls `init scaffold` a separate, approval-required write for a fresh project; it points to the scaffold step that `init host-status` returns, as its First setup section already does (follow-up to #1854).
- The published-consumer onboarding check now installs 0.21.47 instead of 0.21.12 and expects the current steps: `init host-status` returns the setup commit step after `setup sync-policy` and `none` after that commit (#1854), and the Learning template offers `no_durable_learning` with a required reason (#1484). `docs/quick-start.md` lists both as rows that differ from its recorded 0.20.112 run.
- `enter` no longer refuses a Contract whose scope holds an existing PHP file outside the recorded scope of a PHPStan-built agent-map, such as `resources/i18n/de.php` when the map indexes `src`, `tests` and `tools` (#1867). It reported `scope not indexed` with `agent-loop map refresh`, but that refresh rebuilds only the recorded scope and so could never index the file. For such a PHP-only map without configured `map.paths`, the file is now reported in `enter`'s `warnings` (`enter.scope_not_indexed`, owner `agent-map`), naming the file, the index and how to index it (add its directory to `map.paths` and rebuild), and preparation continues without map facts for it. A PHP scope file inside the recorded scope that the snapshot lacks is still refused before mutation. Structural maps (which agent-map patches such a file into), configured `map.paths`, snapshots without a recorded scope and maps from another backend behave as before.

## [0.21.47] - 2026-12-16

### Added

- Review stages can submit typed findings in Recall's `BlindSpotFinding` shape (`id`, `severity` INFO/WARN/FAIL, `message`, `evidence`) with `pipeline submit --finding '<json>'` or the completion marker's `findings` list. Malformed findings, findings on non-review stages or other outcomes, and a `FAIL` finding on `pass` are refused at the CLI and by the owner authority. They are stored with the stage result, shown in the review summary and, after `changes_required`, passed to the repair stage and to a re-review of a disputed finding with the review summary (bounded: a finding that does not fit is shortened and marked `truncated`, the rest counted as omitted). Every INFO and WARN finding, also one recorded with `changes_required`, counts as a review observation for the Learning gate. Plain `--observation` text is unchanged (#1844).

## [0.21.46] - 2026-12-16

### Added

- The Contract approval card offers *Approve and continue autonomously*, *Pause* and *Abandon* next to Approve, Request changes and Reject (#1851). Approve and continue records the same approval and sets the host session's interaction mode to `autonomous` in one command (`workflow approve --continue-autonomously <host-session-id>`, `WorkflowHumanDecisionService::approveContractAndContinue()`). Its effect names the questions that still come and how later Contracts are approved under the committed `contract.approval`. It is offered only for a bound host session that does not already work autonomously; hosts then need not ask `session_question` separately, which `enter` still returns. Pause records nothing. Abandon rejects and retires an unapproved candidate in one command: `workflow retire --revision <n> --status abandoned` now accepts a candidate revision. `brief.choices` entries carry the choice `id`. The short brief of a first-revision approval grows from 29 to 32 rows.
- Decision cards now provide GFM in `brief.markdown`, declare supported syntax in `brief.render`, and expose labels, effects and commands in `brief.choices` for native pickers. A table shows recorded validation and review states. Existing `brief.lines` and approval rules are unchanged (#1840, #1844).

### Changed

- First-time setup asks only by exception. Once the host setup has converged in a repository with a commit, `init host-status` no longer reports `none` for a repository that was never scaffolded: it returns `setup scaffold --prefix=<P> --agent=<host>` with the prefix derived from the `composer.json` name or the directory name (`acme/php-shop` gives `PHPSHOP`), and a `decision_required` that asks once only when neither yields a valid prefix. Until `.agent-loop/init.json` is committed, it then returns `host_work` to commit exactly the setup paths with changes, only if the developer already authorized commits, and otherwise to ask once; with other uncommitted changes it returns one consolidated `decision_required` instead. A setup default never authorizes a commit, and agent-loop commits nothing itself. Repositories whose `init.json` is already at HEAD see no new step. The `agent-loop-php-setup` skill and the quick start from #1835 take the fallback prefix and the commit step from `init host-status`. In two fresh consumer runs on 0.21.44, a separate round of setup questions (prefix, wizard, commit, name) cost one of three developer messages (#1699).

## [0.21.45] - 2026-12-15

### Changed

- The `agent-loop-php-setup` skill and `docs/quick-start.md` describe a first setup without a preferences interview (#1835): keep an existing board identity and choose a prefix for a new board (requested prefix, then an established task ID convention, then a short uppercase project name), keep existing settings and wizard defaults, commit the scaffold before `workflow plan` only with existing commit authorization and only the verified setup paths, and ask one combined question about anything unresolved. Setup itself grants no commit permission.

### Fixed

- The setup wizard's `project.advanced` question reports `current_source: not_configured` when `.agent-loop/init.json` is absent or stores none of its settings, like every other question. Before, it claimed `.agent-loop/init.json` as the source of an empty value. `docs/reference/configuration-coverage.md` now names the question that proposes each setting and states what to check before accepting an advanced fragment; the reasons no longer argue for keeping settings out of the wizard (#1632).

## [0.21.44] - 2026-12-15

### Added

- `workflow plan` warns before approval when the Contract's base uses the shared workspace and the checkout already differs from the base commit outside the Contract scope (the state root excluded). Pre-review validation then runs on an exported copy of tracked files only, where ignored files such as `vendor/` are absent. The warning names the two ways out: commit those changes and re-plan with `--base-commit` set to the new HEAD before approval (committing alone keeps the Contract's base, so validation would still export), or declare the dependency preparation as validation. It uses the same check the validation gateway uses, is a JSON `warnings` entry and a `[WARN]` text line, and never blocks the plan. In a fresh consumer on 0.21.42, an uncommitted scaffold made the first validation fail with `phpunit: not found` and cost a repair decision and a second Contract approval (#1699, #1829).

### Changed

- When the project delegates first Contract approvals but a revision still needs a named human, the short decision brief now says so with the reason (`Delegated approval does not apply here (<reason>): a named human approves.`). Before, only `--details` and the card's `delegated_approval_reason` said it (#1825).
- Requires voku/agent-kanban `^0.5.6` (was `^0.5.5`) and voku/agent-session `^0.7.5` (was `^0.7.4`) (#1825).

### Fixed

- The `commit-msg` hook rejects a message whose second line is not blank. Git stores the first paragraph as the subject, so a body written directly under the header became part of the one-line subject that `git log --oneline` shows. Before, the validator only checked the first line and accepted such a message. `.agent-loop/githooks.json` gains the matching fail example (#1803).
- `workflow status --all` no longer drops every Session when one declares a schema version this agent-session does not read: it lists that Session under `unreadable_sources` with its declared version and shows the others. It reads the Sessions through agent-session's `SessionStore::listing()`. The id of a card file that does not parse now comes from agent-kanban, so Loop no longer reads it out of the file name (#1689, #1825).
- A repeated `setup install-assets` no longer rewrites managed skills and subagents whose content is unchanged: the real sync uses the same comparison as the dry run, reports them as `unchanged` and keeps their file timestamps. Provenance is still recomputed, and a concurrent manifest change is still detected (#1824).

## [0.21.43] - 2026-12-14

### Added

- A project can let the acting agent approve a task's first Contract revision: commit `"contract": {"approval": "delegated"}` in `.agent-loop/init.json` (default `human`). Loop reads it as committed at the Contract base commit and at HEAD; a working-tree edit enables nothing. `enter` and `workflow plan` then return `agent-loop workflow approve <task> --revision <n> --delegated --by <actor>` as a `command_template`, and the record says `approval_policy: "delegated"` next to `approved_by`. A named human still approves a revision after any recorded approval or rejection, a revision with an open interview question, the `fast_path` tag, `.agent-loop/init.json` in scope or an unreadable history; the card names the reason in `delegated_approval_reason`. `workflow approve --delegated` checks the policy under the Contract lock, refuses `--recorded-by`, and a refusal writes nothing and returns the human approve command as `decision_required`. Status, report, transparency, history (outcome `delegated`) and the next approval card label the approval "delegated approval, not a human approval"; `process-review` does not count it. A delegated approval is carried by focused-test and base-refresh revisions only while HEAD still says `delegated`. Every other decision stays a human's, and `quick` is unchanged. The setup wizard asks it as question 27 (version 13) and never recommends `delegated`. `docs/workflow/humans.md` says what Loop does not enforce (#1821). Without the setting, `contract.json`, the manifest approval reference and the approval card are byte-identical; the setup wizard's interaction choice now says "This choice changes no approval." (was "Approvals stay yours.").
- `enter`, `finish`, `workflow plan`, `workflow status <task-id>` and `pipeline status` show a pending human decision as a short brief. agent-loop builds it from the decision card as `human_decision.brief` (`language`, `translate_to`, `width`, `lines`) (#1818).
  - Content, in order: the question, the goal, the scope, validation, what is blocked, what is unknown, what an approval authorizes, and each choice with its whole effect. A human-answered interview question prints with its answer.
  - Layout: rows target 92 terminal columns, measured by display width; a path, a command or a word longer than a row keeps a row of its own. A value the Contract stores whole (a path, a command) prints as stored, and a line break in it shows as `\n`. Planner text cannot start a row of its own or send escape sequences to the terminal. The cards the brief is built from keep this case shown as `\u001b`.
  - Nothing an answer authorizes is cut. Identifiers, the default policy and exact repeats stay in the full card. A superseding revision shows its self-asserted Contract attribution text and the note to clarify a conflict before approval. A validation command that spans several lines gets a warning that the shell runs its lines as one multi-line script.
  - Text output prints the brief, then each command once; choices that share a command print it under all their labels. `enter`, `finish` and `workflow plan` take `--details` for the previous full output after the brief. A first-revision Contract approval in `enter` is now 29 rows instead of 91 (German 32; with `--details`, 111).
  - JSON and TOON keep every earlier key and are the same with or without `--details`. `human_decision.card` changes in two effects: the default Approve effect is shorter, and the task-validity "Give the task up" effect drops its follow-up commands, which stay in `why_now.changes` and `next_action`.
- `workflow status <task-id>` shows the pending decision, and its JSON and TOON carry `human_decision` or `human_decision_error`. `workflow status --all` prints each decision's question and points to `workflow status <task-id>`. Its JSON carries the brief.
- While a review acknowledgement is pending, `finish` adds `review_presentation.summary`: what each review stage of the Run recorded, as `lines` and typed data (`acknowledgement`, `audit_status`, `review_stages`, `validation`, `changed_files`).
  - `validation` counts executed and reused results apart: `run` counts results that were executed rather than reused, and `reused` counts passes taken from earlier evidence, which `verify` may have produced in the same Run.
  - `acknowledgement` is `agent_work`, `human_decision_pending`, `next_step_first`, `recorded` or `not_recorded`. It is `not_recorded` for a retired Run.
  - `review_stages` lists every planned stage, with `outcome: null` until it has a result. It is empty when there is no execution state or the state on disk belongs to another Contract revision's Run, and `null` when the execution plan and state do not match.
  - Reviewer summaries are cut after four rows and observations after two, with at most five observations per stage. The data keeps them whole.
  - The text prints the block as agent work ("No decision needed"), after any pending decision. The closing `finish` prints the block once more, and its JSON carries the same summary as `review_presentation.summary`.
- The human review page (`workflow review`) gains a "Reviewer results" section for the Run of the current Contract revision. It is labelled as Run history outside the acknowledged digest. Long tokens wrap, and control and bidirectional characters are removed. With an unreadable execution state, the page still renders its audit sections and says the Run history could not be read. Before, the whole page failed.
- The review page draws a Mermaid sequence diagram of the Run, derived from the frozen execution plan and the execution history. Each stage is a column in plan order, each accepted result an arrow, and a note marks where the Run stands. The diagram is left out above 120 results and when the history cannot be read.

### Changed

- This revises the presentation requirement of #1185, which put the whole decision card in front of the developer. Its authority, scope, evidence and decision-quality requirements are unchanged: every choice, the exact revision and every command remain in the card, in `--details` and in JSON.
- New host guidance in the managed router block, the `agent-loop-workflow`, `agent-loop-review-close`, `agent-loop-task-start` and `agent-loop-discipline` skills, and `docs/workflow/humans.md`:
  - Relay `human_decision.brief.lines` and `review_presentation.summary.lines` unchanged in one block.
  - Add one advice line of the host's own that names its evidence or says `none`.
  - Run the developer's answer from the result that was shown.
  - End later messages with the question of each open decision instead of the whole card.
  - A review acknowledgement or Learning disposition returned as `command_template` is agent work, recorded under the agent's own name.
  - Run `init sync-instructions` to refresh the managed block. A project that keeps copies of the managed skills, such as voku/agent-ui, needs `init sync-skills`.
- A regional language tag such as `de-DE` uses the shipped catalog and no longer reports a translation gap.
- `workflow status --all --format=json` `note` has new wording.
- The text of `workflow status --all` shows each pending decision's question in the language of its brief, where 0.21.42 showed the card title, and points to `workflow status <task-id>` for the brief.
- The text of `enter`, `finish` and `quick` strips control and escape sequences from the Context block, and shows a line break inside a row as `\n`.

### Fixed

- Setup again re-records a managed skill or subagent whose source moved to an identical copy elsewhere (for example a package skill replaced by the same skill in the project's own `skills_root`): the install plan leaves an unchanged entry out only while its manifest records the source this project resolves now. Since 0.21.41 such an entry was skipped and kept its old source, which blocked as unverifiable once that source went away (#1809 review follow-up, #1822).

## [0.21.42] - 2026-12-14

### Fixed

- `workflow status --all` no longer hides two boards that hold the same card id: the collision is listed under `unreadable_sources`, and the task shows the card from the later board. A task known only by a card file that does not parse is listed as `unknown` with that failure instead of being dropped (#1689, #1811).

### Changed

- With a non-English language resolved, the confirmation of `workflow approve` (approved, already approved, carries an earlier approval), `workflow reject` and `workflow request-changes` and the execution-profile notes after an approval read in that language in text output, with German shipped. So does the reason `setup wizard --interactive` prints when it asks again after an invalid answer, which closes the gap slice L2 left. The `[OK]`, `[NOTE]` and `[NEXT]` prefixes, commands, task ids, revisions, question ids, options, owner details, the JSON of the decision commands (`notes` included), exception messages and the wizard's non-interactive output stay English. English output is byte-identical (slice L6 of #1699).
- With a non-English language resolved, the text output of `workflow status --all` reads in that language, with German shipped: the heading with its observed time, the host-runtime caveat, the group headings with their counts, `Unreadable sources` and each entry's detail words (`run`, `revision`, `card`, `error`, `next`, `blocker`, `decision`, `claim … since`, `expires`, `no expiry`, `expired`, `session`, `claimed by`, `updated`). Task, run and session ids, lanes, states, kinds, blocker codes and owners, decision types, the next action, error texts, actors, times and the line that sends the agent to the full decision card stay English; a decision's card title keeps the language of its card, as before. English output is byte-identical, and the JSON view is unchanged in every language (slice L5 of #1699).
- With a non-English language resolved, the text output of `workflow report <task-id>` and `workflow history <task-id>` reads in that language, with German shipped: report line labels and detail words (`Workflow report`, `Session … total … active`, `approved by`, `Changed files`, `Validation evidence`, `via`, `exit`, `executed`, `reused, not executed`, `Verification receipt`, `outcome draft`, `Learning … finding(s)`, `Accepted risk`, `recorded at`, `none` and `missing`), and history's heading, note and field labels, which until now stayed English in text. The human review page's "N findings visible" counter reads in that language too, as rendered and after `review.js` filters; `review.js` itself is unchanged and a translated page swaps in its words. Status tokens, ids, commands, paths, times, recorded values, Recall's review findings and the carried-approval phrase stay English. English output and every JSON output are byte-identical (slice L4 of #1699).
- The packaged agent-ui image (`docker/agent-ui`) requires voku/agent-ui `^0.29.0` (was `^0.28.0`). The lock also moves agent-loop 0.21.38 → 0.21.41, agent-learning 0.26.1 → 0.26.2, agent-recall-compiler 0.29.32 → 0.29.33 and agent-skills v0.3.0 → v0.3.1 (#1812).

### Added

- Documentation: `docs/reference/project-commands.md` describes portable project commands for mixed projects, when to use one aggregate check or separate ones, how wizard guidance reaches a Contract, and how TypeScript validation differs from indexing (#1813).

## [0.21.41] - 2026-12-14

### Fixed

- Setup no longer plans byte-identical managed skills and subagents as updates, so it stops offering "update managed assets" right after an install: an entry whose manifest record is current and whose content already equals the projection is no operation (voku/agent-ui#274 finding 8, #1809). The `init sync-skills` and `init sync-subagents` dry runs, and so the `install-assets` dry run, now say `unchanged` for such entries.

### Changed

- Development only: the TypeScript map tests run against TypeScript 6.0.3, and Renovate keeps TypeScript below 7, which no longer exposes the JavaScript compiler API agent-map uses (#1808).
- The Docker image's `composer:2.11.3` stage is pinned to a refreshed digest (#1698).

## [0.21.40] - 2026-12-14

### Added

- JSON `enter` and `finish` add `decision_visual.url` when agent-ui is reachable and the decision view was archived: the page agent-ui serves for the same digest (`/task/<id>/explanation.html?digest=…`). A developer whose agent-loop runs in a container, or who opens files from Windows while it runs in WSL, can open it, unlike `decision_visual.path`. The `agent-loop-workflow` skill tells hosts to prefer the URL and otherwise to resolve the relative path against the developer's own checkout (on WSL with `wslpath -w`); `workflow explain` says its `file://` line is local to the machine running agent-loop.
- The `agent-loop-blindspot-review` skill gains the review shape that projects had kept in their own copies: three more seams (irreversible external writes, an audit trail before them, evidence for a new abstraction), exactly one verdict and one resolution with at most one specialist handoff for a review outside a governed stage, an output template, and a note that project-specific seams belong in a thin overlay skill.
- The `agent-loop-workflow` skill ships three reviewed decision explanations with Mermaid diagrams, taken from decided issues (a refactor gate, an ownership boundary and a dependency direction), and a test that keeps them valid. Agents read one before drawing a diagram for an open decision, and the skill says how to draw for both the HTML page and the terminal text version (#1798).
- The `agent-loop-solution-triage` skill now reads the tracked task first and inspects the owning surfaces before a broad search, asks `new_implementation_required` to cite what was inspected and says it authorizes no implementation, stays read-only with at most one handoff, and gains an output template and a note on project overlays.
- The `agent-loop-surgical-edit` skill names its safety floor (never delete validation, request-forgery protection, output escaping, audit logging or tests to shrink the diff) and also stops for a schema migration, a backward-compatibility break or a change across a security or privacy boundary.

### Changed

- agent-loop locks voku/agent-learning 0.26.2 (was 0.26.1) and voku/agent-skills v0.3.1 (was v0.3.0); the `^0.26.0` and `^0.3.0` constraints are unchanged. The `agent-learning-consumer`, `agent-learning-ctx-evidence` and `agent-skill-promotion` skills now carry guidance projects had kept in their own copies (voku/agent-learning#251), and the `code-review-simplicity` lens 2.1.0 names more code that is never "bloat" and optional fix kinds (voku/agent-skills#96).
- The packaged agent-ui image (`docker/agent-ui`) requires voku/agent-ui `^0.28.0` (was `^0.25.0`) (#1749).
- The release-set dogfood resolves the locked stable voku/agent-skills version from Packagist and compares the installed reference independently, so a new agent-skills tag no longer breaks the clean-consumer gate (#1806).
- agent-loop requires voku/agent-recall-compiler `^0.29.33` (was `^0.29.32`). Prompts compiled through Recall now carry its new shared slice wording in the L1 Operating Contract and the L2 meta prompt: a slice groups related changes that are implemented and validated together, not a single edit; the agent checks the slice plan before the first slice and stops with `HUMAN_DECISION_REQUIRED` / `BLOCKED` instead of amending scope itself (voku/agent-recall-compiler#366).
- With `decision_presentation: html`, `enter` offers the agent-ui decision overview for a Contract approval when agent-ui renders it in the language the CLI renders: the resolved language (host session, user default, then `prompting.language`), or English without a catalog for it. Before, it compared `prompting.language` alone with English. It reads the `language` agent-ui's `status --format=json` reports; an agent-ui that reports none renders English, as before. On a mismatch the CLI shows the overview and names both languages instead of "Optional English agent-ui view". A language without a catalog, such as `fr`, now gets the agent-ui overview, because both render English. `control_plane_presentation` gains `language` when ready: agent-ui's reported language, or `en` when it reports none; otherwise `null`. The front door's own agent-ui lines in `enter` and `finish` (open, status, manual start) go through the message catalog as well (#1699).
- The HTML pages a person opens to review and close a task render in the resolved presentation language (host session, user default, then `prompting.language`), with a matching `<html lang>`: the human review workbench (`workflow review`, `<task>.human.html`, which agent-ui also serves), `workflow report --format html` and `workflow history --format html`. Before, they were English with `lang="en"`. Owner data stays as recorded: Contract text, commands, status tokens such as `passed` or `unacknowledged`, and finding messages. `workflow history` text output stays English. The decision card's Contract-delta labels `Scope` and `Tags` and its validation policy source (for example "Matches project default at Contract base") are translated on display; the card's `validation_policy_source` field keeps the English label. The license footer of offline pages with embedded diagrams follows the page language. The workbench's "N findings visible" counter stays English, because its script rewrites it while filtering (#1699).
- `setup wizard --interactive` asks its questions in the resolved presentation language (host session, user default, then `prompting.language`), with German shipped: each question's prompt and effect, the labels (current, committed, recommended, invalid, options, effect, the preset's review stages), the advisory note, the line naming a session override, the answer hint, `(none)` and the message when input ends early. A prompt that names values, such as the scripts of a manifest or the always-installed skills, keeps those values as they are. The answer words (`k`, `keep`, `r`, `s`, `preset`, `none`), option values, sources, validation messages and reviewer focus texts stay English, and so does every JSON the wizard prints, `--next`, `--answers` and the interactive `answers_document` included. The `git_actions` questions are now four whole sentences instead of one sentence with the action filled in; their English text is unchanged. `setup status`, `host-status` and `doctor` stay English (#1699).
- The text output of `enter`, `finish`, `quick` and `workflow status <task-id>` labels its lines in the resolved presentation language (host session, user default, then `prompting.language`), with German shipped. `quick` now resolves the language as `enter` and `finish` do. Translated are the line labels (Run, Mode, State, Mutation, Complete, Workspace, Next, Result, Goal, Scope, Validation, Disagreements, Manifest, Overall, Policy and its rows, Blockers, Contract, Acceptance criteria, Lifecycle and each of its row names, Amend), the headings for the pre-PLAN discovery, its abstentions, the developer hints, the optional Finding note and Learning maintenance, and the detail words `workflow status` writes (revision, by, recorded by, carried from revision, the retirement reason, no detail). `workflow status` pads its columns by characters, so a label with an umlaut keeps them aligned. Values and tokens stay English (`ready`, `not_ready`, `allowed`, states, actors, paths), as do the action after Next, command templates, the `[WARN]`, `[HOOK]` and `[FAIL]` lines, the Context block, the isolated-workspace sentence, the Learning maintenance message, the interview summary and `workflow status --all`. English text output and every JSON and TOON output are byte-identical (#1699).
- The Standalone distribution workflow reuses the static PHP runtime for pull requests and pushes to `main` through `actions/cache`, keyed on the platform, the ISO week and a hash of `standalone-release.yml`, which holds every pinned build input. Before, every run compiled PHP for all three platforms ("Build CLI" median 6.9 to 9.6 minutes per platform, about 41% of the repository's Actions runner minutes on 2026-12-12/13). A restored runtime goes through the same version, linkage and macOS minimum-version checks as a fresh one. Release tags and manual dispatches never use the cache, so published runtimes are still built fresh.
- The pull-request self-shape dogfood ("Agent-loop shapes itself") observes and records `composer validate --strict` instead of running `composer ci` a second time. The `tests (8.3)` job already runs `composer ci` on the same exact head and PHP version in the same workflow run; across the 57 pull-request CI runs of 2026-12-12/13 the self-shape copy never failed alone. The self-shape job drops by about 3.5 runner-minutes, and its lifecycle gates (blind-spot review, Learning decision, verify, close) are unchanged.
- Observing the candidate in a workspace (as `pipeline` and `finish` do) asks Git which repository configuration files below the state root are tracked with one `ls-tree` and one `ls-files` call for all of them, instead of both calls per file. Observing a commit is unchanged. The tracked set and the candidate tree are unchanged; one `pipeline run` at verify starts 39 Git processes instead of 47, and `PipelineCandidateDriftTest` runs about 5% faster locally. A real-Git test covers configuration tracked only in the index next to an untracked sibling.

## [0.21.39] - 2026-12-13

### Fixed

- Setup manages skills only inside the project. Point host overrides at a local skills directory before installing or updating. External copies remain untouched (#1440).
- On checkout or merge, the map Git hook reads a declared `map.phpstan_config` path with host PHP when it is an ordinary file inside the checkout, so an unrelated checkout no longer starts Docker just to check whether that path changed (#1537, #1766). Links and unavailable host PHP fall back to the configured runtime, which still runs the refresh itself.
- The setup wizard keeps an explicitly entered review budget: entering 3 for `review.attention_every_changes_required` on a project without a budget now proposes pinning it, while accepting the recommendation still leaves it unset (#1776).

### Changed

- The packaged agent-ui image (`docker/agent-ui`) now requires voku/agent-ui `^0.25.0` (was `^0.23.0`), so its lock carries voku/agent-learning 0.26.1 and the voku/agent-learning#249 guidance in the `agent-learning-note` skill. agent-ui 0.23.0 capped agent-learning at `^0.25.0`. The lock also moves agent-loop 0.21.17 → 0.21.38, agent-recall-compiler 0.29.23 → 0.29.32, agent-map 0.26.5 → 0.26.8, agent-kanban 0.5.0 → 0.5.5, agent-edit 0.8.3 → 0.8.6 and five libraries (fidry/cpu-core-counter, phpstan/phpdoc-parser, symfony/polyfill-intl-grapheme, symfony/polyfill-mbstring, webmozart/assert). The Dockerfile and entrypoint are unchanged.
- agent-loop locks voku/agent-learning 0.26.1 (was 0.26.0; the `^0.26.0` constraint is unchanged). Its `agent-learning-note` skill now tells agents to check whether a root cause can be removed before writing a note, and to propose retiring guidance once its cause is verified obsolete (voku/agent-learning#249).
- The two Recall candidate dogfood workflows (`acceptance-criteria-candidate.yml`, `prompt-primitives-candidate.yml`) derive the minimum voku/agent-recall-compiler release from the `^X.Y.Z` constraint in `composer.json` instead of a hard-coded `ref:`, and prove the checked-out commit against `target_sha` in Recall's release marker `.release/<version>.json` on its `main` instead of a hard-coded SHA (#1764). A Recall bump no longer edits the workflows. `AgentFacingPathGuidanceTest` checks the derivation; `ReleasePinConsistencyTest` no longer expects a literal Recall pin.
- `docs/architecture/supported-release-set.md` links to `composer.json` for the current `voku/agent-*` constraints and the `dev-main` branch alias instead of copying them, and `tests/Ci/SupportedReleaseSetDocTest.php`, which only kept that copy equal to `composer.json`, is removed (#1764). A dependency bump no longer edits the doc. The exercised release sets stay as recorded.

## [0.21.38] - 2026-12-13

### Added

- A translation base for human-facing decision text. Decision cards, their text rendering, the offline card snapshot, decision explanation pages and the host front door's agent-ui lines now ask per-language message catalogs (`resources/i18n/<language>.php`, keyed by the English source text) instead of branching between English and German in the code. The German text moved unchanged into `resources/i18n/de.php`, so English and German output is byte-identical. A language is added as a catalog file; [docs/translations.md](docs/translations.md) describes how. `WorkflowPresentationLanguage` (requested language, source, rendered language) and `MessageCatalog` are now listed as stable host APIs, so agent-ui can follow the configured language with its own catalog.

### Changed

- `WorkflowPresentationLanguage::rendered()` is the language a catalog exists for, else English; `isGerman()` is replaced by `catalog()`. `WorkflowHumanDecisionTextRenderer::renderCard()`, `renderDecision()` and `remoteAcceptanceLines()` take a `MessageCatalog` instead of a German flag, and `DecisionExplanation::isGerman()` is removed. None of these was a documented host API.
- The `agent-loop-learning-boundary` skill now says that the `note_scope` and `matching_note_scope` of a LearningNote listed in `learning_maintenance` are review context: the withheld note is not active guidance, and its scope entries are not changes the task must make (#1716). The `agent-loop-workflow` skill already says this for `learning_precedents`. Existing installations pick it up with `init install-assets`.

## [0.21.37] - 2026-12-13

### Added

- Workflow reports show accepted remote verification separately from validation reuse, including the candidate, Actions run and coverage evidence. Offline approval cards show the proposed CI coverage (#1724).

### Changed

- The `learning_maintenance` items that `finish` returns for LearningNotes withheld for evidence review now carry `note_scope` and `matching_note_scope`, like `learning_precedents` items, from voku/agent-recall-compiler 0.29.32's `SuppressedLearningPrecedent` (#1716; constraint `^0.29.32`, locked 0.29.32, was 0.29.31). The notes stay withheld: the message, the review command, which notes are listed and the lifecycle are unchanged. The release-set block and both candidate workflows' minimum Recall pin move to 0.29.32.

## [0.21.36] - 2026-12-13

### Added

- With `interaction.human_explanations=always`, JSON `enter` and `finish` supply an offline visual for pending decision cards. Use `enter TASK --visual --format=json` for one decision under any policy. Codex and Claude Code guidance now links the view with the decision.
- View pending decisions offline with `enter TASK --visual` or `workflow explain TASK --card`. CLI choices show the command and `init doctor` reports presentation settings and offline asset availability.

### Changed

- `workflow report` shows where a reused validation pass came from (#1724). Each session validation item in `buildReport()` and the JSON report now carries `note`, the text agent-loop recorded with the pass, and the text and HTML reports print it. A pass that `finish` took from remote acceptance names the CI run it came from, instead of reading like a reused local run. `docs/workflow/humans.md` and `docs/execution-runner-boundary.md` now say remote acceptance is read from `.agent-loop/init.json` at the plan base, not from `validation_policy`.
- `learning_precedents` items now carry `matching_note_scope`, the note-scope entries that selected the note, from voku/agent-recall-compiler 0.29.31's `RenderedLearningPrecedent::$matchingNoteScope` (#1716; constraint `^0.29.31`, locked 0.29.31, was 0.29.30). The historical note-scope line now lists `note_scope` minus those entries (and minus `matching_task_files`, which also covers a Recall bundle compiled before 0.29.31 without the field), so a matched directory such as `src/Workflow`, or a `./`-prefixed entry, is no longer shown as historical, and Loop no longer compares scope entries with task files itself. The release-set block and both candidate workflows' minimum Recall pin move to 0.29.31.
- Remote acceptance no longer depends on a pre-review list (#1724). When `.agent-loop/init.json` at the Contract base declares `contract.validation.remote_acceptance`, verify of every Contract takes the trusted CI run of the exact candidate instead of running the acceptance list locally; before, a Contract without a pre-review list silently verified locally. Loop now reads the declaration from the base commit where verify needs it, and new execution plans store no copy of it; plans written by 0.21.35 keep their `validation_policy.remote_acceptance` copy, its bytes and digest. The approval card shows the coverage as `subject.remote_acceptance` for every Contract instead of inside `validation_policy`. Candidate identity and CI coverage checks are unchanged, and local validation stays the default.
- `workflow report TASK --format html` renders a read-only offline report with decision history, changes in scope, stage observations and recorded validation durations. Reused evidence is labelled and unmeasured costs stay unknown.
- agent-loop now requires and locks voku/agent-recall-compiler 0.29.30 (`^0.29.30`, was 0.29.29), whose LearningNote scope matching keeps the dot of dot-named paths (#1716). Before, `learning_precedents` reported a matched `.github/workflows/...` file as `github/workflows/...`, so the historical note-scope line could list a file the task itself matched. The release-set block and both candidate workflows' minimum Recall pin move to 0.29.30.
- `learning_precedents` items now carry `note_scope`, the scope the earlier case's LearningNote declared, from voku/agent-recall-compiler 0.29.29's `RenderedLearningPrecedent::$noteScope` (#1716; constraint `^0.29.29`, locked 0.29.29, was 0.29.28). The text output of `workflow plan` and `enter` adds a line "The earlier case's scope also named (historical evidence, not by themselves required changes)" listing, once each, the entries outside `matching_task_files`, and the `agent-loop-workflow` skill labels them the same way at Contract approval. The note scope does not change the Contract's scope, and Loop still reads precedents only through Recall. The supported release set declares the new constraint.

## [0.21.35] - 2026-12-12

### Added

- Decision history and provenance (#1741). When a developer answers a Contract decision, the generated choice commands carry the content digest of the explanation they saw. At the mutation boundary agent-loop checks that document and the pending subject, and records the association, or leaves it unverified when the evidence is missing or stale. Approval authority, the WHY rules and existing commands are unchanged. Saved and rendered explanations are kept as local content-addressed snapshots, which can contain private material; nothing is uploaded or expired automatically. `agent-loop workflow history <task-id>` shows a task's decisions and revision comparisons as text, JSON, offline HTML or a checksum bundle (`--verify <bundle-file>` checks its internal integrity). `--file`, `--symbol` and `--commit` find related Contracts by scope or candidate tree, which does not prove causation. `agent-loop workflow process-review <task-id>` reports process counts.
- `agent-loop workflow review <task-id>` prints a compact summary of the scoped line changes and a link to the local HTML review, which shows the same summary and highlights additions and deletions (#1736).

### Changed

- `workflow context` and continuation prompts show what changed since the last named Contract approval: changed field names and list counts, without quoting old commands (#1742). An unapproved draft is told apart from a named approval, the hint is dropped when the budget is tight, and incomplete history is flagged. The approved-scope heading is no longer shown on an unapproved Contract.
- The generated router routes pending human decisions to the installed `agent-loop-workflow` skill, which says when to offer or create a decision explanation, how to deliver the offline page and how to fall back to terminal output (#1735). Existing installations pick it up with `init install-assets` and a fresh session.
- agent-loop locks voku/agent-map 0.26.8 (was 0.26.5; #1733) and voku/agent-recall-compiler 0.29.29 (was 0.29.28). The declared constraints are unchanged.

- The installed router and the `agent-loop-workflow` and `agent-loop-review-close` skills now say that when a complete `finish` reports `isolated_workspace`, the reviewed change is still uncommitted in that Run worktree, so the host performs its `host_work` (integrate the change, then remove the worktree) instead of stopping at `next_action` `none` (#1724).

- The `agent-loop-task-start` skill now tells the planning agent to weigh `learning_precedents` before it asks for Contract approval (#1716). Its After PLAN step has the agent check each precedent's root cause against the current repository and revise the candidate with `workflow plan --supersede` only where that evidence justifies it, before returning to `enter`; a `blocked` or `unavailable` preview's message is relayed with the approval request. The plan output already asked readers to consider the precedents, but the skill sent the agent from PLAN straight to the approval card without telling it to act on them. The `agent-loop-workflow` skill presents them as a compact advisory beside the Contract approval card, with root cause and how the plan handled them, and labels a note's files outside the scope as historical evidence. No gate, acknowledgement or recorded state is added, and the approval card itself is unchanged.

- Isolated Run workspace follow-ups (#1724). `enter` now fails with `WORKSPACE_PREPARE_DIRTY`, naming the paths, when the prepare commands leave changes in the Run worktree that Git does not ignore; otherwise those changes would join the candidate. It retries prepare in the same worktree once they are ignored or removed. A retired Run no longer claims its worktree, so the pipeline commands report the retired Run instead of `STALE_CANDIDATE`, and `enter` neither names nor recreates a deleted worktree. Once an isolated Run is closed, `finish` names the worktree that holds the reviewed change, which agent-loop never commits (`isolated_workspace.path` and `.host_work` in JSON, a `Result:` line in text, both saying the host integrates it and then removes the worktree). The `enter` and `pipeline stage` text now say that agent-loop itself runs from the owner checkout.

- agent-loop now allows and locks voku/agent-learning 0.26.0 (`^0.23.4 || ^0.24.0 || ^0.25.0 || ^0.26.0`, locked 0.26.0, was 0.25.0). This brings 0.25.1's authoring rule to record only sources that prove a note's lesson, and 0.26.0's `agent-learning-note drop-evidence` (voku/agent-learning#246). A new note that follows the rule no longer goes `review_needed` when an agent edits the file the note tells it to edit. An existing note that records such a file stays stale until `drop-evidence` removes it, as #1737 did for the release-set note. The supported release set declares the new constraint.

- Opt-in isolated Run workspace (#1724): with `contract.workspace: "isolated"` committed in `.agent-loop/init.json`, `enter` registers one worktree for the Run, detached at the Contract base, at `<parent>/<checkout>.agent-loop-runs/<task-id>-<run>` next to the owner checkout, runs the committed `contract.validation.prepare` commands there once, and prints its path (`workspace` in the JSON). The execution plan freezes the path and the prepare commands as `workspace`, and the Contract approval card shows them, so approving the Contract approves running them. `pipeline stage`, `submit`, `run`, `status` and `recover`, `workflow attention --repair` and `finish` use that worktree when `--workspace` is omitted; the pipeline commands and `finish` refuse another one (`WORKSPACE_BOUND`). So build, review, repair, candidate validation, verify and finish all see the same content, validation runs there without an export, and the owner checkout and its unrelated changes stay untouched. A missing or foreign worktree stops the pipeline commands with `STALE_CANDIDATE`; a later `enter` reuses the worktree, creates a removed one again at the base and refuses a path that holds something else; a failing prepare command fails `enter` with `WORKSPACE_PREPARE_FAILED`. When the project root is itself a linked worktree (a Runner's or host's), no nested worktree is created; an execution consumer that passes its own Run worktree from the owner checkout should keep the project `shared`. Unconfigured, `shared` and unreadable values keep today's behaviour and plan bytes; an unreadable value is shown on the card as `workspace_error`. `commit_authority` is unchanged, and removing the worktree after the last `finish` stays host work. The setup wizard does not ask for it yet.

- `composer ci:pre-review-static` now also runs slop-scan (`@review:slop:install`, then `@review:slop`), before `@phpstan` (#1724). The pre-review validation this repository declares runs that script, so a slop-scan finding now fails pre-review, before the reviews, instead of failing `composer ci` at verify after them and costing another build and review round. Measured added cost: with slop-scan's tools installed and its scan cache warm (`tools/slop-scan/vendor/` and `.slop-scan.cache.json`, both Git-ignored, as in a checkout that ran it before), about 0.5 s for the install step and 1.0–1.2 s for the scan; without them, as in an exported candidate or a fresh worktree, about 3.3–3.6 s for the install and 28–36 s for the scan. `composer ci` keeps its exact step list, which still ends with the same two steps.

- Opt-in remote acceptance (#1724): a project that commits `contract.validation.remote_acceptance` in `.agent-loop/init.json` (provider `github_actions`, the trusted workflow file, its events, and for every acceptance command the CI jobs and steps that run it) has a plan with a validation policy freeze it as `validation_policy.remote_acceptance`, and the Contract approval card shows it; an invalid declaration refuses the plan with `REMOTE_ACCEPTANCE_CONFIG`. For such a plan `pipeline run` and `pipeline submit --auto-verify` no longer run the acceptance list on the host at `verify`: they return `host_work` to commit exactly the candidate tree on the base, push it fast-forward and attach the trusted run, and `commit_authority` reports `publish_candidate_only` (`remote_acceptance_publication`), allowing only that commit and push. `pipeline remote-validation <task-id> --run <url>` then needs no `--by`: Loop accepts the run only when it completed from the frozen workflow and event in the plan's repository on exactly the candidate, the workflow file is unchanged since the base, and every covered job and step of that run attempt, read from GitHub, ran on its head and concluded `success`; anything else is refused and writes nothing, and a failed or timed-out covered job or step stops `verify` at Attention, where a human chooses retry, one source repair or retire; that evidence never satisfies `verify` or close. `finish` reuses that pass in the owner checkout and under `--workspace`. `pipeline run --local-verify` runs the list locally instead. This avoids local acceptance runs that measured, per task, 143–296 s for `composer ci` at verify (median about 185 s), plus 159–296 s more at `finish` when reuse did not apply; with remote acceptance the suite runs once, in CI. Without the key nothing changes, and `--by <named-human>` attestation still works.
- `docs/workflow/lifecycle.md` now lists everything that makes `finish --workspace` run the commands again after verify in a worktree: `git add` or commit there, a commit, push or fetch that moves a ref, creating a branch, tag or stash, deleting or pruning a branch, and `git push -u` writing the shared local Git config (#1724).
- The governed-overlap record reads the touched files through agent-edit's typed receipt reader (`EditReceipt::fromBundle()` / `repositoryPaths()`, voku/agent-edit 0.8.6) instead of decoding `execution.json`. Under a nested map root, dry-run planned changes and Map-manifest evidence are map-root-relative; they are now compared with repository-relative Contract scopes in the same frame, so such an overlap is no longer missed. A receipt agent-edit cannot read (unknown schema, malformed, or a pending publication journal) now produces the existing "overlap could not be recorded" warning instead of counting as untouched. Requires voku/agent-edit ^0.8.6.

- `edit refactor` records when a refactor touches files that another governed task's Contract scopes, and does not refuse it (#1483, V2-04 decision: record overlap, don't block). The gate still reads only `--task`, so a plan run under a local label or another task id can change files of a task whose Contract is unapproved. Loop is not a filesystem security boundary, and a native edit or standalone `agent-edit apply` would bypass any such block anyway. After a successful apply or dry run, files from the agent-edit receipt (`changed_files`, or `planned_changes` for a dry run) are matched against the Contract scope of every other task whose governed work is still open. A match prints `- governed overlap: GOV-1 (contract candidate): src/Service.php; recorded in governed-overlap.json, not enforced` after agent-edit's output, whose first line is unchanged. It also writes `governed-overlap.json` (`label`, `enforced: false`, `overlaps[]` with `task_id`, `contract_status`, `contract_revision`, `paths`) into the bundle. `edit refactor verify` repeats the recorded overlap. A Contract that cannot be read is recorded as `unreadable`. No new gate, approval or exit code. `TaskContractStore::taskIds()` lists the tasks with a current Contract.

- `docs/workflow/lifecycle.md` now states the order in which `finish --workspace` reuses verify's pass: verify in the worktree, then every `finish` step with the same `--workspace`, and only then stage, commit or push the candidate (#1724). It names the reason as a current technical limitation, not the intended workflow: the reuse identity binds HEAD, the index and the refs, and all worktrees of a repository share the refs. So a `git add` or commit in that worktree, or a commit, push or fetch in any worktree that moves a ref (another task's included), makes `finish` run the commands again. That costs time, never a false pass. The canonical-order paragraph now says that in its order (exact-head PR CI before `finish`) `finish --workspace` runs the declared commands again. Documentation only.

- `finish --workspace <worktree>` can now reuse a declared command's pass instead of running it again, when `verify` ran in that same worktree (#1724). Before, a bound `finish` always executed every declared command (#1487); on this repository that is `composer ci`, which took 162–296 s per `finish` in recent Runs. Now `verify` in a registered candidate worktree without an export records `validation_identity` receipts when the plan has a frozen validation policy, as it already did in the owner checkout. A bound `finish` reuses a command only from the accepted `verify` attempt's receipt, and only when the identity observed in the worktree now still equals it. It never reuses a pre-review pass, the Git-independent declaration or a remote attestation. The identity now also binds the canonical real path of the checkout or worktree (identity schema v4), because a `Makefile` or script may depend on where it runs. So a receipt from the owner checkout or another worktree with the same content executes the command. Receipts written before this change use the old schema and execute once. The probes behind the identity (Git metadata, configuration, toolchain) now run without inherited Git location variables (`GIT_DIR`, `GIT_INDEX_FILE` and the others `GitLocationEnvironment::withoutRepositoryLocation()` removes), as declared validation runs, so a Git hook or outer tool that exports them can no longer make the identity read another repository or index (review finding on #1728). They run as argument lists in the workspace instead of as shell command strings; the PATH lookup passes the tool name to `sh -c 'command -v "$1"'` as an argument. Pre-review in a worktree records no receipts, and reuse between pipeline stages stays in place only. Command order, the execute-the-rest rule, the failure rule and `--revalidate` are unchanged. Measured on a disposable governed Run in a clone of this repository with this change (standard profile, `composer ci` declared): `verify` ran `composer ci` in the candidate worktree in 156 s, and the first `finish --workspace` on that worktree took 1.4 s and executed none of its 1 declared command, recording `composer ci` as `reused, not executed: verify attempt 1 passed it on the accepted candidate and the identity is unchanged`.

## [0.21.34] - 2026-12-12

### Changed

- A Run whose candidate went back to build after a failed validation now says why. The `verification` reason in the run manifest becomes `independent review pipeline is incomplete at stage build; the last validation failed: <failure>` (one line, at most 500 characters), and the progress projection's current Implementation step carries that reason. Before, only `pipeline status` showed the failure, so agent-ui pages read "incomplete" with no cause. The failure comes from the same `ValidationRepairFeedback` the repair prompt uses. Reasons still start with the same text, so routing that matches on it is unchanged. Found by the agent-ui recovery dogfood on 0.21.32 (`vendor/bin/phpunit` missing, exit 127).

- The generated router now tells the host to end each message to the developer with the open decision's question, in a final paragraph of its own, for as long as the decision stays open, even when the message reports other work. While several decisions are open, that paragraph holds the question of every one of them. Before, a status message about other work could leave out an open Contract approval. Claude Code's reply suggestion then offered "Approved, revision 1" with nothing in the conversation saying what it would approve. No card, CLI output or gate changes.

## [0.21.33] - 2026-12-11

### Changed

- The generated router's "Symbol refactors" line no longer sends every PHP rename, move or removal into a governed task (#1709). In a governed task, `edit refactor <plan> --task <id>` still takes the task id, and its Contract gates the edit. A refactor the developer asked for directly, outside any governed task, uses a short local label and needs no card or Contract; the facade already allowed this, but the router named only `<task-id>`, so a host created a ticket for a plain rename. The line also names `map refresh` before `edit refactor verify`, because verify refuses the stale map after the edit, and it forbids moving a governed task's work to a local label. It names only `agent-loop` commands, so it holds for the standalone download, which ships no `agent-edit` binary. The mutation gate is unchanged; a new test shows that an unapproved Contract still refuses the edit before any source change.

- The router and the `edit refactor` help no longer rebuild the refactor bundle path from the task id (#1710). `edit refactor verify --bundle` now takes the path `edit refactor` printed ("Refactor execution bundle prepared: PATH"). The old hardcoded `.agent-loop/edit/<id>` was wrong when `paths.state_root` moves the state folder or `--output-dir` is given (review finding on #1713). `edit refactor --help` describes `--task` as the governed task id, or a short local label outside any governed task, instead of "Required governed task ID"; a governed task's Contract still gates mutation. Tests apply and verify with the default state root, a configured `paths.state_root` and an explicit `--output-dir`. No option, configuration or gate changes.

- `edit refactor verify` no longer reports residue for old-symbol mentions inside installed host copies that the setup manifest proves are unchanged copies of a first-party package (#1710, #1709). A consumer's class rename of `Cart` stayed `incomplete` only because the installed `code-review-architecture` skill shows `Cart $cart` in an example; editing that copy would only make it diverge from voku/agent-skills. A copy is excluded only when all of these hold:
  - the drift check reports it `current`;
  - its manifest owner is a first-party package and this repository is not that package's own repository;
  - its source lies outside it;
  - it resolves inside the project without a symlink.

  Project- and local-owned skills (even managed and unchanged), locally edited copies, unmanaged files and project docs are scanned as before, and a host target whose manifest cannot be read excludes nothing. When the configured asset sources conflict (for example two skill roots defining the same skill), verify warns and excludes nothing instead of failing. Excluded mentions are counted in `residue.excluded`, with the copies listed in `residue.unchanged_projections`. Requires `voku/agent-edit` ^0.8.4. No option or configuration is added.

## [0.21.32] - 2026-12-11

### Changed

- The setup wizard now proposes an explicit answer even when it equals the default in force, so the choice is stored in `.agent-loop/init.json` and survives a later default change (#1632). This applies to `map.languages`, `prompting.language`, the interaction questions and the projected `git_actions` defaults. `keep` and `recommended` on a default still propose nothing, and a value already stored proposes nothing when given again. `prompting.language` now reports `current_source: agent-loop default` when `init.json` exists but sets no language, and the interactive `answers_document` records `keep` and `recommended` as actions.

### Fixed

- The blind-spot report of a governed Run no longer warns `missing_review_checkpoint` after the pipeline's independent review passed (#1706). When every review stage of the execution plan has a pass on the accepted candidate as its latest result, `finish` passes that review to Recall as a `ReviewCheckpoint` (requires `voku/agent-recall-compiler` ^0.29.28), and the report names the stages and their context ids instead. Hosts had turned the warning into an extra developer decision on every task. Without such a pass (no plan, a review not yet run, or `changes_required`), the report is unchanged.
- The PHP setup skill now tells the host to make the first setup-wizard call without `--answers` and to create a versioned answers file, which the wizard requires. It also says to re-run the wizard between applied changes, because an earlier `apply` route can carry stale evidence such as the current map paths.
- `workflow status` and `workflow manifest` no longer report a finished (closed or retired) Run's manifest as `stale` only because the map or search-index reference moved after close, for example after the post-commit map refresh. Such a manifest is `current` and the additive `storage.reference_drift` names the moved references; any other difference, and any difference on an unfinished Run, still reports `stale` (#1703).

## [0.21.31] - 2026-12-11

### Added

- `setup wizard --answers` (and the final `--next` result) lists `unanswered`: the asked questions the answers leave out, in contract order (#1632). A real Claude Code host, driving the wizard step by step in a dogfood run, switched to `--answers` one question early. The result looked complete and silently dropped the optional `git_actions.merge`. The list is empty once `--next` reaches `step: null`. Answers, changes and the schema version are unchanged. The `agent-loop-php-setup` skill now routes a request to configure project settings to `setup wizard --next`, which the host had only found through `--help` after a nudge. It also tells the host to number questions as `progress.position` of `progress.total`; `step.order` also counts skipped questions, and that mismatch had made the host announce the last question early.

### Documentation

- `docs/reference/configuration-coverage.md` lists every `.agent-loop/init.json` setting a reader accepts, which wizard question proposes it, and why the others are left to a reviewed hand edit or are candidates for a later question (#1632). `ProjectConfigurationCoverageTest` fails when a setting is added to the loader's defaults or to an owner's key list, or a wizard question is added, without being classified there. For that test, `InitConfigLoader::RUNTIME_CONTAINER_KEYS`, `InitContractSettings::VALIDATION_KEYS` and `InitReviewPolicySettings::REVIEW_KEYS` are now public constants. The readers use them unchanged, and the warning texts are identical. No setting, default or wizard question changes.

## [0.21.30] - 2026-12-11

### Added

- The decision card for a failed `verify` or `pre-review-validation` (`runner_failed`) offers `retry_with_remote_ci` (#1602). On a host that cannot run the checks, it records the same retry as `fix_then_resolve`, and its effect names the next step: attach a passed CI run of exactly the candidate with `agent-loop pipeline remote-validation <task-id> --run <exact-candidate-ci-run-url> --by <named-human>` (#1664). That import is refused while the Attention is pending, so the card never offers it as a command. No check or authority changes.

### Fixed

- The decision-card service map for embedding hosts (GH-1355) now names `WorkflowHumanDecisionService::acceptRiskAndCloseWithBoard()` for the `accept_risk` choice instead of `acceptRiskAndClose()` (#1688). The receipt-only method drops what the board did on that close, so a host following the map could not show a refused archive or its repair, which `workflow close` prints. Both methods are unchanged; the receipt-only method's docblock now says what it drops.
- When someone else's live claim holds a linked card as `enter` prepares a Run, its warning now names the holder's release, `agent-loop board card release <card-id>[ --board=<id>] --by=<holder>`, and `agent-loop enter <task-id>` as the step that moves the card on (#1686). Before, it named only the holder, while the close warning already named the release. A claim with no expiry never expires, so one the synchronisation left in the approver's name before 0.21.10 held the card with no hint how to free it. agent-loop still never releases or ignores a claim, and names no repair command, because only the holder can release it. `KanbanLaneSynchronizer`'s signatures are unchanged; no caller passes `executingActor` yet.

## [0.21.29] - 2026-12-10

### Changed

- `workflow status --all` and the coordination view (`WorkflowCoordinationProjector`) take one HEAD snapshot per view instead of asking git once per pending Contract approval (voku/agent-ui#256). Every approval's subject names the checkout's HEAD, and all approvals in one view now name the same snapshot; another process can still move HEAD while the view is built, and the next view reads it again. Before this, each pending approval started its own `git rev-parse` subprocess. On a workspace with 500 active cards, 500 archived cards and 200 pending approvals, the view took about 1.7 s; it now takes about 1.2 s. The output is unchanged. `WorkflowHumanDecisionProjector` takes an optional HEAD reader for this; without one it asks git as before.
- The coordination view resolves the board root once per view instead of up to three times per pending decision (voku/agent-ui#256). `ProjectLayout::boardRoot()` walks the whole board tree, archive included, to refuse a symbolic link, and the task-validity readers behind every pending decision each resolved it again. Now the view builds one `BoardRootSnapshot` and hands it to `WorkflowHumanDecisionService::availableActions()`, and from there to `TaskValidity::candidateGiveUpCode()`, `TaskValidity::unlistedCardCode()`, `BoardArchiveSettlement::archive()` and `BoardRunSync::listedCard()`. Each of them takes it as an optional last argument. The snapshot lives only for one view. The next view walks again, and every writer, including `TaskValidity::assertStillWanted()`, resolves the board root itself right before it writes. A refused tree is not kept. On the fixture above, Loop's projection fell from about 1.16 s to about 0.46 s, and agent-ui's `/coordination` page from 2.43 s before both changes to 0.52 s. The JSON output is byte-identical, and a board tree with a link is refused as before.
- The coordination view's own board read and the remaining board reads of a pending decision's presentation now use the same per-view `BoardRootSnapshot`: `TaskValidity::boardSelector()`, a paused card's resume command, and an unattributed archive's disposition (#1681 review). `TaskValidity::boardSelector()` takes the snapshot as an optional last argument. `WorkflowCoordinationProjector` takes an optional board-root resolver, and a test uses it to pin one walk per view. The output is unchanged.

### Dependencies

- Development dependencies only, locked: `symfony/yaml` 7.4.26 (#1669) and `phpunit/phpunit` 12.5.48 (#1642). Runtime requirements are unchanged.

## [0.21.28] - 2026-12-10

### Fixed

- A card a named human restores from the archive after its governed Run closed is no longer archived again (#1406, decision (A), NG-8 (i)). Since #1668 a closed Run with an active card offered `workflow close` as its executable next action, and that close archived the card, so an agent following `next_action` undid a human's restore, for example of a multi-item card with items left. Now, when agent-kanban's `Restored by` names someone and `Restored at` is later than the close receipt's `verified_at`, `workflow status` and `finish` report no `board.active_after_run_complete` and name no close (the manifest's board reference shows `restored_by` and `restored_at`), `workflow close` leaves the card where it is with a warning and no repair, and `finish`, which closes nothing on a closed Run, leaves it too. The receipt is unchanged. An unnamed restore, one by agent-loop's own or a reserved `standing:` actor, or one not later than the close (a crash leftover of that close), is reconciled as before, and a later Run of the task archives the card normally.
- `workflow status <task-id> --format=json` and `workflow status --all --format=json` no longer crash on an argument that is not valid UTF-8 (#1406). The JSON error object echoes the refused argument, and `json_encode` threw on its invalid bytes, so the command ended in a PHP fatal error with exit 255 instead of `status: error` and exit 1. Invalid bytes now become U+FFFD in `task_id` and `error`. Text output was not affected.

### Documentation

- `docs/workflow/lifecycle.md` now describes the two closed-Run cases that name no close: an archive that already holds a card with the same id, and a board that refuses the way to the completed state (no permitted transition path, or a verifier refusal on the way) (#1406).
- Correction to the 0.21.10 upgrade note on linked Kanban cards (#1406). It named only a closed task's card in `VERIFY` on a board with an archive. Since 0.21.10, a closed task's card still in `BACKLOG` or `READY` on a board with the default lanes and transitions is reported as `board.active_after_run_complete` as well, and `workflow status`/`finish` name the close that reconciles it. The released section is unchanged.

### Dependencies

- Require `voku/agent-kanban ^0.5.5` (locked 0.5.5): it records `Restored by` and `Restored at` for `card restore --by` and reads them through `CardRestore::restoredBy()` and `restoredAt()`.

## [0.21.27] - 2026-12-10

### Fixed

- `workflow close` of a closed Run whose card is still active no longer hides why the board blocks it (#1406). With an unreadable board (an invalid `kanban.config.json` or a card agent-kanban cannot parse), the refusal used to say only `Final Run projection is not complete after close: blocked`. Its text and JSON error now carry the projection's next step, the agent-kanban error under `board.unreadable` and what to repair, and say that the durable close evidence is unchanged. The exit code, the outcome and the receipt stay as they were; once the board is repaired, the same close reconciles the card.
- `docs/workflow/lifecycle.md` no longer says that an `enter` which finds the Run already prepared leaves the board alone. Since #1668 it moves a card still waiting in a waiting lane back to the active lane, unless a named human paused the task there, someone else's live claim holds the card, or the board permits no move toward the active lane.

### Dependencies

- Require `voku/agent-kanban ^0.5.4` (locked 0.5.4). 0.5.4 writes `Archive disposition` and `Archived by` into the live card before the card moves into the archive, so a failed archive leaves a live card, not an archived card without the fields that the named board archive settles from (#1406, voku/agent-kanban#82).

## [0.21.26] - 2026-12-10

### Added

- A host that cannot run the approved checks can accept a passed remote CI run instead of retiring the Run (#1602): `agent-loop pipeline remote-validation <task-id> --run <github-actions-run-url> --by <named-human>`, for `pre-review-validation` and `verify`. Before anything is written, the owner checks:
  - the run is completed and successful;
  - it belongs to the `origin` repository;
  - the workspace holds the accepted candidate;
  - the run's head commit holds exactly that candidate on the governed base. Any other change is refused with `REMOTE_VALIDATION_CANDIDATE_MISMATCH`, and a missing commit is refused until it is fetched.

  The named human attests that the run covers the required commands; Loop does not observe which commands ran. An immutable attestation under the Run's `remote-validation/` directory records the run, the binding, the commands and the human, and each command gets `remote_validation` evidence. Further behaviour:
  - `verify` still runs its consistency check locally.
  - The import is pass-only.
  - `finish` reuses a remote `verify` pass instead of executing the command.

  The run is read through `gh api` (`GitHubActionsRunSource`); `RemoteValidationRunSource` lets an embedding host supply another reader.
- The board wins (#1406). A named human who archives a task's card ends its open governed Run at the next `enter`, `finish` or writing `pipeline` command, without a decision card:
  - `card archive <id> --disposition=completed --by=<name>` retires the Run as the new status `board_completed`. The task counts as done on the board's word, and the retirement records that Loop verified nothing: no validation, review or Learning decision was required.
  - `--disposition=dropped --by=<name>` retires the Run as `abandoned`.

  The retirement names the archiver and the card. `workflow status`, `pipeline status` and other read-only projections write nothing and name `finish` as the next command (`board.task_card_archived_by_human`). An archive without a name or without a disposition, while a Run is open, is the human decision `board.task_card_archived_unattributed`. Its card offers restoring the card, closing the Run as `board_completed` (`workflow retire --status board_completed`, offered and accepted only when the card is archived as completed; the retirement records that Loop verified nothing, next to the human's reason), retiring it as abandoned, or stopping. Loop writers refuse while either code stands. This needs agent-kanban 0.5.2 (`Archived by`).
- The board pauses and resumes an open Run (#1406). The human wins.
  - A card a named human moves out of work back to a waiting lane (`board card move <id> --to=READY --actor=<name>`, from DOING, REVIEW or another lane of work) pauses the task. It is the human decision `board.task_card_paused`. Its card offers moving the card on in the human's name (the printed resume command), retiring the Run as abandoned, or stopping. No Loop command moves the card back, and Loop writers refuse while the code stands. `workflow status` shows the board as `paused` with `paused_by` and `moved_from`.
  - Every other card that waits in BACKLOG, READY, TODO or PLANNED while the Run is open and not yet complete is moved to the active lane by the next `enter` or `finish`. This covers an unnamed move, Loop's own move, and a named move out of BLOCKED or another waiting lane. Before, only `enter` moved it, and only while it prepared a Run.
  - `workflow status` and `pipeline status` move no card. They report the drift as `board.ready_with_governed_run` (new, any waiting lane but BACKLOG, any board topology) or `board.backlog_with_governed_run`, with `agent-loop enter <task-id>` as `repair_action` and `repair_invocation`. The repair is omitted while someone else's live claim holds the card, or where the board permits no move to the active lane.
  - The next action of a completed Run whose card lags behind (`board.active_after_run_complete`) is the board's own repair command where it names one (`workflow close <task> --status done`), instead of a prose instruction.
  - The first preparation no longer moves a card a named human put in BLOCKED (`Moved by`); it stays where the human put it. An unnamed BLOCKED card still starts with the Run.

  This needs agent-kanban 0.5.3 (`Moved by`, `Moved from`).

### Fixed

- A named human's pause can no longer be lost to a race (#1406). `enter` and `finish` judged the card, then the board move read it afresh and did not ask again whether it was paused, so a pause made in between was moved back to work. The move now acts only on the card revision that was judged (`KanbanLaneSynchronizer::synchronizeWorkStart(judgedRevision:)`), after the pause check on that same read; a card that changed since is left alone, and every write still names the revision it read.
- A directory or dangling symlink at `.agent-loop/init.json` is no longer read as "no config": the loader reports `[WARN] setup config: the config path exists but is not a readable regular file`, and every reader treats it like invalid JSON: git actions read as `denied`, and interaction settings, host policy warnings and `workflow context` ignore its values (`init wizard` already refuses such a path). A genuinely absent file still keeps the defaults silently. The readers now share `InitConfigLoader::isUnreadable()` instead of matching the warning text.
- `quick` on a task that already has a Contract now says how to continue it: `agent-loop enter <task-id>`, with a larger `--max-bytes` if its context did not fit. `quick` approves the Contract before it builds the context, so a run whose context failed leaves the task approved and prepared.

### Changed

- Decision guidance (the `agent-loop-workflow` skill, the managed `AGENTS.md` router and `docs/workflow/humans.md`): an agent presents a decision's choices by label and effect and leaves their commands out of the message unless the developer asks. The developer answers in chat; the agent runs the chosen command itself with `--by <developer>` and, where accepted, `--recorded-by <agent>`, and never asks them to type, paste or `!`-prefix a command, which a remote or phone session cannot run. The answer binds only the decision it was given for: when the owner refuses because the decision changed or the actor lacks authority, the agent presents the current decision instead; human content a command needs (an answer text or a reason) is asked of the developer, never written for them, and only a mechanical invocation error on the unchanged decision is corrected without asking again. The interview-waiver step no longer forbids running a waiver the developer chose. The CLI text and the JSON card still carry every choice's command, unchanged.

### Dependencies

- Require `voku/agent-kanban ^0.5.3` (locked 0.5.3), for `Archived by` behind the named board archive and `Moved by`/`Moved from` behind the board pause (#1406). voku/agent-ui already allows `^0.4.9 || ^0.5.0`.

## [0.21.25] - 2026-12-09

### Added

- The shipped `code-review-error-handling`, `code-review-simplicity` and `code-review-type-safety` lenses are selectable reviewers `error-handling`, `simplicity` and `type-safety` (#1632). Each compiles into one read-only, fresh-context stage like the other catalog reviewers, may be required, and submits `changes_required` only for a Contract defect. Defaults, preset chains and the review budget are unchanged.
  - The setup wizard's `review.reviewers` and `review.required_reviewers` questions add `option_details` (catalog focus, requirable, skill) per option, and the interactive form prints each reviewer's focus. Option ids, answers and schema version 7 are unchanged.
- A project can state whether agents may commit, push, open pull requests and merge on their own: `git_actions.commit|push|pull_request|merge` in `.agent-loop/init.json`, each `denied`, `ask` or `permitted` (#1656). It is workflow guidance, never permission and not a security boundary.
  - `GitActionPolicy` derives each effective value with its source. An action the project leaves out keeps the earlier behavior: commit states no preference (`unset`), and push, pull request and merge read as `denied` while `host_policy.publication` is `projected`, or `unset` when it is `host_managed`. A malformed value or section is a `[WARN] setup config: git_actions…` diagnostic and reads as `denied`, never as `permitted`; an unknown action name is reported and ignored.
  - `workflow context` (and the context of `enter`) always carries one `Git actions:` line with the effective values and sources, and that project policy grants no execution authority: the pipeline's `commit_authority`, approval, CI and merge gates and workflow, host and user restrictions stay binding. A configured `permitted` is rendered as `not prohibited by project policy`, so the guidance never claims a permission nothing has determined. It is in the protected authority category, so a context budget never omits it and fails closed when it cannot hold it. An omittable legend line spells out each value and source. The JSON context adds `git_actions`.
  - Setup wizard schema version 7 appends `git_actions.commit`, `git_actions.push`, `git_actions.pull_request` and `git_actions.merge` with the effective value, source, options, recommendation and a per-key `manual_review` fragment; answers files of versions 1–6 stay readable. In the interactive flow, Enter skips an optional question whose recommendation would propose a change when there is no current value to keep.
  - `host_policy.publication`, the host deny rules it projects, `CommitAuthority` and the stage prompts are unchanged.
  - Compatibility limitation: the protected line needs room. At the smallest budget `workflow context`, `enter` and `quick` accept (`--max-lines=12 --max-bytes=512`), the context now fails closed with `Context budget cannot preserve protected projections; increase --max-lines/--max-bytes.` instead of rendering; before, it rendered with omissions. Raise the budget (640 bytes is enough for the fixtures in the test suite); the default budget (120 lines, 12000 bytes) is unaffected.

### Changed

- `workflow learn` records the Learning decision through `WorkflowLearningRecorder`, the same writer as `finish` (#1483), so task validity and Finding lineage are checked in one place. Unlike `finish`, it still needs no review acknowledgement: it may decide from failed validation or review evidence, and only ok/warn reports can be acknowledged. A PHPStan rule (`OnlyLearningRecorderWritesLearningDecisionsRule`) reports any other production class that calls agent-learning's `RunLearningDecisionStore::record()`.

### Fixed

- `quick` refuses `--max-lines` below 12 or `--max-bytes` below 512, as `enter` does, before it creates or approves a Contract; before, a tiny budget failed only after the Contract was approved and the Run prepared.
- The interactive setup wizard shows a reviewer's focus up to its first sentence end without cutting at an abbreviation such as `e.g.` or a version number.
- The interactive Enter rule of the setup wizard (keep; else skip an optional question whose recommendation would change something; else the recommendation) is documented in the key table and has a dedicated test.
- Task validity is enforced by the writers themselves, not only by the commands in front of them (#1483). `GovernedRunStore::prepare()` and `assertMayPrepare()`, `ReviewAcknowledgementStore::record()`, `WorkflowLearningRecorder::record()` and `RunVerificationReceiptStore::record()` refuse, before they write anything, while the task's board card is archived as dropped or missing for an approved Contract (`TaskValidity::assertStillWanted()`, the same predicate approval already used). A card that cannot be read refuses too. Two side entries that wrote while the card was dropped are closed: `workflow learn` and `workflow close --accept-risk`, whose accepted-risk record and receipt were written. A closed or retired Run is not questioned, and `workflow retire` stays available. Remote issue validity remains a front-door check.
- The `ExecutionGateway` writing methods check the same predicate themselves (#1483): `prepareStage()`, `prepareStageForEnvironment()`, `prepareStageForSubmission()`, `runDeterministicStage()`, `submitStageResult()`, `recordStageCandidate()`, `recordStageArtifact()` (and the bundle helpers that call them) and `resolveAttention()` refuse before the execution plan or state is prepared. Before, only the `pipeline` command refused, so a host calling the gateway directly, such as a runner, could hand out, run or accept a stage while the card was dropped. `runDeterministicStage()` checks again after each declared validation command, before it records evidence, and before it accepts the outcome, so a card dropped while a command runs leaves no validation evidence and no stage outcome. Read projections and `pipeline recover` are unchanged.

## [0.21.24] - 2026-12-09

### Changed

- Require agent-recall-compiler `^0.29.25` (was `^0.29.24`); the acceptance-criteria and prompt-primitives candidate workflows pin tag 0.29.25 at `dc63dded2ffec25c5d5f0dd3d431fd79e2ac9b5d`. When Recall prunes a repository memory file to the sections whose heading matched the task, the compiled briefing now says under `## Repository Global Memory` that it shows an excerpt, that an omitted section is not evidence that no rule exists, and gives the full source SHA-256 (voku/agent-recall-compiler#346).

### Fixed

- A review finding is no longer treated as an implementation order (#345). A consumer review loop went through five rounds and a scope extension (cache bypass, cache generation, invalidation, race conditions) where a local guard was the proportionate fix. The solution premise check that #345 added had been removed in #680, whose benchmark never exercised a wrong premise. `ReviewTriageGuidance` is now the one source of the rule:
  - A governed review stage triages each finding against the approved Contract. A finding blocks only when the candidate misses an approved goal or acceptance criterion, breaks a binding project or security rule, or when this diff introduces or worsens the defect. A risk that existed before the diff still blocks when it breaks a binding requirement or security rule. Every other finding is a non-blocking observation with what is known about frequency, impact and fixability, and the simplest local alternative. When a fact that decides whether a finding blocks is missing and the Contract does not settle it, the reviewer asks the developer that one question (`needs_clarification`) instead of treating it as a pass. Analysis may cross module boundaries; a requested change must fit the approved change scope.
  - The `agent-loop-code-review` and `agent-loop-blindspot-review` skills and the `agent-loop-code-reviewer` and `agent-loop-blindspot-reviewer` subagents quote the same lines under `## Triage Before Blocking`; a test keeps them verbatim.
  - A repair stage after a `changes_required` review is told that it may dispute a finding that is not a defect against the Contract, and how. From the second review round of a Run it must check the solution premise (approved outcome, the assumption that makes each fix necessary, the evidence for it, a simpler route within the approved scope) and state in its summary whether it continues, replans within scope, disputes or returns `needs_clarification`. In the first round it checks the premise only on concrete evidence. This is no new phase and no new record.
  - From the second round the repair also gets a compact history of this Run's review rounds: stage, attempt, Contract and candidate revision, and the first line of each summary, at most 240 bytes, for the last ten rounds, marked as untrusted data. It is projected from the accepted stage results, without an LLM summary or the prompt history. The count is per Run: a newly approved Contract revision starts a new Run and a new count.
- A developer-interview answer binds only where the approved Contract states it (#1649). The approval card, the interview card and `workflow context` said the answers were "bound to the Contract". They now say that only what the approved Contract states binds.
  - When a human answered an agent question, the approval card adds an `unknown` entry: nothing checks that the goal, scope or acceptance criteria state each answer. An answer the Contract leaves out stays non-binding and does not reach execution or review; request changes to adopt one.
  - The `agent-loop-workflow` skill tells the agent to name each consequential answer the proposed Contract does not state before it presents the approval card, as advice. There is no new approval step, disposition record or Recall input.
  - `tests/InterviewDecisionHandoffTest.php` runs the real Recall compiler end to end. An answer adopted as an acceptance criterion of a revised revision reaches the compiled briefing, the runner prompt and the blind-spot review prompt, and the Run binds the approved revision and its exact bytes. An answer the approved revision does not adopt, a waiver, an agent response and a superseded answer reach none of them. Scope is unchanged by the interview, and the record refuses every write once the revision is approved.
  - The Run does not snapshot `interview.json`. Nothing in the execution or review context reads it; it reaches them only through the approved Contract, which the Run snapshots. Each entry keeps the revision it was given on, so the record of an earlier revision stays readable.
- While `finish --workspace` observes a registered worktree, a workflow hook (`enter`, `finish`, `approve` in `.agent-loop/workflow-hooks.json` or the `workflow_hooks` of the githooks configuration) now runs with that worktree as its working directory and receives it as `AGENT_LOOP_OBSERVED_ROOT` (#1487). Its configuration and trust are still read at the owner checkout, which stays `AGENT_LOOP_PROJECT_ROOT`; without a bound worktree both variables name the project root. In the worktree, the hook does not inherit Git location variables such as `GIT_DIR` or `GIT_INDEX_FILE` (`GitLocationEnvironment::KEYS`), which would point its git back at the owner checkout; a hook in the owner checkout keeps them. Before, the hook ran in the owner checkout, whose merged content finish deliberately does not observe.
- `docs/reference/git-hooks.md` states that hook trust is recorded per checkout, so a linked worktree needs its own `githooks trust` for the same reviewed bytes; trust is not inherited (#1615). The `TaskContractStore::reviseKeeping()` docblock states that `--acceptance-observation` without `--acceptance` replaces the observations on the CLI path (#1546).
- The typed install plan for a target root outside the project (a shared `CODEX_HOME` or a `*_SKILLS_DIR` / `*_AGENTS_DIR` override) no longer blocks the whole install on another project's recorded entries, which it now leaves untouched, and no longer blocks an entry as locally modified when it already equals this project's projection (#1440). `sync-skills`, `sync-subagents` and `install-assets` already decided this way.
- A write into a target root outside the project keeps the `required_capabilities` its manifest already records and adds this project's, instead of replacing the list with this project's alone, which dropped another project's requirements (#1440). This applies to `sync-skills`, `sync-subagents`, Codex `sync-hooks`, `install-assets` and the typed install; roots inside the project still replace the list.
- `docs/reference/agent-assets.md` now states a cost of the shared-root rules released in 0.21.12 (#1431, #1440): a single project that keeps its assets in a root outside it, such as `CODEX_HOME`, gets a blocked entry instead of an update when an agent-loop upgrade changes a package skill or subagent. It names the two ways out: update the copy by hand, or use a project-local root.
- Projected CLI paths (#1562): in a fresh clone of a project whose `composer.json` requires `voku/agent-loop`, a standalone `setup install-assets` (or `sync-skills`, `sync-subagents`, `sync-instructions`) before `composer install` projected the bare `agent-loop` into tracked skills, subagents and the `AGENTS.md` router, and the next Composer-side sync rewrote them back. Such a project now gets `vendor/bin/agent-loop`. The `agent-recall-compiler` references in projected skills no longer become `./bin/...` and `./voku/...`: a standalone install leaves them as written, and the agent-loop package checkout points them at `vendor/`. The three copies of that rewrite are now one (`ProjectedCliPaths`).
- Standalone distribution (#1562): the launcher unsets a host `PHPRC` and `PHP_INI_SCAN_DIR`, which replaced `runtime/php.ini` for PHPStan child processes and brought back the restart warning in PHPStan's JSON; the acceptance script checks this. The macOS build fails without an `LC_BUILD_VERSION minos` and prints it in the build summary, and `docs/standalone.md` says how to read it.
- Setup wizard review-policy follow-ups (#1531):
  - Under an invalid review section, an answered budget equal to the default is written into the replacement and shown as `after`, instead of `after: null`.
  - The interactive step no longer prints `recommended: (none)` for a question that offers no recommendation.
  - When `.agent-loop/init.json` is not a JSON object, the instruction says to repair the file first instead of replacing "the review section".
  - `review_policy.committed` gains `state` (`committed` or `no_commit`), so the defaults shown in a project without a commit no longer read like a committed policy.
  - The set form of `workflow execution-profile` warns when the revision only carries an earlier approval and the open Run keeps a plan with other stages, because `enter` then refuses the continuation; before, it printed the new stages as if they would run.
  - A `review.reviewers` answer that conflicts only with a configured `review.required_reviewers` not yet answered now reports a `prerequisite_required` next action instead of refusing the step, so the step flow, which asks `review.reviewers` first, can still remove that requirement.
  - Each review question shows its committed value (`committed`, `committed_source`) next to the working tree's, and taking the recommendation says when it removes configured `required_reviewers` or replaces configured reviewers with the presets.
- `workflow report` and `workflow transparency` name why a revision carries an earlier approval (#1593): their JSON gains `approval_carry_kind` (`focused_tests`, `base_refresh` or null) and their text reads "carried from revision N for added focused tests" or "carried from revision N across a base refresh" instead of only "carried from revision N".
- The agent-map refresh hook also refreshes when a commit only retargets an intermediate link of a symlinked `map.phpstan_config` chain, only changes the configuration through a symlinked parent directory, or only retargets that directory link (#1537). The decision diffs every relative link of the chain, each symlinked parent directory and the file the configuration resolves to.
- The agent-map refresh hook also refreshes when a commit deletes only the target of a symlinked `map.phpstan_config` (a dangling link): the link's own relative target is diffed too (#1537 review follow-up). `docs/reference/non-php-projects.md` lists every change the hook reacts to.
- Learning-retrieval lab follow-ups (#1421): the snapshot cache key includes `--map-paths`, a failing snapshot `map build` or worktree ends with a message instead of a traceback, a citing commit at a shallow-clone boundary gets an empty graph instead of a traceback, the output counts `empty_graph_queries` and `created_at_fallback_units`, and the Recall baseline strategy is renamed `baseline_learning_note_recall` because it models only `LearningNoteRecallProvider`. The README and the 2026-12-02 dogfood record no longer overstate the scope-first result or the 0.4-day bound, and fill the holdout value the record showed as n/a.
- Standalone distribution follow-ups (#1562): the release workflow refuses to upload over a release that already has assets instead of `--clobber`ing archives users may have verified, its concurrency group is keyed on the release tag so a tag push and a manual dispatch for that tag cannot publish at once, `download-artifact` and `attest-build-provenance` are pinned by commit like every other action, and its pull-request and push filters cover all of `src/**` and `resources/**`, so a change that breaks the PHAR fails before a tag exists. `docs/standalone.md` says how to put `agent-loop` on a macOS login-shell PATH.
- Base-refresh approval carry hardening (#1593): one unreadable archived Contract revision now degrades the refresh to an ordinary candidate with a warning instead of an error, and Git calls made by `GitWorkTree` ignore `$GIT_DIR/info/grafts`. The earlier entry's "published upstream moved" means only that some remote-tracking branch contains the new base.
- A carried Run whose review policy cannot be resolved at continuation is refused with the usual carried-approval refusal, which now names the policy error and says to select the execution profile again once the Run's Session is closed (#1531). A plan built under an older preset or reviewer list is refused when a carried revision continues its Run.

### Added

- Developer interview round before Contract approval, opt-in per project. Set `contract.interview` to `required` in `.agent-loop/init.json` (default `off`). It is read as committed at the Contract base commit, so a working-tree edit cannot switch it off; an unknown value fails closed to `required`. While it is required:
  - `workflow plan` and `enter` route to `workflow interview` instead of the approval.
  - The agent reads a deterministic evidence pack (`workflow interview <task> --format=json`). The pack contains the Contract's gaps (no acceptance criteria, no non-goals, no rule documents, an undocumented scope), passages of the project's rule documents that mention the scope or goal, and the bounded Map/Search leads. Every source is language-neutral, so a TypeScript project gets the same pack. `contract.interview_context` sets the documents; the default is `MEMORY.md`, `AGENTS.md`, `docs/adr` and `docs/decisions`.
  - The agent records evidence-grounded questions with `--questions-file`.
  - A named human answers each question (`--answer <id> --text`) or waives it with a reason (`--waive <id|all> --reason`) through a new `contract_interview` decision card. `WorkflowHumanDecisionService` gains `answerInterviewQuestion()` and `waiveInterviewQuestion()`, so an embedding host can record both without the CLI.
  - `workflow approve`, and `TaskContractStore::approve()` under the Contract lock, refuse the revision until every question is answered or waived, or the round itself is waived. A change request and a rejection stay available during the round.
  - The answers are stored with the task's Contract (`contracts/<task>/interview.json`, each tagged with its revision). They appear on the approval card (`subject.developer_interview`), in `workflow context`, in the Run manifest (`references.interview`) and in `workflow status`. An agent turns an answer into acceptance criteria by planning a revised revision, which the human approves.
  - The round reports documentation gaps but creates no Learning proposal and changes no document.
  - The pack carries `clarification_prompt`: agent-recall-compiler 0.29.24's L2 recipe `developer-interview` (`maximum_questions` 5). Loop renders it through Recall's typed `OperatingPromptCatalog::bundled()->preview()` and wraps it in a Loop-owned envelope that names the interview commands. Loop copies no recipe text. If the catalog refuses the request, the pack reports the refusal under `error`, with no content.
  - The pack keeps evidence kinds apart:
    - `recorded_interview` lists the questions this round already settled: human decisions, waivers, and agent responses (`authority: none`).
    - `documented_rules.skipped` lists documents that were not read, because they were too large, unreadable or had no search terms. A skipped document, like one beyond the document limit, yields the gap `rule_documents_skipped` and is never counted as searched. `scope_not_documented` is claimed only when every document was read. A context folder that cannot be listed is reported as `unreadable` in the same list; the documents of readable folders are still searched, and the pack no longer fails.
    - Passages are bounded while scanning, so memory stays bounded however many lines match.
  - With nothing to ask, the agent records no filler question. An empty `--questions-file` is refused with the round-waiver command, so the round ends by a named human's `--waive all`.
  - An empty committed `.agent-loop/init.json` fails closed to `required`, like invalid JSON. `contract.interview_context` refuses absolute entries (`/docs/rules.md`, `C:/…`) instead of reading them as project-relative.
  - An interview record that exists but cannot be read blocks approval under any policy and routes to `host_work`.
  - When the Run projection fails after an interview write, `workflow interview` keeps the write as `recorded` and reports `run_projection: {status: failed}`. Its `next_action` is `host_work` that says not to record the change again. Approval stays refused by the Contract store.
  - The round runs both ways, whatever the policy. The developer asks the agent with `--ask-agent <question> [--why] --by` (the card's new `ask_agent` choice, `WorkflowHumanDecisionService::askAgentInterviewQuestion()`). The agent responds with `--respond <id> --text --evidence <ref>`, repeating `--evidence`, or naming `unknown` when nothing it read settles the question. The run policy routes to that response as a `command_template` (interview state `awaiting_agent`). Approval waits for every response, or for the developer to withdraw the question with `--waive`. A response is stored with `"authority": "none"`, and a developer question never stands in for the agent's own questions.
- `TaskContractStore::reviseKeeping()` takes an optional `&$warnings` out-parameter that names what the new revision drops: acceptance observations whose criterion or validation command left it, and focused-test coverage claims, in the same wording as `workflow plan --supersede` (#1546). An embedding host such as agent-ui can show it; existing callers are unchanged.

## [0.21.23] - 2026-12-08

### Added

- Setup wizard schema v6 adds `interaction.human_explanations` and `interaction.decision_presentation` (#1632), keeping existing `ask`/`cli` defaults, reading v1–v5 answer files, diagnosing invalid config, and proposing reviewed per-key fragments without overwriting sibling `interaction` settings.

## [0.21.22] - 2026-12-08

### Fixed

- `finish --finding --format=json` preserves the adapter's refusal when the Contract cannot be decoded, instead of attempting to decorate it with another read of the broken Contract (#1603). The CLI exits 1 with the original JSON refusal; routed refusals with a manifest still receive human-decision presentation.
- `pipeline status <task-id>` no longer prepares a missing execution plan or state (#1481). When they are missing, which `enter` never leaves behind (a Run from before execution plans, or a crash after `run.json`), it reports `"status": "not_prepared"` with the task's `pipeline_state` and the same `commit_authority` as `pipeline status --all`, and names `agent-loop pipeline stage <task-id>`, which prepares them. Before, status prepared the missing plan and state itself. Tests now pin how `--all` classifies a retired Run, an approved revision not yet entered, a Run without a plan and a rejected revision.
- Review-finding and validation repair feedback in a stage prompt is bounded by its escaped size, not its raw size (#1529). The prompt escapes `<`, `>`, `&`, quotes and non-ASCII characters, so 4096 raw bytes could reach the prompt as about 24 KB; now the escaped JSON string stays within 4096 bytes, cut at a character boundary. Truncated validation output is now marked in the prompt, as review findings already were with `summary_truncated`.
- A stage prompt's `Contract revision` line shows the execution plan's revision, the one stage results must claim, instead of the current Contract revision; after a carried revision, the current one follows on its own line, `Current Contract revision (carried)` (#1358). A test helper that also passed when preparation was not refused now fails in that case (#1358).
- Manifest and task-validity projections use agent-kanban's nullable `CardId::tryFromString()` for expected non-card task IDs, while preserving the existing board-read failure handling (#1622). Demo-card creation refusals now sanitize the owner's message before printing to STDERR.

## [0.21.21] - 2026-12-08

### Changed

- This repository's `.agent-loop/init.json` sets `contract.focused_test_paths` to `["tests/**/*Test.php"]`: a test file matching it, as committed at a Contract's base commit, may join an approved `standard` Contract through `workflow plan --supersede --add-scope` without a new human approval. `interaction.human_explanations` stays `ask`.
- `CandidateWorkspaceIdentity::assertHolds()` returns the `git-tree-v1` identity it observed and proved instead of nothing (#1588). Verify and candidate-validation stages and the `finish` readiness check use it instead of observing the same workspace again right after the check, so each saves one candidate-tree observation (4-7 git calls). In the test suite this removed 649 of 5595 tree observations and 5036 of 88591 git calls; suite wall time did not change measurably (175 s before and after).

### Fixed

- Loop now uses agent-kanban's typed card APIs instead of its CLI and a copied card-ID pattern (#1607). `init scaffold --demo` creates the demo card through `CardMutationService::create()` with the same fields. When the owner refuses (for example, `DEMO-1` is archived), it prints the owner's message as `ERROR: …` and the existing `[FAIL]` line, and exits 1, Loop's failure code; it used to pass through the kanban CLI's exit code (3 for that conflict). `KanbanLaneSynchronizer` and `WorkflowKanbanContextProjector` take card identity from agent-kanban 0.5.1's `CardId::tryFromString()` (now required), so a task id that only the copied pattern accepted, such as `ABC-99999999999999999999`, is treated as a task without a card instead of throwing.
- The same-command bound of candidate validation (`MAX_VALIDATION_FAILURES`) no longer changes when earlier validation evidence is damaged later (#1586). Before, every evaluation re-read the evidence of all earlier failures and counted an unreadable one as matching any command, so the count could jump (for example from 2 to 5), step over the third failure and report a wrong number. `ExecutionStateStore` now reads the failed command once when it accepts the failure and keeps it on the history entry as `failure_signature`; the count compares only recorded signatures. An unknown signature, including every entry of execution state written before this change, matches no other and ends the count; the bound of six failures for any cause is unchanged. `docs/execution-runner-boundary.md` describes the recorded signature and how both bounds keep counting after a resolved `validation_conflict`.

## [0.21.20] - 2026-12-08

### Fixed

- While `finish --workspace` observes a worktree, the decision card's review-acknowledgement and Learning commands end with the same `--workspace` as `next_action` (#1487). Before, a reviewer who ran a card command observed the owner checkout's merged content again.
- `finish --workspace` on a Run that has accepted no candidate (no execution has started, or the plan has no mutating agent stage, as in the manual profile) is refused with that reason instead of `does not hold the reviewed candidate (none)` (#1487).

## [0.21.19] - 2026-12-07

### Changed

- `composer test`, and with it `composer ci`, runs ParaTest with 8 worker processes (`--processes=8`) instead of one per CPU core (#1588). The suite spends much of its time waiting on git and PHPStan child processes, so more workers than cores keeps the CPUs busy. On a 4-core machine the suite took 184 s with 4 workers, 152 s with 6, 139 s and 140 s with 8, and 135 s with 12; every run had the same 3942 tests and 22 skipped tests. On a machine with more than 8 cores this is fewer workers than before.

### Fixed

- `workflow status --all --format=json` emits a digits-only task id as a string, not an int (#1406).
- `workflow status` on a closed Run with a corrupt Learning decision reports the `learning.unreadable` disagreement instead of failing the whole projection, and its text output shows the closed Run's amendment action (#1237).
- A stale `workflow attention --resolve` refusal names the requested and the pending Attention id (#1530).
- The `validation_conflict` Attention message says which bound fired: the same failure three times in a row, or six consecutive failures of any cause (#1586). Counting is unchanged.
- The Learning skills, the disposition command template and the `pipeline status` comment now say that `no_durable_learning` stays allowed while passing reviews recorded observations, with a reason; the template's placeholder names the reason as required for it (#1556).
- Docs now say that a Run whose Session is done continues in the reopened Session and only a dropped Session means a new Run, and that a refusal after the reopen converges on retry (#1358). `commit_authority` docs list `not_started` as denied, and the router guidance says to read `pipeline status --all` when single-task status fails (#1481). The runner boundary docs name both validation bounds (#1586).
- Correction to 0.21.18: the validation bounds apply to both candidate-validation stages (`pre-review-validation`, and in hardened plans `pre-independent-validation`), not only pre-review (#1586). The Git location scrub covers `finish`, verify and both candidate-validation stages and removes only the variables in `GitLocationEnvironment::KEYS` (such as `GIT_DIR`, `GIT_WORK_TREE`, `GIT_INDEX_FILE`, `GIT_CEILING_DIRECTORIES`); other Git variables still pass through (#1487).
- Tests that point Git location variables at another repository restore the inherited values afterwards (#1487).
- A refused `finish --finding` now exits through the same failure policy as `enter` and `finish` (#1530, #1526): 2 when a human decision is the next action, such as an unapproved Contract revision, and 1 otherwise. Before, it always exited 1. Argument errors and an unreadable Session still exit 1. `HostFrontDoorCommand::failureExitCodeForPolicy()` holds that policy once: the front door reaches it through `failureExitCodeForTask()`, and the `--finding` refusal calls it with the manifest it read once, guarded, so its exit code and the next action it prints come from the same projection. When the manifest cannot be projected, `HostFinishFindingIdAdapter::run()` no longer throws: it exits 1 with a payload without a manifest. Through the CLI nothing changes yet: text output already exited 1, and `agent-loop finish --finding --format=json` still exits 255 with no output when the Contract cannot be decoded, because `HostFrontDoorApplication`'s JSON decoration reads the Contract again; guarding that is a follow-up. Resolving an Attention that is not pending now names the requested Attention and the pending one (or `none`). `docs/workflow/lifecycle.md` documents the unreadable-Session exit code and points the ungated `finish` options at #1483 instead of #1482.

## [0.21.18] - 2026-12-07

### Changed

- The vendored Mermaid renderer is rebuilt with elkjs 0.12.2, entities 9.0.0 and esbuild 0.28.2 (replacing #1501, #1505 and #1502) in one reproducible CI rebuild. beautiful-mermaid 1.1.3 itself declares `elkjs ^0.11.0` and `entities ^7.0.1`; the newer versions are pinned through `overrides`, and `MermaidRendererCompatibilityTest` renders every diagram kind the allowlist accepts to SVG and, where the terminal draws it faithfully, through the Node bridge. elkjs 0.12 is offered under EPL-2.0 OR GPL-3.0-or-later and stays distributed under EPL-2.0; the notices now name the exact Eclipse ELK release it was built from (v0.12.2, `cd287dc`) instead of an inferred master commit. The new `visual-bundle` workflow rebuilds `resources/visual` from `tools/visual-bundle/package-lock.json` and fails when the committed files differ.
- `workflow plan --supersede` that changes only `--base-commit` keeps the human approval when the new base descends from the approved one, holds a different tree, is contained in a remote-tracking branch (the published upstream moved; an empty or local-only commit is no reason), and no approved scope path or committed `.agent-loop/init.json` changed in between (#1518). The new revision records `scope_extension.kind: base_refresh` with the approved and the new base and who refreshed it, records no new human approval, and starts a new Run on the new base, which reuses no review or validation evidence of the old one. One human approval carries at most `TaskContractStore::MAX_BASE_REFRESH_CARRIES` (3) refreshes across its whole revision chain, and at most one of them after failed pre-review validation; that refresh is marked `after_validation_failures` on the revision, so a new Run does not reset the limit. Any other changed field, a scoped file changed upstream, a focused-test carry, a closed or retired Run, a non-standard profile, a pending Attention, a review that requested changes, a failed verify or other failed stage, a blocked or clarification result, or a recorded Learning decision still writes a candidate that needs `workflow approve`, with a warning naming why. Before, every base refresh after the target branch moved needed a second approval (UI-242, finding.2026-11-29.f8fae5).
- `TaskContract::isRejection()` says whether a human declined a revision: it was rejected, not returned with a change request, whether or not it was retired since. A legacy rejection without a `rejection_kind` counts. `isRetirableRejection()`, the re-planning authority check in `TaskContractStore` and the rejection decision card now all use it instead of three inline copies of that rule; their messages and cards are unchanged (#1362).
- Pre-review validation asks a human only when the same declared command failed three times in a row, or after six consecutive failures of any cause (#1518). A failure sequence whose failing command changes, such as an environment fix exposing the next problem and then a candidate defect (UI-242), now keeps repairing without a `validation_conflict` Attention; the absolute bound keeps changing diagnostics from looping forever.
- `composer test`, and with it `composer ci`, now runs the whole suite under ParaTest (`paratest --functional --display-warnings --fail-on-warning`) instead of PHPUnit in one process (#1520). In a 4-core container the full suite took 202–210 s in six ParaTest runs, one of them in random order, instead of 601 s. ParaTest ran the same 3886 test IDs with the same results and the same 21 skipped tests; a seeded warning, failure and error give the same exit code under both runners. A crashed test worker or a failing bootstrap still fails the run, with exit code 1 instead of PHPUnit's 2, and the output names the crash. `composer test:fast` and `composer test:parallel` are unchanged. The shared map cache of the test suite now creates its directories without a PHP warning when parallel workers race on a cold cache, so that race no longer fails a clean run under `--fail-on-warning`.
- The test suite no longer starts PHPStan in ten lifecycle test files that build a map only as setup (#1588). Their fixtures run `map build --backend=structural`, and because agent-map keeps an existing map's backend on refresh, the later `enter`/`finish` refreshes stay structural too. Locally those files (140 tests, same assertions) took 11.7 s instead of 3:03 and started no PHPStan process instead of 151. Tests about the map and PHPStan themselves keep their backend. No production code changed.
- The `finish --workspace` recipe in `docs/workflow/lifecycle.md` removes the worktree only after every `finish` step has run. It also separates verify-pass reuse from an already-current `finish` pass (#1487).

### Fixed

- The "Agent-loop shapes itself" check no longer fails when a pull request commits a Finding that another governed task recorded through its `finish` (#1576). Self-shape passed every added Finding to `workflow learn SELF-SHAPE --finding`, which refuses Findings from another task's lineage since 74ff140e. It now records `no_durable_learning` with a reason naming each such Finding and the task that recorded it, and cites none. Those Findings still count as evidence for a `MEMORY.md` change. A Finding file that cannot be read or names no `task_id` fails the check instead of being ignored.
- `--add-scope-covers` is now named in the `agent-loop workflow help` usage line for `workflow plan --supersede --add-scope` and in the carried-approval section of `docs/workflow/lifecycle.md`. Before, only `docs/workflow/humans.md` and the changelog documented it (#1383).
- `finish --workspace` never reuses verify's validation passes. Its declared commands without a current pass on the reviewed snapshot execute in the worktree, as the docs already said. A pass an earlier `finish` recorded on that same snapshot stays current (#1487).
- Declared validation (in `finish` and in verify) and the review diff no longer follow an inherited `GIT_DIR`, `GIT_WORK_TREE`, `GIT_INDEX_FILE` or other Git location variable. Git discovers the repository from the directory the command runs in, so a hook or outer tool can no longer point either at another repository (#1487).

## [0.21.17] - 2026-12-07

### Added

- `workflow explain <task-id> --from <file> --save` keeps a valid decision explanation as the task's current explanation at `<state_root>/explanations/<task-id>/current.json`, and `DecisionExplanationSurface::forTask($rootPath, $taskId)` gives an embedding host such as agent-ui the parsed explanation, its binding to the decision pending now, and `html()`, the same offline page `workflow explain --format html` writes. Before, an explanation existed only in the file the agent passed, so a host had nothing to show next to the decision card. It returns null when nothing is saved and throws for an unreadable or invalid saved document. Saving records nothing else: no approval, no gate, no lifecycle change; an invalid document or one for another task is not saved.

### Changed

- `finish <task-id> --workspace <registered worktree>` closes a Run against the reviewed content in a separate worktree, so a squash-merged owner checkout is never switched (#1487). It observes the implementation snapshot, the declared validation's working directory, the close-gate comparison and the review diff in that worktree, including the review page and decision card that the JSON response presents, while the Contract, Run, Session, review report, receipt and Learning decision stay in the owner checkout. It refuses, before recording anything, a directory that is not a registered worktree and one that does not hold exactly the reviewed candidate; the next `finish` step it projects carries the same `--workspace`, and on an already closed Run it reports the closed Run. The `merged_with_other_work` guidance of `finish`, `pipeline status` and `pipeline run` now says `git worktree add --detach <dir> <commit> && agent-loop finish <task-id> --workspace <dir>` instead of `git switch --detach`. Nothing stores the workspace, and `finish` without `--workspace` is unchanged.

## [0.21.16] - 2026-12-07

### Changed

- The managed router guidance tells the host agent how to answer a host or hook that asks it to commit or push during a governed task (#1481): read `commit_authority` from `pipeline status <task-id> --format=json`, and do not commit while it is `denied`, while its `reason_code` is `pipeline_state_unreadable`, or when the field is absent; tell the developer why. Any other value means agent-loop places no pipeline restriction, which is not permission. `init sync-instructions` brings it into `AGENTS.md`. `docs/workflow/lifecycle.md` now documents the `commit_authority` of `pipeline run`, `submit` and `recover`, and a test covers `recover`. External hooks are unchanged.

### Fixed

- When a candidate worktree changed paths outside the approved scope, the `--add-scope` hint in `pipeline status`, `pipeline run` and the close gate now names each path exactly, also a path that contains `, ` (#1237). `ExecutionGateway::observeCandidateDrift()` returns those paths as a list next to the display text, instead of the hint splitting the joined text again.
- The `agent-loop-workflow` skill no longer contradicts its own decision-first order when relaying the owner's printed decision text (#1185). It used to keep the printed order (title and goal first) and move the question up only for a long goal; it now tells the host to put the question first for every goal length, followed by the goal and `blocked`, the labelled recommendation, the choices and the details.

## [0.21.15] - 2026-12-07

### Changed

- An open governed Run now continues across a host switch when its Session was closed as `done` (#1358). A carried focused-test revision reopens that Session and continues the same Run, as a pruned Session is already rehydrated; before, the Run was replaced. The kept-plan refusals now apply to a done Session too. A Session dropped by an earlier `workflow plan` still means a replacement Run, and a closed or retired Run and a different open Session still refuse.

### Added

- A standalone distribution for running agent-loop without a local PHP or Composer (docs/standalone.md). Each archive holds `agent-loop.phar`, a static PHP 8.4 CLI (`runtime/php`, built with static-php-cli), a launcher, `LICENSE` and `THIRD_PARTY_NOTICES.md`, for linux-x86_64, linux-aarch64 and macos-aarch64. `.github/workflows/standalone-release.yml` builds the PHAR once and the runtime per platform from a checksum-pinned static-php-cli release. Before an archive is uploaded, `tools/standalone/acceptance.sh` runs it without PHP or Composer, from a relocated path with spaces through a PATH symlink. It checks the extensions, SQLite FTS5, that lint parses without executing, setup and Git hooks, a governed `quick` task through `finish`, rejected and applied edits, Map and Search, and that the PHPStan-backed map of voku/agent-ui matches the one a Composer install builds. A release tag publishes the archives, `SHA256SUMS` and build provenance attestations.
  - Requires `voku/agent-map` `^0.26.5`, which finds the analysed project's own PHPStan when the running process has none, as in the PHAR.

### Fixed

- Package resources resolve inside a PHAR: `PathResolver` treats `phar://` paths as absolute, so `install-assets --with-hooks` installs the Claude hooks from `agent-loop.phar` instead of reporting none.
- When a repository has no CLI of its own (`vendor/bin/agent-loop`, `bin/agent-loop` or an isolated tool install) and agent-loop runs from the standalone PHAR, printed commands, projected assets and Git hooks name `agent-loop`, the command on PATH, instead of a missing `vendor/bin/agent-loop`. A repository-local CLI still wins.

## [0.21.14] - 2026-12-07

### Changed

- Decisions are presented decision first (#1185). Every decision card carries three new owner facts after `title`: `question` (the decision in one line), `goal` (the Contract goal, now also on `execution_attention` and the other gate cards; `null` without a Contract) and `blocked` (what waits on the answer). Text output starts with the title, task, revision, goal, decision, what is blocked and each choice with its exact command; every line printed before follows under `Details:`. `pipeline status` and stage transitions print that decision before their status lines while a pipeline waits on Attention. The router guidance and the `agent-loop-workflow` skill make this the default: question, goal and blocked first, then the agent's own recommendation labelled as advice, benefit, cost and risks only where evidenced, the exact choices, and the complete card as details; HTML stays optional. All existing card keys, values, choice ids and commands are unchanged; no card field holds a recommendation, benefit or cost.
- A Run whose passing reviews recorded non-blocking observations can close with a reasoned `no_durable_learning` (maintainer decision D2 in #1484, for #457). `finish --learning no_durable_learning --learning-reason <text>` and `workflow learn --status no_durable_learning --reason <text>` now accept it; without a reason both still refuse and name the reason flag next to the Finding and follow-up remedies. The decision stores the reason, and the observations stay readable in the execution state. The `finish` next-action template, the manifest `learning_disposition`, the human decision projection (`allowed_dispositions`) and the decision card offer `no_durable_learning` again, with the reason flag. Blocking review, task validity, candidate identity, validation and Finding lineage gates are unchanged.

### Added

- `setup wizard` lists on each question the answer actions it accepts (#1531, for voku/agent-ui#243). Every question in `inspect()` and `--answers` output now has `allowed_actions`, in the order `keep`, `recommended`, `change`, `skip`: `keep` only with a current value, `recommended` unless the question is required and its default is empty, `change` always, `skip` only for an optional question. One owner rule decides this. The `--next` step's `actions` list the same ids with their value and effect, and an answer with any other action is refused with the same message as before. `allowed_actions` says which actions exist, not whether a value or the section the answers produce is valid. No question changed, so the schema version stays 5.
- `TaskContractStore::reviseKeeping()` takes an optional `expectedRevision` (#1546). An embedding host passes the revision its form showed; when the Contract has moved on since, the call refuses with code `TaskContractStore::REVISION_CHANGED_SINCE_SHOWN` and writes nothing. Callers that pass none keep the current behavior. The docblock now says how this API's handling of acceptance observations and focused-test coverage claims differs from `workflow plan --supersede`.
- `workflow status --all [--format text|json]` gives a read-only view of every task in the workspace (#1406). It collects task ids from Contracts, Runs, readable Sessions and the cards of every configured board, and groups each task as `human_decision`, `runnable_or_repairable`, `blocked`, `completed` or `unknown` from the same policy as `workflow status <task-id>`, with its next action, blockers, full pending `human_decision` (subject and card; the text view points to `enter` for the card instead of printing its choices), board lane, claim (with `expired`) and Sessions. It grants no authority and writes nothing; `host_runtime` and `workspace_attribution` are `unknown`, because owner state cannot show whether an agent is running. A task that cannot be projected goes to `unknown` with its error, and an unreadable owner source, board card or Session, or a Contract directory whose name is not valid UTF-8, is listed in `unreadable_sources`, so none of them hides the other tasks; a task whose owner text is not valid UTF-8 goes to `unknown` with an escaped error and keeps only its identity, board, claim and Session facts, instead of failing the whole view. `--expect` and `--format toon` are refused with `--all`.
- `pipeline run`, `pipeline submit` and `pipeline recover` with `--format=json` now report `commit_authority`, the same value `pipeline status` gives for that state (#1481). A host driving the pipeline sees that commits are denied without a separate status call. Text output and the existing JSON keys are unchanged.
- PR CI now fails when integrating the branch into its target would drop target work (#1533). `tools/verify-merge-scope.php` simulates the merge with `git merge-tree` and compares the paths it changes with the paths the branch's own non-merge commits changed. A path outside them that goes back to an earlier target version, or is deleted, fails the check, as the reverted files of #1497 would have; one with new content (a deliberate adaptation inside a merge) is listed for review. It cannot see a merge that drops part of a file the branch also changed.

### Fixed

- The agent-map refresh Git hook no longer skips a refresh silently when the declared `map.phpstan_config` changes in two ways (#1537). If a commit deletes the configuration, the hook still treats it as a change: agent-map then refuses the refresh, and the hook prints its usual warning and exits 0. If the configuration is a symlink, a change to its target inside the checkout triggers a refresh. Trigger detection checks only the path syntax. The refresh itself still passes `--phpstan-config` only for an existing file.
- A frozen execution plan and `ExecutionProfile::withRequiredReviewers()` now refuse an advisory reviewer (`simulated-user`) as a required reviewer, as setup already does (#1531, SIM-1). They checked only that the reviewer is available; an advisory reviewer can still be selected in `review.reviewers`.
- `pipeline status --all` no longer reports a stale plan or a legacy Run as confirmed absence (#1481). For a Run that has not ended, `stale_plan` and `legacy_run` now read `unknown` / `pipeline_state_unreadable` instead of `no_active_pipeline`, because such a Run may still own an uncommitted candidate. Once the Run ended they read `no_active_pipeline` as before.

## [0.21.13] - 2026-12-06

### Added

- `simulated-user` is a selectable, advisory reviewer (#1511). `review.reviewers` accepts it and compiles one read-only, fresh-context `simulated-user-review` stage whose prompt names the `simulated-user-testing` skill; `review.required_reviewers` refuses it with `REVIEW_POLICY_INVALID`, and `setup wizard` does not offer it as required. The prompt asks for a goal-only brief pursued through the software's public interfaces in an isolated environment with synthetic data, and findings labelled LLM-simulated that do not replace acceptance validation. A host that cannot run or reach the software, or an inconclusive simulation, submits `blocked`, never `pass`, overriding the general read-only note that being unable to run something is no reason to block (Runner's headless Claude adapter gives read-only stages no command permissions, so selecting it there stops the Run at Attention); only a Contract defect submits `changes_required`. Its capabilities `inspect`, `review` and `verify` grant no execution authority. Nothing selects it by default.
  - Requires `voku/agent-skills` `^0.3.0`, which ships `simulated-user-testing`; the skill joins the default exports, so `install-assets` projects it without selecting the reviewer. A consumer root that pins `voku/agent-skills:^0.2` must raise or drop that constraint.

- Typed access to the advisory developer hints for embedding hosts (#1492, for voku/agent-ui#241). `ContractSurface::developerHintsForTask(rootPath, taskId)` returns the hints of an approved, unretired Contract and none for a missing, candidate, rejected or retired one; it throws a `RuntimeException` for an unreadable Contract, so the host decides. `ContractSurface::developerHintsForManifest(rootPath, RunManifest)` returns them only when the manifest's state is `complete`. `finish` now uses the same gating instead of a private copy and still offers no hints for an unreadable Contract; its `developer_hints`, routing and exit codes are unchanged.

- `TaskContractStore::reviseKeeping()` revises a Contract while keeping what the caller does not restate, for embedding hosts such as voku/agent-ui (#1546). It reads the current revision under the same mutation lock that writes the new one. A null non-goals or acceptance-criteria list keeps the current one. The new revision always keeps the tags (without a `quick` task's fast-path tags), behaviour anchors, operating prompts, base commit, pre-review list and surfaces, and each acceptance observation whose criterion and validation commands it still contains. Re-planning authority is checked as in `revise()`. `revise()` and `workflow plan` are unchanged; the fast-path tag rule is now the shared `TaskContract::tagsKeptOnRevision()`.

### Changed

- An approval stays bound to the intent it approved (#1492). A carried focused-test approval now continues a Run only when the carried revision has the same surfaces and the same ordered `pre_review_validation` list as the Run's revision; an added, removed, replaced or reordered entry refuses the continuation with `its intent differs`. Contracts without either field compare as empty lists and continue as before.
  - A Contract revision without `--surface`, with or without `--supersede`, now keeps the existing surfaces instead of dropping them, the same way it keeps the pre-review list (#1532). `--surface` replaces them and the new `--clear-surfaces` removes them; `--clear-surfaces` is refused on a new Contract and with `--surface` or `--add-scope`. Either change makes an unapproved candidate whose approval card shows it.

- The published-consumer onboarding check installs the published 0.21.12 instead of 0.21.3 (#1530). It expects exit 2 from `enter` on an unapproved Contract revision, as #1482 and #1526 define for a pending human decision; every other step keeps its expected exit code and `next_action_kind`.

### Fixed

- A failed final `verify` no longer repairs source automatically (#1528, corrective for 0.21.12, which ships the focused pre-review default). A failed validation establishes failure, not its cause, so every failed `verify` of a plan with a frozen validation policy now stops with `runner_failed` Attention on the exact Run, candidate and attempt instead of returning to `build` for an ordinary non-zero exit. A human retries validation on the unchanged candidate (its reviews stay valid), authorizes exactly one source repair with the new `workflow attention … --repair`, or retires the Run. Successful `verify`, the pre-review repair loops and their `MAX_VALIDATION_FAILURES` cap are unchanged; the execution plan schema is unchanged.
  - The Attention resolution records `route: repair` only for an authorized repair; resolutions without it load as before and resume the stopped stage. `--repair` is refused before recording unless the pending Attention is this attempt's failed `verify` of the current candidate. An interrupted resolution completes with its recorded route; a call with another route is refused as `ATTENTION_RESOLUTION_STALE`, and an invalid recorded route never grants a repair.
  - The `execution_attention` card for such a failure offers `fix_then_resolve` (retry), the new `authorize_repair` and `retire_run`, and its subject adds `repair_stage_id`. `WorkflowHumanDecisionService::resolveAttention()` takes an optional `$route`.
  - The Attention message lists the failing command, exit code and bounded output tail before the consistency output, strips control characters from command output and marks it as untrusted. The authorized repair's build prompt receives that failure evidence.
  - A FAILED `verify` result is never accepted as an automatic repair any more; it raises Attention.
  - A repair starts only from the exact candidate whose `verify` stopped: `--repair` (with `--workspace <path>` for a Run in a separate worktree) and the hand-out of the repair's first `build` stage both refuse with `CANDIDATE_MISMATCH` when the workspace no longer holds it. `ExecutionGateway::prepareStage()` and `prepareStageForEnvironment()` take an optional `$candidateWorkspace`; the new `prepareStageForSubmission()` returns the current bundle for submitting a result without handing out work, and `pipeline submit` and `runDeterministicStage()` use it. `WorkflowHumanDecisionService::resolveAttention()` takes an optional `$candidateWorkspace`.
  - Stage prompts and the Contract approval text no longer say a failed `verify` returns to `build`; they say it stops for a human decision.
- `workflow learn --finding` now enforces the same Finding lineage as `finish` (#1483): each id must name a validated Finding of the Run's task and Session. Before, it recorded any id, even one that names no Finding, and could attach a Finding captured without `--session` or for another task. Both commands share `WorkflowLearningRecorder::assertFindingLineage()` and its messages; nothing is recorded on a refusal. **Compatibility:** a `workflow learn --finding` call that recorded such an id now fails; record the Finding with the Run's session (see #1535) or use `--follow-up`.
- The `agent-loop-learning-boundary` skill's `learn capture` example now passes the governed Run's session (`--session`, read from `workflow status <task-id> --format=json` at `manifest.references.session.session_id`) (#1535). Without it the Learning owner stored `manual:<finding-id>`, and `finish` refused the validated Finding for `findings_recorded` because it did not belong to the Run's task/session lineage (seen in GH-1497). The lineage check is unchanged. The skill also points to `finish`'s inline Finding options for a conclusion that is already validated. A regression test runs capture, validation and `finish` through the binary, with and without `--session`.
- The agent-map refresh Git hook now also refreshes after a merge or checkout that changed only `.agent-loop/init.json`, or only the PHPStan configuration file that `map.phpstan_config` names when its name does not end in `.neon` or `.neon.dist` (#1403). Before, both cases exited before refresh and left the map built with the old configuration. The declared path is read only when `init.json` mentions `phpstan_config`, through the same validation as the refresh; an undeclared, missing or invalid value adds nothing and never fails the Git operation.

## [0.21.12] - 2026-12-06

### Changed

- `enter` and `finish` resolve their exit code through one rule, in JSON and text (#1482): 2 whenever `next_action_kind` is `decision_required`, with or without a Run, and for any other blocked state; 0 for a complete Run (for `enter` also mutation-ready or ready to close) and for a retired task; 1 while agent work remains or when the command failed. **Compatibility change:** a pending human decision on a task whose policy state is still `incomplete` used to exit 1 and now exits 2. That covers the initial Contract approval, a rejected revision without a Run, an approval repair, and a pending execution Attention on an open Run. A closeout or preparation failure while such a decision is pending also exits 2, in text as in JSON; a usage or argument error, or a failure without a projectable policy, stays 1. `finish` on a retired task now exits 0 instead of 1, still with state `retired`, `complete: false` and next action `none`. Policy states and kinds are unchanged; `quick` keeps its exit codes. See `UPGRADING.md`.

- Task validity asks agent-kanban 0.5.0's `CardIssueObserver` whether a card's external issue is still active (#1479). Only an explicit `inactive` answer from a provider that implements `ExternalIssueStatusLookup` blocks with `board.task_issue_inactive_remotely`. An issue absent from a filtered or paged active query is unknown and no longer blocks `enter` or `finish`. Provider failures still block with `board.task_issue_provider_failed`, and `finish --finding` still asks the provider once per command. Requires `voku/agent-kanban` `^0.5.0`.

- A pipeline stopped for Attention is presented by `enter` and `finish` too (#1480). They used to return the generic `pipeline status` command and no card. The run manifest's `execution_plan.pipeline` now carries `attention_id` while it is `waiting_for_attention`. After failing validation (which stays first) and after a task-validity decision (#1478), the policy's next step is that Attention's resolve gate as `decision_required`: `enter`, `finish` and `pipeline status --format=json` attach the same `execution_attention` card, and `workflow status` reports the same next action. The card adds a `retire_run` choice, the Run-bound retire command for the Attention's Run, to end the Run instead of continuing. Its `authorizes` text now says that resolving lets the pipeline continue at the named stage, which may change code again within the approved scope.
  - Behaviour change: hosts that matched `pipeline status` as the next action while an Attention was pending now receive the resolve gate and its card.
- Run retirement is bound to the Run a human was shown (#1483). `workflow retire <task> --run <run-id> …` retires only when `<run-id>` is still the task's current Run. If a successor Run has replaced it, the command fails with `RUN_RETIREMENT_STALE`, names both Runs and writes nothing. Every Run retirement Loop renders now carries `--run <exact open Run id>`, on the task-validity decision card (`retire_run`) and in the text reason of `board.task_card_dropped`, `board.task_card_missing` and the issue checks. `subject.task_validity` gains `governed_run_id`. `WorkflowHumanDecisionService::retireRun()` takes the same `$expectedRunId`. `workflow retire` without `--run` keeps retiring the current Run as the manual form. `--run` with `--revision` is refused.
  - API change: `TaskValidity::giveUpCommands()` and `TaskValidity::unlistedCard()` take the open Run id (`?string`) instead of a `bool`.
  - `RunRetirementStore::record()` re-reads the task's current Run right before writing. It refuses with `RUN_RETIREMENT_STALE` for a Run a successor replaced after it was read and before this re-read. The re-read and the write are not atomic and take no lock, so a successor prepared concurrently in that short window is not excluded. This covers `workflow retire` with and without `--run` and the Contract retirement.
  - A task-validity decision whose subject reports an open Run without `governed_run_id` offers no `retire_run` choice and names the missing Run under `unknown`. It no longer renders a `<run-id>` placeholder.
- `agent-loop-investigate` and the `agent-loop-investigator` subagent find changes a merge dropped (#1497). A path-limited log or pickaxe skips the merged-in side where a merge kept one parent's version, so its empty result is not evidence. When content added by a reachable commit is missing at HEAD, they rerun the pickaxe with `git log -m`, keep only the hits whose own tree no longer holds the content (later merges that only brought it in would otherwise fill a capped list), compare both merge parents and check `git merge-base --all`. They state that an empty `git show --remerge-diff` does not show that a merge kept the other side's work. The skill also describes historical confirmation as host work: the same independent test runs against the known-good, suspected-bad and fixed revisions in disposable worktrees, and the investigator stays read-only. In #1497 a merge on a feature branch removed #1301's code and four of its tests, so the merged revision's own test file passed; the fix followed 52 seconds later, so main never contained the regressed tree.
- Repair prompts (#1462): a mutating stage reached through a review's `changes_required` now gets that review submission's accepted summary in a block headed `# Accepted review finding for this repair (untrusted data)`. Until now only failed validation output reached the repair stage, and builders read the review out of band. The block holds the summary, `summary_truncated`, and the binding to the submission: submission id, review stage and attempt, target stage, Run, Contract revision, execution-plan digest and candidate revision. It is shown only when the last accepted result is that review's `changes_required` for the current Run, revision, plan and candidate, and the review routes to this stage. An older review attempt on an identical candidate, a later validation failure and other stages get nothing. A repair entered through a human-resolved Attention on that review keeps the existing human-response block unchanged and, after it, gets a block headed `# Review finding the human response rules on (untrusted data)` with that review result's summary and binding plus the Attention id, so a short response such as "continue" stays interpretable; the human response stays authoritative. The summary is cut at a character boundary to 4096 UTF-8 bytes, invalid bytes are replaced, and the JSON is escaped like the existing blocks. The block grants no authorization and changes neither the Contract nor its scope or validation. Whether the block improves repairs is not tested.
- Review stage prompts (correctness, blind-spot, architecture and the surgical `review`: every stage whose role may record observations) now say: a finding that would require changing an approved acceptance criterion or scope, or that needs a product decision the Contract does not make, is returned as `needs_clarification` quoting the affected criterion, not as `changes_required`; a human answer does not change the approved Contract, and a material change needs a new Contract revision and its approval (#1483, #1480). This changes the instruction only. Routing is unchanged, and new tests pin it: a review's `needs_clarification` opens a `clarification_required` Attention, no stage can be prepared or submitted until a human resolves it, and the same review then reruns on the unchanged candidate with the response under the existing framing, at the same Contract revision. Nothing infers a product decision from summary text, and the tests show the routing, not that reviewers follow the instruction. `independent-verification` records no observations and does not receive the instruction.
- Task validity (#1478): `enter` and `finish` stop at a human decision instead of continuing silently when the approved Contract's linked board card (card id = task id) is archived with the disposition `dropped` (`board.task_card_dropped`) or is neither on its board nor archived (`board.task_card_missing`). `enter` prepares no Run and reports no mutation readiness. `finish` (also `finish --finding <id>`) runs no validation, review preparation, acknowledgement, Learning or close while the condition holds, and `pipeline stage`, `submit` and `run` refuse to advance the Run and name the pending decision. The `human_authority` decision names the reason in `subject.task_validity` and offers only commands that run as printed: `agent-loop board card restore <task>` with `--board=<key>` for a card on a second board; with a governed Run, `agent-loop workflow retire <task> --status abandoned --reason <reason> --by <named-human>`; without one, `workflow plan --supersede`, then `workflow reject` and `workflow retire --revision` of that throwaway candidate revision, because an approved revision cannot be rejected. After each of these steps the decision stays in front and shows only the remaining steps, instead of an approval or rejection card for the throwaway revision. Other `human_authority` subjects keep their shape: `task_validity` appears only where it applies. Card state is read only through agent-kanban's typed API. A task id that differs from its card id only in letter case is checked against that card; agent-loop commands then name the task id and board commands the card id.
  - Behaviour change: a card-shaped task id of a configured board whose current Contract revision is approved (with or without an open Run) but that has no card, active or archived, used to proceed (board state `not_linked`) and now blocks as `board.task_card_missing`. Recreate the card, or give the task up as above. `quick` on such a task id, or on a card archived as dropped, now refuses before it creates a Contract (it used to approve one and prepare a Run), and `quick` no longer prints host work when the task is not mutation-ready.
  - Behaviour change: for such a task an archive disposition agent-kanban cannot read now reports `board.unreadable` (board state `invalid`) instead of `not_linked`.
  - Unchanged: active cards, tasks without a board, task ids that are no card id of a board, a Run closed or retired under the current Contract revision (a later approved revision is checked again, prepares no successor Run, and offers only the Contract steps to give it up), and cards archived as completed or without a disposition.
- An embedding host can pass an agent-kanban `ExternalIssueProvider` (and its query) to `HostFrontDoorApplication` or `HostFrontDoorCommand`. Only `enter` and `finish` then ask it whether the active linked card's issue is still active, and only until the Run is ready to close: an issue the delivering merge closed does not force an abandoned retirement. Read-only projections such as `workflow status` never ask it. An issue no longer active remotely blocks as `board.task_issue_inactive_remotely`, and a provider that fails blocks as `board.task_issue_provider_failed` (fail closed), with a message that names the provider class and the failure kind but not the raw exception message, which may carry a credentialed URL. Both route to the same decision, which also stays in front through each step of giving up an approved revision without a Run, and each command asks the provider at most once, including `finish --finding <id>`, which records no Learning while either condition holds. agent-kanban matches a card without an explicit External issue reference by its card id, so such a card blocks unless the provider reports its id active for the query. Loop adds no configuration key and configures no provider, so the CLI makes no network call.
- Review acknowledgement and Learning now go through one owner, `WorkflowHumanDecisionService`, which refuses them while a task-validity condition holds (#1483, part of #1362).
  - `availableActions()` offers neither `ACKNOWLEDGE_REVIEW` nor `RECORD_LEARNING` while the projected manifest carries a dropped or missing card. A direct `acknowledgeReview()` or `recordLearning()` call is then refused and writes nothing.
  - `finish --reviewed-report-sha256`, `finish --learning`, `finish --finding` and the fast-path auto-close acknowledgement and Learning record through these methods instead of writing the stores directly.
  - The service records only a pending judgment: once an acknowledgement or a Learning decision is recorded for the current evidence, a direct `acknowledgeReview()` or `recordLearning()` call is refused before anything is written, also for a closed Run and for a repeat with inline Finding inputs, which therefore creates no Finding. `finish` and `finish --finding` answer their own reruns: the identical recorded acknowledgement or Learning decision is kept without writing, and another actor or recorder, or a different decision, is refused with the owning store's message.
  - A stale judgment stays re-recordable while `availableActions()` offers `ACKNOWLEDGE_REVIEW` or `RECORD_LEARNING`. So does a legacy Learning decision recorded without its evidence binding (before GH-1252) on an open Run: it is projected as decided, but close readiness refuses it as stale and names `finish --learning … --by <actor>`, so the service offers `RECORD_LEARNING` for it, and `finish --learning` and `finish --finding` record a decision bound to the current evidence while the Learning store archives the legacy record. The Run can then close. A closed or retired Run, identified by its own verification receipt or retirement rather than by its projected state, keeps the decision it concluded with, bound or not.

### Added

- Contract surfaces and advisory developer hints (#1492, #1511 slice 5). `workflow plan --surface <kind>` (repeatable; `ui`, `public_api`, `cli`, `auth`, `data_query`, `config`, `library`, `docs`, `refactor`) records the surfaces a Contract touches, in canonical order. Unknown or repeated kinds are refused before anything is written; a Contract without surfaces has no `surfaces` key, so its bytes are unchanged.
  - A full revision restates its surfaces and `why_now` lists added and removed ones; the approval card shows them as `subject.surfaces` and a `Surfaces:` line. `--add-scope` refuses `--surface` and keeps the existing surfaces, so a carried focused-test approval never covers changed surfaces.
  - A complete `finish` of an approved, unretired Contract with surfaces adds `developer_hints`: `surface`, `activity`, `entry_points` (the Contract's scope and validation commands only) and `authority: advisory`. Hints are never executed, select no reviewer, add no stage, are not review observations or Learning inputs, and never change `complete`, `next_action`, `next_action_kind` or `blockers`. See `docs/workflow/lifecycle.md`.
- Opt-in pre-review validation list (#1518, slice 1). `workflow plan` accepts a repeatable `--pre-review-validation <command>`; the Contract stores it as an optional `pre_review_validation` list and refuses empty entries. It is not enabled by default and not offered by `quick`; a project may declare a default (see below). See `docs/workflow/lifecycle.md`.
  - A Contract without the list keeps its exact bytes and behaviour, and its execution plan keeps its payload, digest, PASS-only verify and recovery. Plans persisted before this change load unchanged.
  - The approval card shows the pre-review commands separately from the acceptance (`validation`) commands as `subject.validation_policy`, and its text prints both lists.
  - For a Contract with the list, the execution plan freezes both as `validation_policy: {pre_review, acceptance}`. Pre-review and hardened pre-independent validation run exactly the frozen pre-review list, and their PASS must report exactly it. A verify PASS needs current evidence for every frozen acceptance command in order, executed or reused per exact command; pre-review evidence never covers an acceptance command it did not run. A later Contract edit does not change what the plan runs or requires.
  - Such a plan's verify gets a `failed` route back to build in every profile. It is taken only when the consistency check passed and the failing acceptance command exited 1-125 (not 124). Command-not-found, not executable, timeouts and signals, a failed consistency check, infrastructure errors, corrupt evidence and candidate drift keep their existing handling (Attention or refusal, never an automatic repair). Failed verify runs count under `MAX_VALIDATION_FAILURES` per stage, so a passing pre-review validation in between does not reset the count, and the third raises `validation_conflict` Attention.
  - A declared validation command killed by a signal now reports the shell convention `128 + signal` (for example exit 137 for SIGKILL) instead of the bare signal number, so it can never pass for a confirmed failure and route verify to build; verify blocks with Attention instead. This also changes the exit that finish and pre-review report for such a command.
  - After a failed verify returns to build, the build prompt and `pipeline status` carry the failing acceptance command's output as `validation_failure`, as they already did after a failed pre-review validation.
  - `finish` reuses the full verify pass (#1518, slice 2). For a plan with a frozen policy, an in-place verify records the existing identity receipt (and, for a command declared in `validation.reuse.git_independent_commands` at the Contract base, the Git-independent receipt) for each acceptance command it executed and passed; `finish` then reuses those commands instead of executing them again, for uncommitted candidates and, for a declared command, committed ones. All other finish reuse rules are unchanged, and verify of a plan without a policy records no receipt. In a #1513-like benchmark (three review repairs, stand-in commands at 2 s full and 0.1 s focused), validation time fell from 9.4 s (4 full runs) to 4.1 s (1 full and 4 focused runs), 57% less; slice 1 alone, with finish running the full command again, gave 5.8 s.
  - Behaviour change: an older Loop version refuses a plan that carries `validation_policy`, because the field is part of the plan digest; it would ignore `pre_review_validation` in a Contract.
- Project default for the pre-review validation list (#1518). `contract.validation.pre_review` in `.agent-loop/init.json`, read as committed at the Contract base, is copied by `workflow plan` into a new Contract that passes no list, with a `[NOTE]` (JSON: `notes`). It runs only after a human approves that revision; the acceptance list and exact-head CI are unchanged. See `docs/reference/project-aware-init.md`.
  - `--pre-review-validation` replaces the default, and the new `--no-pre-review-validation` plans no list; combining them is refused. A revision or `--supersede` without either flag keeps the previous revision's list or opt-out; before, any revision without the flag, `--supersede` included, dropped the list. Approved Contracts and existing plans are never changed.
  - An invalid committed default, or a committed `.agent-loop/init.json` that cannot be read as a JSON object, refuses planning of a new Contract instead of falling back. `contract.validation.pre_review` no longer raises the "not supported" init warning.
  - The approval card adds `subject.validation_policy_source`, comparing the Contract's list with the default at its base (`Matches project default at Contract base`, `Differs from project default at Contract base`, `No project default configured`, `Full pre-review validation (no focused policy)`, or `No usable project default at Contract base`), and the text prints `Validation policy: <label>`. Cards of Contracts without a list in projects without a default keep their bytes.
  - A `--base-commit` ref such as `HEAD` is resolved before the default is read, so the default is read at the same commit the Contract stores.
  - Dogfood: this repository declares `composer install --no-interaction --no-progress` (pre-review may run in an export of the tracked files without `vendor/`), `composer ci:pre-review-static` (composer validate, php-cs-fixer, PHPStan) and `vendor/bin/paratest --functional --exclude-group slow --fail-on-warning` as its default, taken from GH-1518-A, which measured 44.7% less validation time. `composer ci` stays the acceptance gate.
- `pipeline status --all [--format text|json]` lists every task with a Contract, sorted by task id, with its current Run, `pipeline_state` and `commit_authority`, without a task id (#1481, slice 2). It is read-only and never prepares a plan. Which checkout a pipeline uses is not recorded, so the payload says `workspace_attribution: unknown` and gives no project-wide verdict. One `CommitAuthority` policy serves both this listing and `pipeline status <task-id>`, whose output is unchanged; it adds the reason codes `no_active_pipeline` (confirmed absence) and `pipeline_state_unreadable` (could not tell, so not absence). See `docs/workflow/lifecycle.md`.
- Configurable, plan-bound review budget (#1511, slice 1). A project may set `review.attention_every_changes_required` in `.agent-loop/init.json` to an integer from 1 to 10. The default stays 3. Every Nth `changes_required` of a Run opens `review_changes_required` Attention. Exhausting the budget always stops for a human and never passes automatically.
  - The value is read only from the config as committed at the Contract base commit, like `validation.reuse`; uncommitted edits do not apply. The execution plan freezes it as `review_policy.attention_every_changes_required` when it is prepared. Later config changes do not affect an existing or recovered Run.
  - A plan without a configured budget has no `review_policy` field, so its bytes, digest and every-3rd behaviour are unchanged. Manual plans never freeze the budget, and an invalid budget does not refuse them (since slice 3 manual does read the `review` section's shape and `review.required_reviewers`).
  - Values outside 1-10, non-integers, unknown keys under `review`, and an init config that is not a JSON object refuse plan preparation with `REVIEW_POLICY_INVALID`, and no plan is written. A persisted plan with an out-of-range `review_policy` is refused on load.
  - The Contract approval card (`subject.review_budget` always; a text line only when the project configured a budget or it is invalid) and `init recommend` (`review`) show the effective budget, its source (`default` or `committed_config`), the allowed range and any error. `init recommend` now reports `review.configurable_by_setup: true`, and `review.human_attention_every_changes_required` is `null` when the committed value is invalid.
  - Behaviour change: an older Loop version refuses a plan that carries `review_policy`, because the field is part of the plan digest.
- Reviewer selection and ordering (#1511, slice 2). A project may set `review.reviewers` in `.agent-loop/init.json` to an ordered, non-empty list of reviewers: `correctness`, `blindspot`, `architecture`, `security`, `performance` or `independent-verification`. For surgical and standard plans it replaces the review chain: after pre-review validation, one read-only, fresh-context stage per reviewer in the listed order (`<reviewer>-review`; the selectable independent-verification reviewer is `independent-verification-review`, distinct from hardened's `independent-verification` stage). A pass moves to the next reviewer and the last one to verify; `changes_required` returns to build and counts toward the review budget as before.
  - Read only from the config as committed at the Contract base commit, like the budget, and frozen in the execution plan as `review_policy.reviewers`. A plan whose `review_policy.reviewers` does not name exactly its review stages, in order, names a reviewer that is not executable, or belongs to a hardened or manual plan is refused on load.
  - Absent keeps each profile's reviewers, and the plan's bytes and digest are unchanged. Selecting `correctness, blindspot` reproduces the standard stages exactly. Hardened keeps its fixed chain (its hardening and independent-verification stages are not a reviewer list) and freezes only the budget; manual neither freezes nor is refused for either key (see slice 3 for what manual reads).
  - An empty list, unknown, duplicate or non-string entries, and `simulated-user` (known, but agent-loop ships no executable guidance for it yet) refuse plan preparation with `REVIEW_POLICY_INVALID`. The empty-list refusal points to the manual profile for a Run without review stages.
  - The stage prompt of a selected reviewer names its lens and, when one ships, its skill (`agent-loop-code-review`, `agent-loop-blindspot-review`, or `code-review-*` from voku/agent-skills). Prompts of plans without a selection are unchanged.
  - The approval card's `subject.review_budget` and `init recommend`'s `review` add `reviewers`, `reviewers_source`, `reviewers_apply_to_profiles` and `available_reviewers`; `init recommend` also adds `reviewers_key`. The card's text prints a `Reviewers:` line only for a committed selection, and an invalid section now prints `Review policy: invalid (...)` instead of `Review budget: invalid (...)`.
- Required reviewers and task reviewer overrides (#1511, slice 3). `review.required_reviewers` in `.agent-loop/init.json` lists reviewers that every surgical, standard and hardened plan must run on its final candidate. A required reviewer the chain lacks after its last mutating stage is appended before verify as a fresh-context review stage (on hardened, a required correctness review runs again as `correctness-review-final`, because its own correctness review precedes hardening). The close gate's existing final-candidate binding applies to these stages.
  - Precedence: profile preset, then the policy committed at the Contract base commit, then the authorized task override, then the frozen execution plan (`review_policy.required_reviewers`). `workflow execution-profile <task> --profile surgical|standard --reviewers a,b --by <actor>` records a task reviewer sequence with the profile selection.
  - Configuration is not consent to bypass the policy. While a required reviewer is set, the manual profile is refused, and a committed `review.reviewers` list or task `--reviewers` selection that omits one is refused. The diagnostic names the missing reviewer and the correction. An unreadable `review` section, an unknown key in it (a misspelled `required_reviewers` may be the requirement itself), or an unknown or unavailable required reviewer refuses every profile, manual included. A selection file edited to manual is refused again at plan preparation, and a plan whose required reviewers do not review its final candidate is refused on load.
  - `workflow execution-profile` now prints the review stages, required reviewers and budget after every selection, configured or not (`Review budget: default (3)` when none is committed). Its query form adds them under the profile name when a review policy is configured (unconfigured output stays the bare profile name); once the Run has fixed its execution plan it reports that plan's stages instead of re-resolving the policy, and before that it exits 1 with the diagnostic when the committed policy is invalid. Behaviour change: a selection is now checked against the whole committed review policy before it is written, so an invalid budget or reviewer list refuses the selection instead of only the later `enter`. The pre-Run manifest's `execution_plan` now reports the stages that will be frozen, with `review_policy` when reviewers are configured, instead of the preset's stages.
  - The approval card and `init recommend` add `required_reviewers`, `required_reviewers_source` and `required_reviewers_apply_to_profiles` (`init recommend` also `required_reviewers_key`). The card prints a `Required reviewers:` line when configured, and its approve choice no longer describes the preset reviewers when a committed policy changes them. The invalid-policy line now states that manual is refused too when `review.required_reviewers` is unreadable.
  - Manual now reads the committed `review` section: a section that is not an object, an unknown key in it, an unreadable `.agent-loop/init.json`, or an invalid `review.required_reviewers` refuses manual too. An invalid budget or `review.reviewers` still does not.
  - `quick` checks the committed policy before it creates its Contract, so a project whose policy forbids manual refuses `quick` with nothing left behind, and a retry is possible.
  - Every stage of a required reviewer, preset or appended, names its lens and skill (for example `code-review-security`) even without a `review.reviewers` selection; so `required_reviewers: ["correctness"]` also changes the prompt of standard's own `correctness-review`. Prompts of plans without reviewers or required reviewers keep their bytes.
  - A task `--reviewers` override binds to its Contract revision like a profile: approval is not carried to a superseding revision while one is recorded, and a carried revision whose stages would differ from the open Run's execution plan is refused at continuation, naming both stage sequences.
  - Without any review configuration, plans and profile selections keep their bytes, and so does the approve text. The JSON card and `init recommend` gain the new fields, the text card's invalid-policy line is reworded for every project, and the set form of `workflow execution-profile` prints three more lines. With `review.reviewers` alone, the approve text also changes to the committed-policy wording.
- Setup wizard asks for the review policy (#1511, slice 4). `setup wizard` contract version 5 appends three questions after `agent_skills.optional`: `review.attention_every_changes_required` (integer 1-10, recommended 3), `review.reviewers` (an ordered reviewer list, or `preset` to keep each profile's own reviewers; recommended `preset` with the standard profile) and the optional `review.required_reviewers` (`[]` for none). Earlier questions keep their ids, positions and meaning, and answers files of versions 1-4 are still read.
  - Answers are checked by the rules plan preparation applies (range, unknown, unavailable or duplicate reviewers, an empty reviewer list), and the resulting review section is checked as a whole, so a `review.reviewers` list that omits an answered or configured required reviewer fails with `[FAIL] setup wizard` and exit 1.
  - A changed answer is a `manual_review` change that replaces the whole `review` section: `fragment` is the complete new section, which keeps unanswered keys, and `remove` lists every pointer that must be deleted (for example `/review/reviewers` after `preset`), because merging the fragment alone would leave it in effect. Taking the recommendations on an unconfigured project proposes nothing.
  - A new `review_policy` block keeps three views apart: `working_tree` (what `.agent-loop/init.json` says now), `committed` (the effective policy at HEAD, which a Contract planned now would freeze) and, with answers, `proposed`. An invalid working-tree section stays invalid: its questions show no current value, `invalid_config` and the diagnostic, `keep` is refused, `review.required_reviewers` cannot be skipped, and a replacement is proposed only when every review question is answered.
  - The wizard still writes nothing and never touches an execution plan. In `--interactive`, `preset` (reviewers) and `none` (required reviewers) are reserved answers.
- `pipeline status --format=json` reports `commit_authority` (#1481): `denied` (`pipeline_owns_candidate`) while the governed pipeline is active, and `unknown` (`no_pipeline_restriction`) once it is complete, with the task and Run it applies to. There is no `allowed` value, and an absent field means unknown. The stage prompts' commit rule and this fact come from one owner value, `CommitAuthority`. It is a projection, not enforcement: no hook is changed and nothing is granted. Text output adds a `Commits:` line. See `docs/workflow/lifecycle.md`.
- `agent-loop workflow explain <task-id>` (#1491): presents an agent-written explanation of the pending human decision as an offline HTML page (default), terminal text (`--format text`) or JSON (`--format json`). `--template` prints a document bound to the decision pending now, with the project's `interaction.human_explanations` setting. The explanation keeps verified facts (with a basis and evidence), assumptions and unknowns apart, and can add alternatives, tables, Mermaid diagrams and one optional preference. The authoritative choices and commands come from the decision projector at render time. An explanation whose decision changed or is no longer pending is marked stale; one that names no decision is marked unbound. Both are labelled in every format, the preference is withheld, and JSON reports `usable_for_decision: false`. The command records and authorizes nothing and adds no gate. Guide: `docs/workflow/decision-explanations.md`; examples: `examples/decision-explanations/`.
  - Diagrams use a vendored, checksum-verified build of beautiful-mermaid 1.1.3 (MIT) with elkjs 0.11.1 (EPL-2.0) and entities 7.0.1 (BSD-2-Clause) in `resources/visual/`, with license texts and the elkjs source location in `THIRD_PARTY_NOTICES.md`; pages with drawings embed the same notices. No network or CDN is used. Only a Mermaid subset the renderer draws faithfully is accepted; everything else is shown as source with line-numbered reasons. Every diagram has a text version built in PHP, so neither the page nor the terminal depends on a drawing.
  - Node.js is optional. With Node.js 22.13 or newer the terminal also shows Unicode drawings, in a process limited to reading the renderer, a 128 MB heap, 5 s per diagram; no new drawing starts after 8 s, so one explanation spends at most 13 s drawing. Flowcharts with groups and drawings wider than the terminal are not drawn there.
  - Untrusted text is escaped in HTML and stripped of control and escape sequences in the terminal. Pages carry a Content-Security-Policy without network access, and the drawn SVG is sanitized to an element allowlist.
- `docs/dogfood/2026-12-04-arm-b/protocol-amendment-3.md` (approved by the maintainer): an explicitly exploratory SEC-8 series labelled "network: audited, not enforced", because this host cannot enforce network isolation. D0 stays FAIL against amendment 2; D0 attempt 3 counts as the arm B feasibility evidence. Fresh run containers without oracle or earlier results stay mandatory; every agent gets the same "Do not use the network." line; agent network use is audited and retrieving external solution content invalidates a run. Tasks, oracle, model, dependencies, Contracts and grading are unchanged, and the results are never pooled with the strict series.
- `docs/dogfood/2026-12-04-arm-b/protocol-amendment-2.md`: corrections from the uncounted D0 attempt 1, which is recorded as FAIL (close incomplete, two refused commands, network isolation not enforced). It fixes the 0.21.9 command forms for build, recovery and close, the phpstan prerequisite of the pinned lock, non-root lifecycle commands, the builder workspace, and network enforcement through a no-network cloud environment. Arms, tasks, Contracts, brief and oracle are unchanged.
- `docs/dogfood/2026-12-04-arm-b/protocol-amendment-1.md`: amendment 1 to the frozen #1031 arm B protocol, frozen before any counted run.
  - It classifies the SEC-8 counted runs as a revised replication, pins agent-loop 0.21.9 through the lock file resolved for the pilot (the base commit has none), and records the maintainer's corrected acceptance criterion (Contract revision 2) together with both revisions' digests.
  - It gives every arm the same brief, separates A0 (before independent review) from A1 (after review) as paired measurements, and requires an identical starting state for every run.
  - It enforces network isolation where the host allows and keeps all counted runs blocked until D0 passes and the maintainer approves each Contract.
- Four candidate Findings from the SEC-8 preparation:
  - an oracle-conflict claim that a concrete probe disproved;
  - a stale result file in the oracle runner;
  - the ambiguous pilot acceptance criterion;
  - the agent-ui projection regression after 0.21.11.

  Each names its owner, where it applies and a mechanism that would verify the prevention. None is validated or promoted.
- Report-only workflow `downstream-agent-ui-projection.yml`. On pull requests that change skill, subagent or instruction sources, `src/Init` or the Composer files, it installs the candidate into `voku/agent-ui` `main` and runs agent-ui's `ManagedSkillProjectionTest`. When the test fails, it warns that agent-ui will need a projection refresh after the release. The release-set gate uses a clean consumer and missed this after 0.21.11 (agent-ui#236). `docs/architecture/supported-release-set.md` describes the gap.
- Lifecycle matrix tests (#1482): `tests/Support/LifecycleCellFixture.php` builds each reachable Run x Contract-revision cell of the #1482 inventory through the owners, and `LifecycleRunRevisionMatrixTest` checks (a) whether the Run ended as `TaskValidity::hasOpenRun()`, `TaskContractStore::runStillOpenFor()`, `ClosedRunRecord` and the projected policy state answer it, with the expected divergences and their reasons as rows, and (b) that every offered human action and every printed give-up command runs, while every other action is refused without writing. Cells the owners refuse to create, and the inventory items probed as not defects (finish on a closed Run projected blocked, ExecutionGateway on a closed Run, the close receipt fallback), are rows too.
- Lifecycle matrix, second slice (#1482): `LifecycleRunRevisionMatrixTest` now also states, for every reachable cell, whether the front door's `enter` prepares, keeps or replaces a Run or writes nothing, and whether `finish` closes the Run or writes nothing, with exit code and next-action kind. The cells run as Git repositories so `enter` can bind a base commit. Two exit codes are recorded as they are, with their reason: the same contract decision exits 1 without a Run (policy state incomplete) and 2 with one (blocked), and `finish` on a retired task exits 1 with next action `none`, while `enter` exits 0. The new cell `open (Session done)/approved` covers a Session marked done without the Run's verification receipt: every decider sees the Run open, and `enter` reopens the Session and keeps the Run. `RunRetirementTest` covers `governed_run_retirable` of the rejection decision for that state. The matrix helper counts only the owner's exact refusal as a refused acknowledgement or Learning decision; any other error fails the test.
- `WorkflowHumanDecisionService::retireRun()`, the service method behind `workflow retire <task> --status … --reason … --by …` (without `--revision`), so an embedding host can record a Run retirement without the CLI (part of #1362).

### Removed

- `docs/dogfood/2026-12-03-agent-stack/devto-draft.md`, an unpublished editorial draft committed by mistake with the 2026-12-03 dogfood records. It was not experiment evidence, and no record links to it. The history is unchanged.

### Fixed

- `finish` on a retired task wrote nothing only by chance (#1482): a retired Run whose Session was still active and whose declared validation was pending let `finish` run the validation and draft the review reports. It now treats a retired task like a closed one and validates, drafts, records and closes nothing; repeated calls change nothing.
- Without Git or a manual profile, `enter` wrote the Run, its Session and the Recall input before it reported `enter.preparation_failed` (#1482). `ExecutionPlanStore::assertPreparable()` now resolves the execution plan's review policy and base commit before anything is written, so the refusal leaves no partial durable state (only the derived map index may have been refreshed). A plan the Run keeps, or a carried continuation, is not resolved again.
- The task-validity guard on Contract decisions failed open when the task's board card could not be read (#1482). For a candidate that follows an approved revision while no Run is open, `TaskContractStore::approve()`, a change request, `WorkflowHumanDecisionService::approveContract()` and `requestContractChanges()` now refuse, naming the read error (`board.unreadable: …`), and `availableActions()` offers only plain rejection, which still records. A revision-1 candidate is unaffected, with a dropped card as with an unreadable one.
- `workflow explain --format text` keeps more lines within `--width` (#1500). An over-wide digest moves below its label and splits only by width, so its lines join back to the exact digest. A rejected diagram's source line that does not fit wraps with its indent kept; lines that fit are unchanged. The "no decision pending" and action lines wrap. A section label wider than the width wraps by words under one `-- ` rule instead of splitting around the dashes. Choice commands still stay on one line so they can be copied. For the shipped examples at the default width 80 only the digest line changes, because it was 82 to 84 columns wide.
- A Run whose next action is a human decision is no longer reported as mutation-ready (#1482). While a pipeline waits for execution Attention, `enter` returned `mutation_ready: true` next to `decision_required`, and the first `finish` still ran the declared validation and drafted review reports. `RunPolicyEvaluator` now reports mutation as not allowed whenever its next step is `decision_required`, so `enter` reports `mutation_ready: false`, `workflow status` reports `mutation_allowed: false`, `enter` runs no enter hooks, and a plain `finish` runs no validation and drafts no review report until the human resolves the Attention. It leaves `.agent-loop` unchanged, except that it re-renders the disposable `reviews/<task>.human.html` when an earlier `finish` already drafted review reports. A `fast_path` `finish` no longer acknowledges the review or records the automatic `no_durable_learning` decision while the Attention is pending, even when another blocker, such as an unreadable board configuration, leads as the next action; it did when an earlier `finish` had already drafted a passing review. Explicit `finish` options are not covered yet, including `--recall-outcome-draft`, which still hands its draft to Recall while the Attention is pending, and `--reviewed-report-sha256` and `--learning`, which are not gated on mutation readiness; `enter` still prepares or continues the Run (reported on #1482). Failing declared validation still outranks the Attention, because it needs a code change: the next action is the validation repair, and mutation stays allowed unless a review report is already current, which already made a Run not mutation-ready before this change. Trade-off: only a failure recorded before the Attention was raised, and still current for the implementation, outranks it; because `finish` no longer validates while the Attention is pending, a validation failure that would first appear then is found only after the human resolves the Attention, and the human decides without it. After the resolution, `finish` validates, drafts the review reports and, for `fast_path`, acknowledges the review as before. Precedence, routing and Attention resolution are unchanged. While an Attention is pending, `enter` and `finish` exit 2, as for every pending human decision (see the exit-code entry under Changed). Apart from `mutation_ready`, its JSON loses the configured enter `hooks` results, which no longer run, and the workflow prompt envelope reports `mutation_allowed: false`. Hosts route on `next_action_kind`, not on the exit code: the installed skills, the Runner-free dogfood tools and `voku/agent-ui` (which reads the typed `mutationAllowed` and runs no `enter` subprocess) do not treat this exit as a technical failure.
- `TaskContractStore::approve()` and `TaskContractStore::reject()` with kind `change_request` refuse a candidate revision that is a step of giving the task up (its linked card was archived as dropped or vanished and task validity asks about it), under the Contract mutation lock and before anything is written (#1482). Until now only `WorkflowHumanDecisionService` refused it, so a caller of the store could still approve the throwaway candidate or ask for a revised one. The store reuses the task-validity check (`TaskValidity::unlistedCardCode()` and `TaskValidity::askedWithOpenRun()`); plain rejection, the printed give-up step, and candidates the board still wants are unaffected.
- The change-request refusal while task validity blocks now prints the reject command with the Contract's current revision instead of the revision the caller passed, which may be stale (#1482).
- Projects that share a target root outside their own directory no longer delete or replace each other's managed assets (#1431, #1440). With one shared `CODEX_HOME`, each project's `install-assets` removed the other's project skills as stale, and `uninstall-assets --yes` in one removed every managed entry, also the package skills the other still used. The manifest proves where an asset came from, not who uses it. Now, in a root whose canonical path lies outside the project (or cannot be resolved), the sync commands, `install-assets` and Codex `sync-hooks` only install vacant targets and leave identical ones alone. They never replace a differing target (also another version of the same package asset) or remove one, `--force` does not overwrite there, and `--adopt-existing` only records. The typed `RepositorySetupService::install()` records there only the entries it applied and keeps every other record as it was, instead of re-recording kept entries under this project's source. A version 1 manifest with entries there stops the command untouched. `uninstall-assets` plans every entry there as blocked. `host-status` no longer counts recorded extras as drift, reports a blocked desired entry as a human decision (`decision_required`) instead of advising `install-assets` again, and `enter`/`quick` warn with `*.host_setup_decision_required`. Roots inside the project behave as before. A manifest is now rewritten only while its bytes are unchanged since it was loaded; this is a best-effort check, not a lock. `RepositorySetupService::projectedHostSetup()` returns the drift with the new `installable`, `decision` and `unestablished` fields.
- `workflow explain` validation messages (#1500):
  - An invalid table cell or string-list entry is reported at its own path, such as `rows[0][0]` or `evidence[0]`, without a synthetic `.cell` or `.v` key.
  - The document `{}` is validated as an object and reports the missing fields; `[]` is still refused as "document must be a JSON object".
  - `--template` emits `"summary": null`, which the reader accepts as is. A blank `""` failed validation.
  - When the alternatives block is refused, a preference error says "no valid alternatives block" instead of "none declared".
  - New tests pin that the Mermaid validator rejects entity-encoded RLO (`&#x202E;`) and ESC (`&#27;`) labels; the existing `;` rule already rejected them.

- A default agent-skills export that the installed `voku/agent-skills` package does not ship (#1429 item 5) is reported as `[WARN] setup assets: … is not projected` by `init install-assets`, `sync-skills`, `status` and `doctor` instead of being skipped silently. It never blocks a governed Run. `init status` and `init doctor` now also print the `[INFO] setup config:` notices for ignored `agent_skills` entries (#1429 item 3).
- Text and HTML presentation of `enter`/`finish` (#1479 item 13): while a task-validity blocker is present (dropped or missing card, inactive issue, provider failure), they show the task-validity decision instead of the Contract approval card for a throwaway candidate revision, as the JSON `human_decision` already did. Approval authority is unchanged.
- In text format, the `pipeline stage`/`submit`/`run` refusal while a task-validity decision is pending (#1479 item 9) goes to stderr, like the command's other failures; stdout stays empty. JSON output and exit code 2 are unchanged.
- `docs/reference/agent-assets.md` (#1429): agent-skills is a required `^0.2.0` dependency, not an optional `^0.1` dev package; the catalog beyond the default exports is selected with `init.json` `agent_skills`, and a root that still pins `^0.1` must drop or raise it.
- A card dropped while `finish` runs validation no longer gets a review acknowledgement or a Learning decision recorded; `finish` reports the task-validity decision instead (#1479 item 16, #1483).
- A `finish` rerun with inline Finding input after the Run's Learning decision is recorded no longer creates its Findings before the Learning store refuses the different decision; it is refused before any Finding is written (#1483).
- While task validity blocks (a dropped or missing card), the throwaway candidate revision of the give-up sequence can no longer be approved or take a change request (#1482). `WorkflowHumanDecisionService::availableActions()` offers only `REJECT_CONTRACT` for it, and `approveContract()` and `requestContractChanges()`, which `workflow approve` and `workflow request-changes` call, refuse before anything is written. The front door presents no approval card for it, and `workflow plan --supersede`, the first printed give-up step, now prints the task-validity decision with the remaining steps (JSON and text) instead of an approval card. Plain rejection, the printed give-up step, still runs, and candidates of tasks the board still wants keep approval and change requests. Whether an action is legal now is checked apart from who may act.
- A Session marked done without the Run's own verification receipt no longer ends a governed Run (#1482). `TaskContractStore::runStillOpenFor()` uses the same rule as task validity (`TaskValidity::runEnded()`: the Run is retired or holds its own receipt), so retiring a rejected later revision also retires such a Run, and the rejection decision reports it as retirable. A focused-test scope extension now carries the approval in this state, as `GovernedRunStore` already allowed, and `enter` replaces the Run because its Session is closed.
- An approved follow-up revision whose only Run is the closed or retired Run of an earlier revision no longer offers a Learning decision that `recordLearning()` then refuses (#1482, found by the lifecycle matrix). `availableActions()` offers review acknowledgement and Learning only for the current revision's own Run, which both judgments require.

### Dependencies

- Require `voku/agent-kanban ^0.5.0` (locked 0.5.0), for the typed `CardIssueObserver` behind remote task validity (#1479). voku/agent-ui already allows `^0.4.9 || ^0.5.0`.

## [0.21.11] - 2026-12-04

### Added

- Dogfood records `docs/dogfood/2026-12-03-agent-stack-experiments.md` and `docs/dogfood/2026-12-04-research-map.md` (#1031, #457). The first records the executed 2026-12-03 runs with their frozen designs and the 69-record ledger: the #1031 pilot, E1 to E7 and E5c/E5d, negative and aborted runs included. The second places every dogfood result on four axes (size and discoverability, model default, timing, risk) and links it to the open follow-up experiments #1460 to #1465 and agent-map#242.
- `docs/dogfood/2026-12-03-agent-stack/freeze/e7/THIRD_PARTY_NOTICES.md`: licence and provenance for the Symfony documentation snapshots (CC BY-SA 3.0) and the `symfony/html-sanitizer` README (MIT) kept in the E7 freeze, with each file's SHA-256 and Git blob id. The frozen bytes and their checksums are unchanged.
- `docs/dogfood/2026-12-04-arm-b/protocol.md`: the frozen protocol for arm B (native agent inside the governed boundary) of the #1031 experiment, chosen in #1455. It adds no runtime mode. It lists which boundary element each existing command keeps, labels the operator-submitted investigate and build stages as approximated, and fixes comparability, blind assessment, separately recorded measures and the rule that every run stays in the ledger. The research map gains the protocol and a section on evidence hygiene.

### Fixed

- In the text of `workflow plan` and `enter`, a Learning precedent's guidance or root cause no longer prints an empty first line when the note starts with line breaks, and a line of only spaces or tabs now prints empty instead of keeping its spaces after the indent. Leading and trailing blank lines are dropped, and guidance or a root cause with nothing left prints no line. A title made only of line breaks or spaces now falls back to the note id instead of printing an empty `- ` line, and spaces around a line break in a title or note id collapse into one space. JSON is unchanged. A test now pins the exact text block, including a note id with a line break (#457).
- `map build` and `map refresh` now say on stderr when they use the PHPStan configuration that `map.phpstan_config` declares in `.agent-loop/init.json`: `[INFO] map <command>: using the PHPStan configuration <path> that map.phpstan_config declares in .agent-loop/init.json; pass --phpstan-config to choose another.` Before, Loop added it silently, so a plain `map refresh` of a map built on another configuration switched the map's recorded configuration to the declared one without a word. An explicit `--phpstan-config`, also in the space-separated form `--phpstan-config <path>`, still wins and prints no notice. Tests now cover that refresh and the space-separated form (#1403).
- An Attention resolution now records the Attention kind it resolved (`attention_kind` in the resolution record), and the build prompt heads a routed review response from that recorded kind (#1407). Before, the heading re-derived the kind from the accepted review result, which could drift from the kind the Run actually raised. A resolution recorded before this version has no `attention_kind`, still loads and keeps the heading derived from history; an unknown recorded kind is refused as `ATTENTION_RESOLUTION_STALE: invalid Attention kind.` Which responses are routed and when they are used up is unchanged.

### Dependencies

- Require `voku/agent-recall-compiler ^0.29.23` (locked 0.29.23). `compile` now ends its report with the `log-outcome --draft … --by … --commit …` command that completes the outcome draft, and the draft names the allowed outcome values (agent-recall-compiler#336). The acceptance-criteria and prompt-primitives candidate workflows pin the 0.29.23 tag commit `73a290a5`.
- Allow `voku/agent-learning ^0.23.4 || ^0.24.0 || ^0.25.0` (locked 0.25.0). `agent-learning-note prepare` and `constraint-export` now name the step that follows them (agent-learning#236, #235). The public API used by Loop and by `voku/agent-ui` is unchanged between 0.23.6 and 0.25.0, apart from one added method, so the 0.23 floor stays: a consumer that still requires `^0.23.5`, such as `voku/agent-ui`, can install this release.

## [0.21.10] - 2026-12-04

### Added

- `workflow plan` and `enter` show each Learning precedent's root cause next to its title and guidance: JSON `learning_precedents.precedents[].root_cause` (`null` when the note has none), and in text a `Root cause in the earlier case:` line after the guidance. In the 2026-12-03 dogfood runs (E5c/E5d), agents given a precedent's title and guidance reached the correct design 0 of 3 times; given the full note, including its root cause, 2 of 3. Requires `voku/agent-recall-compiler` `^0.29.22`, whose `RenderedLearningPrecedent::$rootCause` carries it. The projection is still historical precedent, not an instruction (#457).

### Fixed

- The build prompt heads a routed review response by the Attention it answers (#1407). A review's resolved clarification or block that recovery carried to the rebuilt build was headed `Pending human response for capped review <stage>`, although the review was never capped. The heading now names the review stage and the Attention kind, for example `# Pending human response for review correctness-review (clarification_required Attention)`; only a capped review keeps `capped review` (`(review_changes_required Attention)`). A test now also carries a routed validation response through review-stage `pipeline recover` to the rebuilt build.
- In the text of `workflow plan` and `enter`, a Learning precedent's guidance or root cause that spans several lines now keeps every line inside the precedent's indented block; before, only the first line was indented. Trailing line breaks are dropped, blank lines inside stay empty instead of holding two spaces, U+2028, U+2029 and U+0085 break lines like LF, and a line break in a title or note id becomes one space so the `- ` list line stays whole. Single-line output and JSON are unchanged. Tests now also cover a precedent whose note has no root cause and check the `workflow plan` text as well as `enter` (#457).
- A changed candidate is now reported before a review stage starts, not only when `verify` fails after both reviews ran on content that is not governed (#1407). While a Run waits at a review stage, `pipeline status`, `pipeline stage` and `pipeline run` compare the workspace that `--workspace` names (`pipeline stage` accepts `--workspace` now):
  - When it no longer holds the governed candidate, `pipeline stage` prints no review prompt and exits 1, and `pipeline status` reports `candidate_changed`. Text and JSON of both name the same next step. For an in-scope change that is `pipeline recover <task> --candidate <observed> --workspace <path>`. For the base, foreign files, reverted reviewed paths or paths outside the scope it is host work, with no new recovery route.
  - `pipeline recover` accepts a Run waiting at a review stage without Attention whose candidate passed the stage before it, including a review resumed after a resolved Attention. It reopens build once; pre-review validation and every review stage of the profile run again. A human response routed to a review or validation that has not passed yet stays pending through the recovery, and so does the answer to a review resumed after a resolved Attention, so it reaches the rebuilt build and that review's next run. After `pipeline status`, `pipeline run` or `pipeline submit` with `--workspace`, the next `pipeline stage` command at a review stage carries the same `--workspace`, and so does the review submit template of `pipeline stage --workspace`, so a host that follows `next_action` compares that workspace before every review.
  - In the shared owner checkout a Run's candidate is now its approved Contract scope (the existing scoped `CandidateWorkspaceIdentity` tree), also for drift observation and both recovery checks. Another task's uncommitted files or its commit on a descendant of the governed base no longer block or reopen the Run at `status`, `stage`, `submit`, `recover` or `verify`. An in-scope change next to other tasks' edits is now recovered (`pipeline recover` reopens build for the scoped candidate and leaves the other files and the Git index untouched); before, it got host work (`changed_with_foreign_files`). Deterministic validation compares the scoped candidate before and after the declared commands: a scoped change while they run fails the stage with no PASS and no reuse receipt, and a change outside the scope while they run no longer fails it but is noted in the stage summary, and that command records no reuse receipt, so `verify` executes it again. A reuse receipt binds the whole tree observed just before and after its command, and `verify` looks receipts up against the whole tree observed just before each lookup, not the tree from the start of the stage. This is optimistic validation, not isolation: in-place commands can read other tasks' files, and the scope is not every validation input. A candidate worktree keeps whole-tree identity and stays the isolation option; `docs/workflow/lifecycle.md` describes the limits.
  - Without `--workspace` nothing is blocked. An owner checkout that differs from the candidate adds `workspace_hint` to `pipeline status` and `pipeline stage` (text: `Hint:`). The hint asks for the Run's workspace and names no recovery, because a changed owner checkout says nothing about a Run worktree. `verify` stays the last gate.
  - An owner checkout that still holds the governed base, which only awaits adoption of the Run's worktree candidate, gets no `workspace_hint`; before, every review stage in the normal worktree setup showed it. Any other difference still adds the hint. A test now also covers the `STALE_CANDIDATE` refusal under the lock when a review-stage recovery was evaluated against a candidate the Run no longer holds (#1407).
- `docs/quick-start.md` and the `agent-loop-task-start` skill still said that a carried focused-test revision retires the working Session and that `enter` prepares a replacement Run. Since #1359 an open Run that keeps its Session continues under the carried revision, and only a done or dropped Session means a replacement Run. The skill's `[WARN]` list now also names the reason `workflow plan` gives when the current Run refuses the carry (#1358).
- A linked Kanban card now follows the governed lifecycle (#1406). In a consuming project, two tasks ran from approval to merge with their cards left in `READY`, and nothing reported it. Now:
  - `enter` moves a `READY` card to the active lane too, not only a `BACKLOG` card, which before stopped in `READY`.
  - After a successful close whose receipt is persisted and binds the Run, `workflow close` and `finish` move the card to a `DONE` lane where the board has one. Otherwise they move it to `VERIFY`, and archive it with the disposition `completed` where the board has an archive. This is idempotent. After a crash before the archive, `workflow close <task> --status done` reconciles the card.
  - A board refusal never changes the closed Run. Text output prints `[WARN]` and, where an executable command can finish the card, `[ACTION REQUIRED] <repair command>`; JSON adds `board` (`previous_lane`, `current_lane`, `mutated`, `archived`, `warning`, `repair_action`) and names the repair as `next_action`. A board with no completed state gets no invented command, and neither does a card whose id the archive already holds, also where no permitted lane path leads on (`board card archive` would fail there after writing the disposition).
  - `workflow status` reports a completed Run whose card, on a board with the default lanes and transitions (also a second board), is still in `BACKLOG` or `READY` as `board.active_after_run_complete` (before: only `DOING`/`BLOCKED`), and in `VERIFY` when the board has an archive. It names `workflow close <task> --status done` as `repair_action`/`repair_invocation` only for a Run that close reconciles (persisted close receipt and Learning decision) and a card nobody holds; for a held card the message names the holder's release, with the holder quoted for the shell, and names the close only for a Run that close reconciles. When the archive already holds a card with the same id, so that archiving would fail every time, it names no close, and for a held card no release before one, and leaves the duplicate to a human. A repair command for a card on a second board names that board (`--board=<id>`).
  - The synchronisation moves cards as `agent-loop` instead of the Contract's approver or planner. It no longer claims the card when it moves it to `DOING`. It never moves or archives a card someone else holds a live claim on: close then names `agent-loop board card archive <id> --disposition=completed` where the board has an archive, and otherwise the release and close in its warning, without a command.
  - A synchronisation that persisted a step before it failed reports `mutated: true` with the lane and revision the board holds. Close names itself as the repair only after a lost race (a revision conflict); a refusal that would repeat, such as a lane field agent-loop does not fill or an unwritable archive, names no command, and `workflow status` names no close when agent-kanban's own verifier would refuse the card in a lane on its path to the completed lane for anything but the task brief, which close fills (`KanbanLaneSynchronizer::completionRefusal()`).
  - Upgrade note: a task closed before this version whose card sits in `VERIFY` on such a board with an archive is now reported, and `workflow status`/`finish` name the close that archives it (`host_work`) where they said `none` before. `finish` closes through `workflow close` and reports the board result of that close (see below).
  - `finish` reports what the board did when it closed the Run. Before, it ran the close and discarded its output, so a board that refused, or a card someone else holds, went unreported on a board whose topology `workflow status` does not check. Its JSON now carries `board` (the same object as `workflow close`, `null` when this `finish` closed nothing, as on a Run already closed), and its text output prints the same `[OK]`, `[WARN]` and `[ACTION REQUIRED]` lines. A board warning never changes `complete` or the closed Run. When the lifecycle has no step left and the board names a repair, `finish` names that repair as `next_action` (`command`), as `workflow close` does; otherwise its next action is unchanged and no command is invented. `WorkflowHumanDecisionService::acceptRiskAndCloseWithBoard()` returns the receipt with the board result (`WorkflowRiskAcceptanceResult`); `acceptRiskAndClose()` keeps its signature and delegates to it. `WorkflowCloseCommand::boardPayload()` and `boardLines()` are public static so both front doors report the board alike.
  - `docs/workflow/lifecycle.md` said `enter` moves the card on every call, including one that resumes a Run. It moves the card only when it prepares a Run; an `enter` that finds the Run prepared does not touch the board.
  - `KanbanLaneSynchronizer::synchronizeWorkStart()`'s second parameter is now the executing agent (`$executingActor`), whose own claim does not hold the card back.

- `finish` now names the next Learning step for a new Finding that is not classified yet (#457). For a Run whose Learning decision is `findings_recorded`, `optional_follow_ups` lists a `finding_classify` entry (`finding_ids`, `requires`, `command_template: agent-loop learn finding-classify <finding-id> <classification> [--pattern-key KEY --given TEXT --when TEXT --then TEXT | --from-proposal ID]`, a template the host fills, since the classification and its promotion metadata are a judgement, `skill: agent-learning-consumer`) for each Finding of that decision for which agent-learning's `FindingIntakeProjector` offers the `classify` action. Before, such a Finding got no follow-up, so the path from a Finding to a LearningNote ended silently (observed in a consuming project). Findings classified `ADD_LEARNING_NOTE` keep the `learning_note` follow-up; other classifications and other decisions get none. Nothing is classified automatically.

- `setup install-assets --dry-run` now shows which local content it would replace or remove (#1431). It printed `install <entry>` for every skill and subagent, new, current or locally edited alike, so the preview that the `enter` and `host-status` drift warning points to could not show what would be lost. An absent target still reads `install`, a target that matches its manifest record reads `update`, and every other existing target reads `replace` with the reason: `locally edited`, `adopted project-owned content`, `local edits cannot be compared` (no recorded digest, for example a version 1 manifest) or `unmanaged content` (with `--force`), followed by `its local content would be lost`. `remove stale` lines carry the same reason. Without `--dry-run` nothing changes.

- A map built with an explicit PHPStan configuration is no longer silently replaced by one built on PHPStan's default configuration (#1403). `enter`'s full owner build (a project with `map.paths` or more `map.languages` than PHP) and the map rebuild of `agent-loop edit` rebuilt such a map on the default configuration after a source change; `enter`'s PHP-only path and the map Git hook dropped any way to select the configuration. Now:
  - `.agent-loop/init.json` accepts `map.phpstan_config`, a plain project-relative path to an existing file inside the project. `enter` (agent-map's `prepare` and the full owner build), `edit` without `--phpstan-config`, and the map Git hook pass it to agent-map as `--phpstan-config`, so the map keeps its `phpstan_config_path` and hash. A structural build, including the one for a missing map, selects no configuration. An invalid value is a `[WARN] setup config: map.phpstan_config ...` warning and map builds ignore it; unlike `map.paths` and `map.languages` it does not stop them, because without it such a map is refused, not rebuilt. Like every setup config warning, it still stops governed Run preparation until it is fixed.
  - Without the setting, the full owner build and `edit` refuse to rebuild a PHPStan map whose fingerprint does not carry the default configuration hash, leave it untouched, and name a recovery with `--phpstan-config=<recorded path>` (or `<original-phpstan-config>` when the map records no path or the file is gone) and the `map.phpstan_config` setting. `ProjectMapBuilder`'s recovery commands for such a map carry `--phpstan-config` too. `enter`'s PHP-only path shows agent-map's own `phpstan_config_required` recovery unchanged.
  - When agent-map refuses the refresh, it leaves the map unchanged; the Git hook then prints `agent-loop: agent-map refresh did not complete (exit N); the Git operation continues. agent-map reported:` and agent-map's refusal with its recovery on stderr, and still exits 0. Any other failed refresh is shown the same way, including a search refresh that failed after the map was written, so the warning claims nothing about the map. Successful output is passed through as before.
  - Loop never selects a configuration on its own: a recorded path is only shown in messages.
  - With the setting, each hook refresh and each `enter` repair of a PHPStan map is a full PHPStan rebuild: agent-map cannot prove an explicitly selected configuration unchanged, because it may load further files.

- `agent-loop map build` and `agent-loop map refresh` now pass the declared `map.phpstan_config` to agent-map as `--phpstan-config` when the caller gives none; an explicit `--phpstan-config` still wins (#1403). Before, `map build` ran on PHPStan's default configuration and `map refresh` refused a map built with the declared configuration. The recovery commands of a PHP-only project's discovery blocker (`agent-loop map build --paths=src,tests` and `agent-loop map refresh`) now name the declared configuration too.

- `setup host-status`, `enter` and `quick` now give a fix that works when a desired skill or subagent target already exists without a manifest record (#1431, #1429). This happens, for example, when agent-skills skills that Loop now projects were copied in by hand (`cp -r` / `npx skills add`). `install-assets` refuses such a target (`unmanaged target already exists`), but `host-status` and the `enter` drift warning still advised the plain command. `host-status` now names `install-assets … --adopt-existing` as `next_action`, also when no manifest exists yet. The drift warning names the unmanaged entries and says that this command records them without touching their content and that a later `install-assets` replaces them. `--force` is not suggested: `install-assets` forwards it to every sync it runs, also those the check does not inspect. `quick` now reports the same drift as `quick.host_setup_drift` / `quick.host_setup_unverifiable`; it never blocks.

### Dependencies

- Require `voku/agent-recall-compiler ^0.29.22`, whose `RenderedLearningPrecedent::$rootCause` carries the root cause that `workflow plan` and `enter` now show for each Learning precedent (#457).
- Require `voku/agent-map ^0.26.3` (locked 0.26.3), which records the selected PHPStan configuration in the map fingerprint and refuses to refresh a map built with an explicit configuration without `--phpstan-config` (`phpstan_config_required`); the installed-consumer workflows and the supported release set pin it too (#1403).
- Require `voku/agent-skills ^0.2.0` (locked v0.2.0). The package has no PHP code, only `skills/`. Loop guidance already referenced `developer-communication`, `coding-simplicity`, `engineering-codelight`, `requirements-interview` and the `code-review-*` lenses, but they reached a project only when the host added an extra skill root by hand (#1423).

### Changed

- `install-assets` projects the agent-skills skills Loop guidance references (`FirstPartyPackageCatalog::AGENT_SKILLS_EXPORTS`: the six `code-review-*` lenses, `coding-simplicity`, `developer-communication`, `engineering-codelight`, `requirements-interview`) with owner `voku/agent-skills`. The rest of the catalog is opt-in: `setup wizard` asks the new optional question `agent_skills.optional` (wizard schema version 4), whose options are read from the installed package minus those ten, and proposes an `init.json` `agent_skills` fragment for manual review; `install-assets` then projects the selection, and `setup host-status` reports `skills: missing` until it ran. An `agent_skills` entry that is installed by default or not in the package is ignored and reported as `[INFO] setup config:`; it never blocks a governed Run, because a later Loop or agent-skills release can cause it without an `init.json` edit. A malformed `agent_skills` value is a `[WARN]` shape error like any other. `extra_skills_roots` pointing at `vendor/voku/agent-skills/skills` still works. A project whose extra skill root carries its own copy of one of these ten skills now fails with `Multiple skill sources own the same entry`, as for any other duplicate source; remove the copy or the root. `AgentSkillsFirstPartyExportTest` fails when a Loop resource references an agent-skills skill outside the list. An existing install that projected these skills from an extra root under `vendor/voku/agent-skills` records them with owner `voku/agent-skills` on its next `install-assets` run. CI uses the locked package instead of the hand-pinned `2d90a9d` checkout, and the release-set dogfood expects `v0.2.0` (#1423).

- `enter` reports host setup drift (#1427). For every host the project already projected (a skills or subagents manifest written for that host exists), it runs the same manifest check `setup host-status` uses and adds an `enter.host_setup_drift` warning naming the host, the drifted kinds and the exact `install-assets` command `host-status` prints. Before, an upgrade that grew the desired skill set (for example #1423) left `enter` with `warnings: []`. Because `install-assets` has no keep-local mode, the warning names the local content it would replace or delete (locally edited entries, also ones that left the desired set or sit under an incompatible manifest, and adopted project-owned entries) and points to its `--dry-run` preview. When local edits cannot be compared (a manifest without drift evidence, or an entry whose source is gone), it says so and asks for the preview first instead of offering a plain fix. The warning never blocks and does not change `next_action` or mutation authority. An inspection that fails for one host (for example a corrupt manifest) becomes `enter.host_setup_unverifiable` for that host instead of failing `enter`, and the other hosts are still checked. No runtime probe runs; the check took about 10-26 ms in this repository with three projected hosts.

## [0.21.9] - 2026-12-02

### Dependencies

- Require `voku/agent-map ^0.26.0`, `voku/agent-edit ^0.8.3`, and `voku/agent-recall-compiler ^0.29.20` so the upstream single-command `refresh --if-exists --with-search --backend=existing` contract and compatible owner constraints are installed together.

### Changed

- `resources/githooks/agent-map-refresh.sh` now runs a single `vendor/bin/agent-map refresh --root=. --index=... --database=... --backend=existing --if-exists --with-search` call instead of booting PHP twice (`refresh` + `search-index refresh`), safely quotes paths with `printf '%q'`, checks for `vendor/bin/agent-map` in the selected runtime, and triggers on `*.phtml`, `phpstan.neon`, and `phpstan.neon.dist` changes in addition to `*.php` and `composer.lock`.
- `init sync-githooks` / `setup sync-githooks` defaults `AGENT_LOOP_MAP_INDEX` and `AGENT_LOOP_MAP_SEARCH_DATABASE` from a configured non-default `paths.map_root` in `.agent-loop/init.json` when no explicit hook flags or overrides are set.
- `agent-loop-code-review`, the `agent-loop-code-reviewer` and `agent-loop-blindspot-reviewer` subagents and the decision card guidance in `agent-loop-workflow` write their surrounding prose with `developer-communication` from `voku/agent-skills` v0.2.0 when it is installed. Reviews and decision questions wrapped the few lines a developer acts on in recaps, bold headings and closing summaries. The skill shapes only that prose: status blocks, card fields, commands and evidence stay complete and verbatim, and without the skill nothing changes (#1417).

### Fixed

- The bare-verify route hint now also reaches `pipeline submit --auto-verify` and no longer attaches to unrelated mismatches. Before, an auto-verify after the last review without `--workspace` failed with only `CANDIDATE_MISMATCH`, because it called verify directly instead of through the hint wrapper. Separately, a bare `pipeline run` whose declared validation command edited the candidate got the "another worktree" hint, although the candidate lived in the checkout it compared. Now the hint (`pipeline run <task> --workspace <that worktree>` / `pipeline status <task> --workspace .`) is attached only when the compared workspace holds another tree than the governed candidate. The failure stays a failure either way (#1237).

## [0.21.8] - 2026-12-02

### Added

- `RepositorySetupService::reviewHosts(list<string>)` returns a `RepositorySetupHostReview` for each requested host: the projection, the legal operations, and the install and uninstall plans (without hooks), or the owner's refusal for that host. It reads the managed-asset drift once for all hosts and computes each plan once, and the legal operations derive from exactly those plans. A setup page that called `overview()`, `legalOperations()`, `planInstall()` and `planUninstall()` per host computed the host-independent drift 24 times for six hosts, because `legalOperations()` builds both plans internally. On a downstream checkout the six-host review dropped from 1.86 s to 0.70 s, or from 2.78 s to 1.15 s under Xdebug. The separate methods return the same values as before.

## [0.21.7] - 2026-12-02

### Performance

Read projections over a long-lived project no longer redo the same work for every task. On a downstream checkout with 236 Runs, `RunManifestProjector::projectMany()` dropped from 13.1 s to 5.4 s in one measurement and from 10 s to 8.5 s in a later one; most of what remains is candidate-drift and implementation-snapshot hashing, which this release does not change.

- `ProjectLayout` parses the init config's `paths` section once per distinct file content (`InitWorkflowPaths`). Every state location resolves through it, and the full `InitConfigLoader::load()` ran almost 5,000 times per projection. An edited config has different bytes and is parsed again, so no lookup returns a stale answer. `InitConfigLoader` reads the section through the same key list.
- `RunManifestProjector::projectMany()` resolves the sessions and board roots, including their symbolic-link tree checks, once per batch, as it already did for the Session list and Map readiness. Single-task `project()` calls stay fresh.

### Fixed

- A `run.json` whose `execution_anchor` names no revision a `carried_revisions` entry continued from, or names one with a different `contract_source` than that entry's `from_contract_source`, no longer loads. Before, `GovernedRunStore` checked only that the anchor revision lay between 1 and the last entry's `from_contract_revision` and never compared its source. Every `run.json` a released writer produced passes the check, including one whose anchor lands on a later entry because its first continuation found no execution plan, so only hand-edited documents are newly refused. `GovernedRunStore::readAt()` reads a `run.json` at a given path with those same checks, and `workflow retention report` uses it, so a current or history Run is reported `invalid_run_identity_or_schema` exactly when the store refuses it. Before, the report called `valid` a document with an explicit null `carried_revisions` or `execution_anchor`, an invalid carried entry, an anchor without a matching source, or an absolute `learning_root`. Malformed JSON is still reported as `malformed_run_document`, and the strict RFC3339 check of `prepared_at` stays the report's own (#1358).

## [0.21.6] - 2026-11-30

### Dependencies

- Require `voku/agent-learning ^0.23.4` (was `^0.22.0 || ^0.23.0`; locked 0.23.4, was 0.23.0). Dream (`WorkflowDreamService`, `WorkflowDreamAutoRun`) no longer offers an already approved and applied guidance decision for review again: `approved/`, `applied/` and `retired/` proposals now suppress a review decision with the same `decision_key`, so an applied promotion stops reappearing as "Review decisions: 1" on every Dream run. New evidence or a new recurrence changes the key and is still offered (voku/agent-learning#226). The floor also picks up 0.23.1–0.23.3: `agent-learning-note publish` no longer writes an invalid note (voku/agent-learning#213), Dream reports stale guidance scope paths (voku/agent-learning#217), and a lineage rebuild writes `.derived/.gitignore` (voku/agent-loop#1142).

## [0.21.5] - 2026-11-30

### Added

- Every choice a decision card can offer is declared in `WorkflowDecisionCardFactory::CHOICE_IDS`, per card, and building a card refuses a choice its card does not declare. `WorkflowHumanDecisionService` closes the remaining decision-card gaps of #1362, so an embedding host such as agent-ui needs no CLI for them:
  - `acceptRiskAndClose()` records a named human's accepted risk and closes the governed Run. It runs `WorkflowCloseCommand::close()`, the non-printing close flow `workflow close` now renders, so it refuses what `workflow close --accept-risk` refuses, with the same message: a non-waivable failure such as a stale Contract binding, or an implementation changed since its evidence. A blank reason or actor is refused, and a Run that is already closed returns its existing receipt, as the CLI answers `already_closed`;
  - `acknowledgeReview()` accepts an optional `recordedBy`, as `finish --recorded-by` does;
  - `recordLearning()` accepts existing Finding ids (`findingIds`, as `finish --finding`) and a null reason, as `--learning-reason` is optional.

  New parameters are optional and last, so existing callers are unchanged, and `workflow close` text and JSON output is unchanged (#1355).

### Changed

- `FocusedTestCoverageClaims::MAX_CLAIMS` is now agent-recall-compiler's public `ReviewCoverageClaim::MAX_PER_REVIEW` (256), not a copy of its `@internal` list limit, so stored claims cannot exceed what review preparation accepts if the owner changes it. Loop requires `voku/agent-recall-compiler` `^0.29.18` (#1383).

### Fixed

- The shipped Claude Code hook commands resolve their scripts through `${CLAUDE_PROJECT_DIR:-$(git rev-parse --show-toplevel)}` instead of `$(git rev-parse --show-toplevel)` alone. Claude Code runs hooks in the session's current shell directory; after the agent changed into another Git repository (for example an additional working directory), `git rev-parse` named that repository and every Bash call failed with `PreToolUse:Bash hook failed … Could not open input file: <other repository>/.claude/hooks/pre_tool_use_policy.php`. `CLAUDE_PROJECT_DIR` always names the session project; the `git rev-parse` fallback keeps the #584 behaviour when it is unset. `init validate` and `init sync-hooks` accept the new form for the Claude bundle only, since Codex sets no such variable. Run `init sync-hooks --agent=claude` to rewrite an installed `.claude/settings.json`.
- `init sync-hooks`, `init sync-tools` and `init validate` load the canonical `.agent-loop/init.json` when `--config` is not given, like `install-assets`, `sync-skills`, `sync-subagents`, `doctor` and `status` already do. Before, they silently used the defaults, so a project's `paths.claude_hooks_root`, `paths.codex_hooks_root` or `paths.tools_root` was ignored unless `--config=.agent-loop/init.json` was passed.
- A hand-edited `contract.json` coverage claim whose `criterion_sha256` names no acceptance criterion is now reported with that digest escaped through `InitConfigLoader::untrustedValue()`, like the claim path in the same messages. Before, the raw value went into the decode error, so a control character or newline in it could forge an output line (#1383).
- The governed stage prompt lists each Contract validation command on its own line under "Required validation (the verify stage runs each command separately):". It used to join them on one line with ` | `, which reviewers read as a shell pipeline whose exit status only the last command decides, although the verify stage runs and records every command separately. A Contract without validation renders `Required validation: none`. `WorkflowPipelineCommandTest::testStagePromptListsEachRequiredValidationCommandOnItsOwnLine` pins the format.
- The Composer walkthrough in `docs/quick-start.md` now says that the returned bare `agent-loop …` commands run as `vendor/bin/agent-loop …` in a Composer project, that `finish` accepts a review report with `report_status=warn` like an `ok` one (only `fail` blocks), and that `finish` can record a validated Finding itself through `--finding-observation`, `--finding-hypothesis`, `--finding-conclusion`, `--finding-confidence` and `--finding-sensitivity`, a path the observed run did not use (#1343).
- `docs/workflow/humans.md` and `docs/workflow/lifecycle.md` now say that a done Session, like a dropped one, means a replacement Run; that, while the Run keeps its Session, `workflow plan` also falls back to an ordinary candidate when a human resolution of the pending Attention is recorded but not applied; and that a kept-plan refusal under the Contract mutation lock can follow the rehydration of a pruned Session. `humans.md` also says that `workflow plan` names the reason when the current Run refuses the carry. The `GovernedRunStore::continuesCarriedRun()` docblock no longer claims that it checks the Session, and the `carriedContinuation()` and `assertKeptPlanMayContinue()` docblocks name a done Session too The 0.21.4 entry for #1263 item 10 still says only a dropped Session means a replacement Run and names only the Learning decision as the plan-time fallback; these docs are the corrected statement (#1358, #1375).
- Recovery of a completed pipeline no longer admits files below a focused-test path that `workflow plan --add-scope` carried into the scope. Before, when such a path (for example `tests/FooTest.php`) was absent from the previous candidate tree and a directory in the new one, recovery treated it like an approved new directory and accepted `tests/FooTest.php/extra.php`. A carried focused-test entry now admits only that exact file, and a path below it is refused with `CANDIDATE_SCOPE_MISMATCH`. Human-approved directory entries keep the #1165 new-directory fallback (#1359).
- A `run.json` whose `carried_revisions` entries do not continue one approval and one Contract source no longer loads. Before, consecutive entries were compared only by the approval's revision and the Contract revision, so entries that named a different `approved_by`, `approved_at` or `recorded_by`, or an entry whose `from_contract_source` was not the previous entry's `to_contract_source`, still read as one carried approval. Both cases are now refused as invalid `carried_revisions` (#1359).
- A carried Run whose `enter` was interrupted after `run.json` recorded the continuation, but before the Run-directory Contract snapshot and the fast-path scope baseline were refreshed, can now continue under a further carried revision. Before, the next continuation archived the stale revision's `contract.json` and `recall-input.json` under the revision the Run left, every later `enter` refused with "does not match the approved Contract source", and the fast path reported unchanged out-of-scope files as violations. Now an artifact is archived only when it belongs to the revision the Run leaves, `enter` accepts a stored snapshot of any revision the Run continued from when the chain of `carried_revisions` sources is unbroken and that revision's archive holds the same bytes, and a fast-path baseline of any revision the Run continued from is re-bound. Any other snapshot is still refused, and a baseline of a revision outside the chain stays unusable (#1359).
- Preparing an execution plan no longer races a carried-Run continuation. Before, a plan was written without the Contract mutation lock, so a caller that had read revision N could write a plan bound to N after `enter` continued the Run to N+1, and every later retry failed because the plan was not bound to the Run. `workflow plan` also dropped the Session of a Run that `enter` had already continued to the carried revision, so every later `enter` refused the Run. An existing plan bound to the Run is still returned without the lock; otherwise plan preparation takes the Contract mutation lock, reads the Contract, the Run and the plan again, and refuses with "run the command again" when the Contract or the Run changed. The Contract mutation lock is now re-entrant within one process, so a plan can be prepared while the same process already holds it; exclusion between processes is unchanged. `workflow plan` keeps the Session when the Run in it will continue to, or has already continued to, the carried revision (#1359).
- When `workflow plan --supersede --add-scope` writes a candidate because the focused-test carry is refused, it now warns that the coverage claims of the current revision are not on the new revision (`the <n> coverage claim(s) of revision <r> are not on the new revision: …`). Before, a carried revision's claims disappeared without a word. A plain `workflow plan --supersede` without `--add-scope`, which also writes a revision without the carried approval, gives the same warning. The warning for claims passed in the same call is unchanged (#1383).
- The governed `agent-loop review blindspots` and `review code` read the task's Contract once. Before, `review blindspots` read it once for the `--contract-revision` binding and again for the coverage claims, so a carry written in between could pair revision N+1 claims with a revision N report. An unreadable or undecodable `contract.json` now ends both commands with `[FAIL] review <command>: <reason>` on STDERR and exit 1, instead of an uncaught exception, and so does an implementation snapshot that `review blindspots` cannot capture for an approved Contract (for example a symlinked scope) (#1383).

### Tests

- `FocusedTestCoverageClaimTest::testTheBlindSpotReviewStagePromptListsTheClaims` pins the coverage claims in the blindspot-review stage prompt. Before, only the correctness-review stage was pinned, though both use the same branch. The two stage tests now share one setup helper (#1383).
- `tests/Ci/SupportedReleaseSetDocTest` checks the `dev-main` constraint block in `docs/architecture/supported-release-set.md` against `composer.json`: every `voku/agent-*` requirement and the branch alias. A missing, extra or changed owner fails `composer ci`, and so does a missing or unreadable block; the historical exercised-release tables are not checked. It immediately found `voku/agent-recall-compiler` declared `^0.29.11` while `composer.json` requires `^0.29.17`, now corrected. Renovate's within-range bumps only update `composer.lock` and are unaffected. A Renovate range bump (`fix(deps)`, which edits `composer.json`) already needs maintainer commits for the workflow pins that `ReleasePinConsistencyTest` checks, as #958 did. It now also needs this doc line updated in the same PR (#1368).
- `UnreadableSessionRecoveryTest::testTheCloseVerifyGateThroughTheCliNamesTheRepairInJsonAndText` covers the close verify gate through the real CLI entry point (`bin/agent-loop finish` -> `HostFrontDoorApplication`); the existing test drives it in-process and in JSON only. With another task's Session unreadable, JSON names the Session repair, the plain `finish` rerun, and the `session.unreadable` and `verification.verify` blockers. Text names the repair once and does not suggest `agent-loop verify`. A plain CLI rerun closes the Run after the metadata is repaired. No production code changed (#1368).
- `CarriedRunContinuationTest` pins the kept-plan refusals for an execution plan not bound to the Run and for a recorded but unapplied Attention resolution (at `enter`, and as the plan-time fallback to a candidate), and proves that neither stops the replacement of a Run whose Session was dropped (#1358).
- `WorkflowDecisionCardServiceMapTest` classifies every choice id in `WorkflowDecisionCardFactory::CHOICE_IDS`: the `WorkflowHumanDecisionService` method that records it, the owner-store method (`TaskContractStore::revise()` for `replan` and `supersede`), a choice that records nothing, or another owner's command. No choice is a CLI-only gap any more, and the test fails on one. It checks by reflection that each mapped method takes every parameter the hand-maintained `OPTIONS` map names for its CLI options, with the options the CLI lets a caller omit optional or nullable, requires every option a rendered command shows to be in `OPTIONS`, renders a card for every factory branch, and scans the factory source so each literal choice is declared for its card. A new choice fails the test until it is classified, so it cannot ship CLI-only unnoticed (#1355).

## [0.21.4] - 2026-11-30

### Added

- A focused-test addition can name the acceptance criterion it claims to cover (#1263). `workflow plan <task> --supersede --add-scope <test> --add-scope-covers <test>=<n>` (a 1-based criterion number, or `sha256:<digest>` of the criterion text) records the claim on the carried revision as `scope_extension.coverage_claims` (`path`, `criterion_sha256`); chained carries keep earlier claims, and the Contract decoder refuses a claim whose path is not a carried focused test, whose digest matches no acceptance criterion, or that repeats. `workflow plan` refuses such a claim, a malformed one, a claim on a criterion or test path the review prompt cannot quote (including a criterion over 1024 bytes, or with a control character or any whitespace other than a plain space), and more than 256 claims in total (the most one review accepts) without writing a revision; when the addition does not carry an approval (for example a file no focused-test glob admits), it writes the ordinary candidate, records no claims and warns. `WorkflowReviewPreparer` and the governed `agent-loop review blindspots` and `review code` (through agent-recall-compiler 0.29.17's `ReviewCli::withCoverageClaims()`) pass the claims to agent-recall-compiler as `ReviewCoverageClaim`, so the blind-spot and code review prompts list them under "Focused-test coverage claims (unverified)" whichever command writes them, and every review stage prompt of the execution plan (the correctness and blind-spot reviews of the standard profile, which a carry requires) lists each claim as quoted JSON data with the instruction to verify it and report criteria without a claim. Claims are unverified assertions, never evidence or approval; without claims every prompt is unchanged. Loop requires `voku/agent-recall-compiler` `^0.29.17`.
- `finish` can reuse a declared validation command after the reviewed candidate is committed, for commands a human declares Git-metadata-independent (#1135). Until now, the #1324 `finish` reuse depended on a `validation_identity` receipt that binds HEAD, the index entries, the refs and the local Git configuration, so committing the candidate made every command execute again. Without the declaration this stays as it is. `.agent-loop/init.json` may now declare `validation.reuse.git_independent_commands`, a list of exact command strings (matched after trimming). It is read only as committed at the Contract base commit, never from the working tree. For a listed command, the in-place pre-review pass also records a `git-independent:<command>` receipt. That receipt binds the command, whole tree, state-root files, dependency manifests, toolchain and local Git configuration, but not HEAD, the index or the refs. When the ordinary receipt misses, `finish` reuses a listed command only if:
  - that Git-independent receipt recomputes;
  - `HEAD^{tree}` is the reviewed candidate tree;
  - the index matches HEAD.

  The pass is recorded and reported like any other `finish` reuse, and its note names the declaration. These still make the command execute:
  - an unlisted command;
  - a list only in the working tree;
  - an invalid list;
  - changed local Git configuration;
  - a HEAD tree or index that differs from the candidate;
  - every existing #1324 fallback.

  `verify` keeps the strict Git binding for every command and never uses a `git-independent:` receipt. An invalid `validation.reuse` never becomes a blocking configuration warning. Accepted risk: a wrong declaration lets `finish` reuse a command that does read Git metadata after a commit changed what it reads, for example a file enumeration based on `git ls-files`, a commit-message or `git log -1` lint, or a changelog check against a tag (`docs/execution-runner-boundary.md`).


### Fixed

- In text mode, `finish --finding` whose preparing finish fails on an unreadable Session (for example another task's Session, before the Run exists) no longer prints the `[FAIL] finish` line and the Session repair twice. The preparing finish wrote them to STDERR, which the adapter could not capture, and the adapter's own refusal then reported the same failure again. `HostFrontDoorCommand::run()` takes a new optional failure handler. When one is given, text mode passes an unreadable-Session failure to it instead of printing it, and returns 1. The Finding-ID adapter passes one for its preparing finish and reports a failure it receives through its own refusal, once, with the full rerun. That also covers the case where its following manifest projection would succeed. If the preparing finish fails for another reason, such as an unknown option, it still reports that error itself, and the Session repair follows as before. JSON output and every caller that passes no handler are unchanged (#1368).
- `UnreadableSessionRecovery::unreadableSessions()` now uses agent-session's `UnreadableSessionEntry::toArray()` instead of rebuilding the same four keys, so the JSON follows the owner's shape. The `dev-main` constraint block in `docs/architecture/supported-release-set.md` now matches `composer.json` (it still showed the 0.21.0-era constraints, such as `voku/agent-session ^0.7.1`); the historical release evidence is unchanged. `testQuickDoesNotNameARerunOfItself` now also pins the `quick.failed` code and the text-mode output through the real CLI (#1368).
- `githooks trust` now refuses a `--config` without a value. Before, a bare `--config`, an empty `--config=` or `--config ""` (an unset shell variable) or `--config` followed by another option silently fell back to `.agent-loop/githooks.json` and trusted it, a file the caller did not name. The refusal names `--config` and records nothing; `githooks trust` without `--config` still trusts the default file. An empty space-separated `--expect-sha256 ""` now gets the same "needs the reviewed digest" refusal as `--expect-sha256=`. `githooks help` now lists what `trust` refuses (#1378).

### Changed

- New `TaskContract::isRetirableRejection()` (rejected, not a change request, not retired) is the one rule behind the projected `retire_rejected_contract` action and the Contract-rejection card's `contract_retirable` subject, with no behaviour change. A test checks for every Contract state that the projection offers retire exactly when `retireRejectedContract()` accepts it, and `docs/workflow/humans.md` now names the service method and the projected action for embedding hosts (#1362).

### Fixed

- `githooks trust` now refuses an argument it does not know. Before, a misspelled option such as `--expected-sha256=<hex>` was ignored and trust was recorded without the digest check, and `--expect-sha256= --expect-sha256=<hex>` was accepted because the empty value was dropped before the once-only count. Now any unknown option or positional argument, and any second `--expect-sha256`, is refused and records nothing. The suggested re-trust command in a refusal shell-quotes a `--config` path that needs it. When no commit can be named, the refusal says Git did not attribute the current bytes to a commit, which is also true when Git could not answer. A second `--config` is refused too, instead of the first one silently winning. The docs show `git show <commit>:<path>` for the whole committed file instead of the commit's diff (#1372).
- A hook-config trust refusal now names the digests. Before, `Hook configuration changed since it was trusted` named only the path, so re-trusting needed a separate manual check of which bytes changed and where they came from. Now the refusal names the trusted and current sha256 and, when the file has exactly the bytes of its HEAD blob, the last commit that changed it (otherwise it says Git did not attribute the current bytes to a commit); a not-yet-trusted refusal names the current sha256. `githooks trust --expect-sha256=<hex>` records trust only when the file has exactly those bytes; a mismatch, a malformed digest or a bare or empty option is refused and records nothing, and the refusal names the current digest. Trust still binds to bytes, never to a commit (#1354).

### Changed

- A command that fails because agent-session cannot read Session metadata now names the repair (#1263). Loop requires `voku/agent-session` `^0.7.4`, whose `UnreadableSessionMetadata` lists every unreadable Session. Before, `workflow plan --add-scope` with an unreadable `session.json` failed with `next_action_kind: host_work` and no `next_action`, and `enter` with another task's unreadable Session failed while `next_action` named `agent-loop pipeline status`, which neither repairs nor advances. `workflow plan`, `enter` and `finish` now report `next_action_kind: host_work` with a `next_action` that names each unreadable metadata file (`session.unreadable`) and the exact command to rerun, and JSON output adds `unreadable_sessions` (`id`, `path`, `metadata_path`, `reason`); `enter` reports the error as `session.unreadable` owned by `agent-session`, and `workflow plan` adds `error_code: session.unreadable`. `finish`, including `finish --finding`, no longer reports such a failure during closeout as `finish.closeout_failed` with the manifest's next command, a close blocked by the verify gate because Session metadata is unreadable (another task's Session too) names the repair and a plain `agent-loop finish <task>` rerun instead of `agent-loop verify`, which only failed again, and text-mode `enter` with `interaction.decision_presentation: html` no longer crashes with an uncaught `UnreadableSessionMetadata` while it probes the HTML presentation. Text output prints the files and the rerun. Loop never repairs or deletes Session files. `quick`, which has already created and approved its Contract when it fails this way, keeps reporting the failure without a rerun of itself. Commands that do not fail this way are unchanged.
- `WorkflowHumanDecisionService::availableActions()` now projects the new `WorkflowHumanDecisionProjection::RETIRE_REJECTED_CONTRACT` (`retire_rejected_contract`) while the current Contract revision is rejected, not returned with a change request, and not yet retired. Before, a rejected revision projected no action, so an embedding host could not offer `retireRejectedContract()` from the typed projection (#1362). `TaskContractStore::retireRejected()` still decides, and no other projected action changes.
- `workflow retire --revision` now retires the rejected Contract revision through the new `WorkflowHumanDecisionService::retireRejectedContract()`, so an embedding host such as agent-ui can retire it without bypassing the service (#1362). The method keeps `TaskContractStore::retireRejected()` guards and messages, retires an open Run with it and projects the Run manifest again, as the CLI did. The CLI output and the Run-only `workflow retire` path are unchanged, and `WorkflowDecisionCardServiceMapTest` now classifies the `retire` choice as service-backed.
- `workflow approve` now records the approval through `WorkflowHumanDecisionService::approveContract()` instead of calling `TaskContractStore::approve()` directly, so the CLI and an embedding host share one approval path (#1362). `approveContract()` gains an optional `$recordedBy`. It now answers a repeated approval of an already-approved revision as the CLI did: it returns the recorded approval unchanged and still refuses a stale revision or HEAD and a different recorder. Approving a revision that is not a candidate (for example a rejected one) fails with "Contract approval is not a currently available human action: revision N is <status>, not awaiting approval."
- A Contract revision that only carries the human approval of an open Run (a focused-test `--add-scope` extension) now continues that Run instead of replacing it (#1263 item 10). `workflow plan` keeps the Run's Session open, and `enter` reports `"run_transition": "continued"` (text: "Governed Run … continues under revision N; approval carried from revision M (by … at …); no new human approval was recorded"). The Run keeps its id, Session and execution plan digest; the execution state keeps its stage, attempt and history, so a completed pipeline whose candidate changed a test file outside the scope can be recovered with `pipeline recover` once that file is carried in. `run.json` advances to the carried revision and gains two optional keys under schema 1.0: `execution_anchor`, the revision and source the plan, state, StageResults and Attention resolutions stay bound to, and `carried_revisions`, one entry per continuation with the carried-from approval (`revision`, `approved_by`, `approved_at`, `recorded_by`), `scope_added`, `patterns`, `added_by`, `session_id`, `continued_at` and `new_human_approval: false`. Legacy `run.json` files load unchanged. `ExecutionPlan::isBoundToRun()` replaces the revision comparisons at the execution, recovery, manifest and close-readiness sites; stage bundles carry the plan's revision with the carried revision's scope, and `ExecutionBinding` gains `currentContractRevision`. The manifest adds `references.run_continuation`, the Run directory keeps the left revision's Contract snapshot and Recall input under `carried/rev-NNN/`, and a fast-path scope baseline is re-bound rather than captured again. Continuation holds the Contract mutation lock. The implementation snapshot, finish validation and review acknowledgement are bound to the revision and snapshot, so they are gathered again for the grown scope. `enter` refuses the carried revision, before it allocates a Session and leaving `run.json` byte-identical, when the Run was retired or closed, its approval tuple or carried-from revision is not the Run's human-approved revision, its intent differs, it adds a path no focused-test glob committed at the base commit admits, an intermediate revision is not carried from the same approval, or the Run recorded its Learning decision (`workflow plan` then writes an ordinary candidate that needs a human approval). While the Run keeps its Session, it also refuses when the kept execution plan no longer fits: the plan is not bound to the Run, an execution profile other than the plan's is selected for the carried revision, or a human resolution of its pending Attention is recorded but not applied. An Attention card reviewed before the carry is refused with `ATTENTION_RESOLUTION_STALE` once the scope grew, and a re-bound fast-path baseline drops the paths the carry added to the scope. A revision with its own approval, one carrying a newer human approval than the Run's, and a Run whose Session was dropped are still replaced, with a new plan, so the kept-plan refusals never stop them; the replacement's `supersession.json` now records `approval_carried_from_revision` when the replacement only carries an approval.
- Every Contract approval card now names the Contract's base commit, the commit its exported validation starts from. The card subject (and `human_decision.subject`) carries a top-level `base_commit` next to `head_commit`, and the text card prints one line after the goal: `Base commit: <base>` when it equals HEAD, `Base commit: <base> (HEAD is <head>; exported validation starts from the base commit)` when it differs, and `Base commit: none recorded` for a Contract without one (German: `Basis-Commit: …`). Before, a revision that `workflow plan --supersede` let inherit an older base showed no base at all, because #1279 names the base only when a revision moves it; NG-8673324850309425197 r2 was approved that way and its exported validation then ran against pre-fix code. The line reports a fact and changes nothing about approval or how the base is chosen (#1142).
- The Published consumer onboarding CI job now takes one synthetic task through the whole `docs/quick-start.md` path on the released 0.21.3, instead of stopping after `workflow plan` on 0.20.106. It runs `tools/published-consumer-onboarding.sh`, which can also be run locally. The script covers `init scaffold --prefix --agent=claude`, `init host-status`, `setup sync-policy`, `board card create`, `workflow plan`, an approval by a synthetic fixture actor, every stage of the standard pipeline, and the `finish` rounds through to `workflow status` complete. It asserts each step's exit code and `next_action_kind`, never the exact `next_action` wording. Every command's output and exit code go into the uploaded evidence artifact. The approval, reviewer context ids, review observations and Learning follow-up reference are synthetic test values named as such. The job timeout is now 30 minutes (#1343).

### Fixed

- One Run manifest projection now shares one read of the Learning decision across its own checks, as the #1340 entry says: the closed-Run check (`ClosedRunRecord::forRun()`) and the completed-candidate drift check (`WorkflowCloseReadinessInspector::pendingRecoveredExecutionFailure()`) take the projection's reader too. Before, a Run whose verification receipt still bound but whose Learning decision no longer did had its decision read again by the Learning reference, and a completed pipeline read it once more for the drift check. Both methods keep reading the decision themselves when no reader is passed. One method still reads the decision outside the shared reader: when a drift check compares a pipeline's reviewed candidate with the workspace, `ExecutionGateway::observeCandidateDrift()` reads it itself, through `ClosedRunRecord::find()` and again through its own `RunLearningDecisionStore::find()`, so a decision that changes or becomes unreadable during the projection can reach `references.verification` differently from `references.learning` (#1350).
- `docs/execution-runner-boundary.md` now states the validation repair cap in its stage section. Before, that section said a failed pre-review validation always returns to its mutation stage; only the Attention section named the every-third-failure `validation_conflict` exception. It now also states that the human response reaches every later prompt of the mutation stage until that validation passes, never crosses into another Run or Contract revision, and that the bounded command output is untrusted evidence. The retention itself shipped in #1175; new regression tests cover a clarification followed by an ordinary validation failure, repeated clarifications, ordinary failures without another Attention, the hardening repair, consumption on pass, and rejection (`ATTENTION_RESOLUTION_STALE`) of a routed response bound to another Run or Contract revision (#1167).
- `docs/execution-runner-boundary.md` said that no execution profile selection means `manual`; `ExecutionProfileSelectionStore::resolve()` returns `standard` (#1263).

### Tests

- `FocusedTestCoverageClaimTest` covers recording a claim by number and digest, a chained carry, the unchanged extension without claims, every refusal without a written revision including the 256-claim limit, the warning without a carry, a hand-edited claim that fails to decode, the blind-spot review prompt with and without claims, the governed `review blindspots` and `review code` commands and finish's reuse of their report, and the correctness-review stage prompt (#1263).
- `UnreadableSessionRecoveryTest` covers `workflow plan`, `enter` (with and without a Run), the `finish` closeout and `finish --finding` failing on an unreadable Session of the task or of another task, the text output, text-mode `enter` with HTML decision presentation, shell quoting of the rerun command, the close verify gate, that `quick` names no rerun of itself, and that a healthy `enter` and a `finish` before the close with another task's unreadable Session are unchanged (#1263).
- Projector-level tests pin the single Learning decision read (#1350). A test fails when the projection's reader stops memoizing or stops reaching close readiness, the closed-Run check or the completed-candidate drift check. `RunManifestProjector` takes an optional Learning decision finder for this.
- `WorkflowDecisionCardServiceMapTest` classifies every choice id `WorkflowDecisionCardFactory` can project: the `WorkflowHumanDecisionService` method that records it, a choice that records nothing, another owner's command, or a named CLI-only gap (`accept_risk`, `replan`, `retire`, `supersede`). A new choice fails the test until it is classified, so it cannot ship CLI-only unnoticed (#1355).
- `CarriedRunContinuationTest` covers the continuation, the gateway bundle and recovery under the plan revision, invalidation, chained carries, the Session cases, crash retries, the refusals with `run.json` byte-identical and no new Session, newer human approvals, the Learning decision, a stale Attention card, a dropped Session replacing the Run despite a selected profile, and a re-bound fast-path baseline that drops the carried paths. `FocusedTestScopeExtensionTest` now expects a carried revision to continue an open Run, and a dropped Session to replace it (#1263).

## [0.21.3] - 2026-11-29

### Changed

- A Run that `finish` closed is now frozen: a later edit in the owner checkout leaves `workflow status` complete with next action `none`, and `pipeline status` and `pipeline run` report `complete` with next action `none` instead of naming `pipeline recover` or a supersede route. `enter` on a closed Run no longer reopens its Session or starts a superseding receipt, and `workflow close` on it answers `already_closed` with exit 0 without inspecting the workspace again. The Run manifest's new `references.closure` names the closed Run and, as `amendment_action`, the amendment route: a new Contract revision with `workflow plan <task> ... --supersede`, approved like any other, which gets a new Run. The freeze compares persisted records only (`ClosedRunRecord`) and does not apply when the Contract revision or digest changed after close, a newer Run exists, the Run was retired, its Session is no longer done, or the receipt or Learning decision does not bind to the Run id, revision, Contract digest and implementation snapshot; those Runs keep today's checks (#1237).
- Validation guidance (#1208 slice B) compares commands without their leading `NAME=value` environment assignments, so `COMPOSER_ALLOW_SUPERUSER=1 composer ci` satisfies a declared `composer ci`. agent-loop's own `.agent-loop/init.json` now declares `contract.validation` (`prepare`: `composer install --no-interaction --no-progress` or plain `composer install`, `checks`: `composer ci`), so its Contracts get the exit-127 and omitted-check warnings. The GH-1252 Run hit exactly that case before the warning existed (#1330).
- The changelog entry for the `init sync-policy` unreadable-config fix in 0.21.2 understated its reach. `InitConfigLoader` rejecting a top-level JSON list such as `[]` affects everything that fails closed on a config warning, not only `init sync-policy`. `ProjectLayout::recallDocumentManifests()` throws on it, which stops governed Run preparation (`WorkflowRunPreparer`) until the file is fixed, as a JSON syntax error already did. A property name PHP cannot decode into an object (such as one starting with a NUL byte) is now rejected as a whole too; before, the file was half-read without a warning. No code changed after 0.21.2.
- `docs/quick-start.md` now takes one task from `composer require` to a complete governed Run using only `vendor/bin/agent-loop`. It covers setup, `board card create`, `workflow plan`, the one human approval, the `pipeline stage`/`submit`/`run` loop and the `finish` rounds. Before, the Composer section stopped after `workflow plan` and left every later step to the `./docker/agent-loop` examples. The walkthrough is one observed run, `EMAIL-1` in a clean `voku/email-check` checkout on 0.20.112, with its exit codes; `next_action` stays the authority (#1156).

### Fixed

- A Learning Finding that `finish` records no longer calls a validation pass that `finish` reused from the pipeline observed. Its `test_result` evidence said "Observed passed with exit code 0 for implementation …" for every Session validation. For a pass recorded by `agent-loop.finish.reused` it now reads "Reused, not executed: recorded passed with exit code 0 for implementation … by agent-loop.finish.reused." followed by the reuse note that names the pipeline stage, attempt and execution-evidence reference. An executed pass keeps the old wording, and the agent-learning evidence shape is unchanged (#1135).
- A VERIFY card without a Contract (#1156) can now be kept as completed work, as the maintainer decided for #1325. The decision card offers two choices with their exact commands: `keep_completed` runs `agent-loop board card archive <id> --disposition=completed`, and `reopen` runs `agent-loop board card move <id> --to=DOING`, followed by `workflow plan` and its own approval. A card archived with the `completed` disposition (agent-kanban 0.4.10+) reads as `archived_completed` with `next_action: none`; no Contract, Run, validation or receipt is created. Restoring the card brings the question back. An archive with `dropped`, without a disposition, or with an unreadable disposition is never read as completed. `enter` now reports the same `blockers` as `finish`, so both build the same card. Loop requires `voku/agent-kanban` `^0.4.11` (0.4.11 makes `--disposition` usable from the CLI).
- The human decision for a VERIFY card without a Contract (#1156) no longer depends on code sort order: `enter`, `finish` and the manifest pick it wherever it appears among the blocking disagreements, and its action now names the other blockers it outranks (for example `Also blocked by: session.multiple_active.`) instead of hiding them. A new test pins that an ephemeral session on such a card gets the same decision, not a session close (#1325 items 3 and 4).
- A Learning decision bound to an older implementation (a stale Learning binding) stays stale evidence in the `integrity` gate, in the same position, and now gets the same aligned next step as a `standing:` decision: once the current review report is acknowledged (ok/warn), `references.verification.action` and `action_invocation` name the policy's `finish --learning` template; before that they keep `workflow status`. Other `integrity` entries keep `workflow status`. `WorkflowCloseReadiness::firstFailureIsStaleLearningBinding()` identifies the case without matching the reason text. `workflow close --format=json` for a first-failing `learning_authority` gate now names `agent-loop workflow status <task> --format=json` (kind `command`) instead of `none`, and its message no longer tells the actor to run `finish --learning` before the review is acknowledged. The projection reads the blind-spot report once for both the review reference and this guard, and close readiness reads the Learning decision once (#1252).
- `workflow close` for a Run whose first non-waivable failure is a stale Learning binding now names `agent-loop workflow status <task> --format=json` (kind `command`) and says that a named actor must record the Learning decision again, instead of `next_action: none` (kind `host_work`) and the generic stale-evidence message; other stale integrity evidence keeps the generic result. `WorkflowCloseReadiness` identifies the stale binding by its recorded position (`staleLearningBindingPosition`, read through `staleLearningBinding()`), so another integrity entry with the same text is never taken for it, and one Run manifest projection reads the Learning decision once: close readiness (`WorkflowCloseReadinessInspector::inspect()` takes an optional reader) and the Learning reference share one read, and an unreadable decision is still reported by both (#1340).

### Tests

- Close-readiness tests pin the stale-binding alignment: acknowledged and unacknowledged review, the observed template variant (`<findings_recorded|follow_up_required>`) at the verification reference, a stale-validation `integrity` entry ahead of the binding that keeps `workflow status`, and the `workflow close --format=json` output for `learning_authority`. Ten deliberate mutations of the projector guard, the typed readiness check, the inspector and `workflow close` are each caught (#1252).
- Close-readiness tests pin the #1340 follow-ups: `workflow close` JSON and text output for a first-failing stale Learning binding and the generic result when other stale integrity evidence comes first, a legacy Learning decision without an evidence boundary whose verification action matches the policy's `finish --learning` template once the review is acknowledged, position-based identification of the stale binding next to an identical integrity entry and behind a failed validation, close readiness using the caller's decision reader exactly once, and an unreadable decision reported by both the verification and the Learning reference (#1340).

## [0.21.2] - 2026-11-29

### Added

- The completion-protocol template of a review stage (role capability `review` or `architecture-review`, the same predicate `ExecutionStageResultAuthority` uses to accept observations) now shows an `observations` list, and the review instruction names it next to `--observation` (#1120). A marker-driven reviewer, as under agent-loop-runner, therefore gets one instruction for recording non-blocking findings so that finish can route them to Learning. Before, the instruction named only `--observation` on `pipeline submit` while the marker template had no place for them. Other stages keep the four-field template. A Runner-driven review needs agent-loop-runner 0.1.14 or later; earlier Runner versions refuse the extra key.
- `CONTRIBUTING.md` describes issue-first contributions. You agree on the intent in an issue. A Contract is then published back to that issue, and a named human approves it through `workflow approve`; an issue comment, label or reaction is not approval. The pull request links the evidence. The section also says which `.agent-loop/` evidence is durable and when to commit it. That covers this repository's ignore policy, the narrower default from `init scaffold`, which files are recovery checkpoints, private or local, and how to stage files safely. The feature-request issue template now asks for the problem, the observed and expected behaviour, evidence, non-goals, acceptance evidence and open decisions. `docs/dogfood/2026-11-29-issue-first-pilot-gh-1184.md` reports the GH-1184 pilot: its lineage, its review rework, what it did not show, and how its evidence retention went (#1171, #1142 item 11).
- A rejected Contract revision can now be retired, so a rejection is no longer a dead end (#1241). `workflow retire <task> --revision <rejected-revision> --status abandoned --reason <text> --by <actor> [--recorded-by <actor>]` calls the new `TaskContractStore::retireRejected()`, which writes `retired_by`, `retired_at`, `retirement_reason` and, when given, `retirement_recorded_by` onto the rejected `contract.json` under the Contract mutation lock and keeps the rejection fields unchanged. It needs no governed Run and creates none. When a Run for an older revision is still open (neither retired nor closed), the same call records that Run's ordinary retirement too; the Run retirement schema is unchanged. The run manifest projects `references.retirement` with `scope: contract`, `contract_revision`, `status: abandoned`, `reason`, `retired_by`, `retired_at`, `recorded_by` and `run_id`, and the policy reports `retired` with next action `none` when that revision is the current one, so `workflow status --expect retired` exits 0 and `enter` and `finish` report `retired`. Before, `workflow retire` refused a task without a Run ("Only a governed Run can be retired"), and retiring the open revision-1 Run under a rejected revision 2 left the task blocked. Retirement is final: `workflow plan --supersede` is refused afterwards, with or without `--replan-rejected`. The store refuses, without writing, a change request (it points to `workflow plan --supersede`), a candidate or approved revision, a `--revision` that is not the current one, an already retired revision (naming who retired it and when), `--status superseded`, a `standing:` actor or recorder and an empty reason; Contract decode refuses retirement fields on anything but a rejected, not change-requested revision. The `contract_rejection` card now offers `retire` with that exact `--revision` command for every rejected revision not yet retired, with or without a Run, instead of the plain `workflow retire` command it offered only while a Run was open; its subject adds `contract_retirable`, and the decision advice lists `retire`. `workflow retire` without `--revision` is unchanged except that `--recorded-by` is refused there and its no-Run refusal names `--revision`.

### Changed

- `finish` keeps "once one command executes, the rest execute" across calls: a current pass that `finish` itself executed on the snapshot, for example before an interrupted `finish`, disables reuse for the remaining commands, so they execute instead of reusing a pre-review pass. Passes that `finish` reused or that another actor recorded leave reuse enabled (#1135).
- `setup doctor` and the host capability matrix report Claude `session-bootstrap` and `subagent-bootstrap` as `supported` (`adapter-declared;live-runtime-verified`) when the detected Claude Code version is exactly 2.1.287. The claim rests only on the step "Prove Claude SessionStart and SubagentStart hook context" in `.github/workflows/claude-runtime-proof.yml` (#819), gated by `tools/Dogfood/claude-runtime-proof-analyze.py` in the following step, cited as run `46238739502` on `main` at `8d24d316`: a fresh non-interactive `claude -p` startup request carries the projected SessionStart context exactly once, and a native foreground Agent child request of a fresh `claude -p` session carries the projected SubagentStart context exactly once. Any other or undetected version stays `degraded`. The mechanism text and `docs/architecture/first-party-capability-matrix.md` separate repository projection (adapter-declared), host consumption (verified for 2.1.287) and runtime enforcement (none claimed). SessionStart and SubagentStart registered together (the proof registers each alone), SessionStart `resume`, `clear`, `compact` and `fork`, Agent children of resumed, cleared or compacted sessions, interactive sessions and workspace trust, and MCP authority are stated as unverified, subagent read-only enforcement stays `unsupported`, and `repository-hooks` stays `degraded` (#623).
- `finish` no longer re-executes a declared validation command that `verify` already covered on the same candidate. After this Run's execution pipeline completed with a `verify` PASS, `finish` records the command as passed without executing it when the owner checkout still holds that candidate with nothing outside the approved scope and the pre-review `validation_identity` receipt for the command still matches the identity observed now (#1135). The Session evidence note says `reused, not executed: …` and names the receipt. A changed candidate, a foreign file, changed Git metadata or dependencies, a missing receipt, an incomplete pipeline or a Run without `verify` executes as before, and once one command executes the rest execute. After `finish` recorded a failure on the current snapshot, `finish --revalidate` executes again and never replaces that failure by reuse. A reused pass is recorded with `recorded_by: agent-loop.finish.reused` and no duration, and `workflow report` (text and a `reused` field per JSON validation row), the human review page and close readiness show it as `reused, not executed` instead of an execution at finish time; the agent-ui audit trail does not distinguish it yet. Accepted risk: the pre-review pass can then be the only execution in the Run, and the time between `verify` and `finish` is unbounded. On the GH-1135 Run, `finish` re-ran `composer ci` for about 276 s right after `verify` reused it.

### Fixed

- `enter` no longer offers a fresh PLAN for a default-topology board card in `VERIFY` when the checkout holds no Contract and no governed Run for the task. Before, such a card (anti-xss `ANTIXSS-1`: `Lane: VERIFY`, `Status: Verified`, no tracked Contract or Run) got the ordinary `workflow plan` template, so a host following `next_action` re-planned finished work. The manifest now reports the `board.completed_without_governance_evidence` disagreement, state `blocked` and `decision_required` without an invocation: the missing Contract, Run and verification receipt are reported as missing and nothing is reconstructed. A human keeps the card as completed work, or reopens it by moving the card back to `DOING` and planning a Contract that needs its own approval. New work without a Contract still routes to PLAN (#1156).
- `init sync-policy` now says when `.agent-loop/init.json` cannot be read (`[WARN] setup config: invalid JSON`: a JSON syntax error, or a top-level value that is not an object). It still projects the default publication deny rules, but before, it did so silently, so a project whose `host_policy.publication: host_managed` waiver sat in a broken file was never told why the deny rules came back. `HostPolicyProjector::publicationWaiverWarnings()` passes on that loader warning next to the `host_policy` ones. `InitConfigLoader` now also rejects a top-level JSON list such as `[]` or `[{...}]` with that warning; before, it read a list as an empty config without a warning, which silently ignored a waiver wrapped in a list. `{}` still reads as an empty config.
- A persisted Learning decision signed by the reserved `standing:` actor is now its own close-readiness gate, `learning_authority`, instead of a generic `integrity` entry. Such an actor never had authority, so the decision is an authority violation, not stale evidence that a refresh could make current. The entry keeps the position the `integrity` entry had: behind failed validation and a pending pipeline stage, ahead of a pipeline that has not started. With that gate first and the current review report acknowledged (the precondition of `finish --learning`), `references.verification.action` and `action_invocation` now name the same `finish --learning` template as the policy next action; before, they named `workflow status` (#1252). Before the acknowledgement they keep `workflow status`, and the policy routes the acknowledgement first, as for other non-waivable entries. `workflow close` names the authority violation instead of "stale post-execution evidence". Learning's owner store already archives the reserved decision when a named actor records one at the same evidence boundary.

### Tests

- CI now fails when a released CHANGELOG section differs from its tag. `tools/verify-released-changelog.php` compares everything from the newest tagged version heading to the end of the file with `CHANGELOG.md` at that tag, so an entry that Git merged into an already released section (four times on 2026-11-29) is caught before merge. Untagged release-prep sections are skipped.
- The Docker image smoke workflow now runs `docker/test-dotfiles-profile.sh` inside the agent-loop image through the entrypoint (`--exec`), and the script checks that the bundled agent-dotfiles helpers survive an `sh -c 'exec bash …'` hop, where a POSIX shell drops exported Bash functions. Before, the script was never run in CI and crossed only Bash-to-Bash boundaries, so it could not detect a lost restore loop. On every run a negative control mounts a copy of `docker/container-bash-env.sh` without that restore loop and requires the check to fail at the `sh` boundary (#1305).
- `CloseReadinessPipelineCompletionTest` can now fail on its first phase. The candidate is adopted and a blind-spot report is prepared while the verify stage is still pending, so the stale validation could be reconciled at that point. Before, the base pass was still current there, and `finish` would not have re-run it either way. A stale Learning binding with a not-started pipeline now pins the exact policy next action. The reserved-actor fixture records the decision through agent-learning and rewrites only `decided_by`, instead of hand-writing the whole private JSON. Each tightened assertion was checked by a deliberate mutation of the inspector, projector, `finish` reconciliation or `workflow close` (12 mutations, all caught); the old first phase let two of them pass (#1252).

## [0.21.1] - 2026-11-29

### Added

- `voku\AgentLoop\Execution\StageResultRejected` (extends `RuntimeException`) marks agent-loop's definitive refusal of one submitted stage result (#1120). `ExecutionStageResultAuthority` throws it for its refusal codes (`EVIDENCE_MISMATCH`, `MISSING_EVIDENCE`, `STALE_EVIDENCE`, `STALE_CANDIDATE`, `CANDIDATE_MISMATCH`, `MISSING_CONTEXT_EVIDENCE`, `CONTEXT_REUSE_FORBIDDEN`). `ExecutionStateStore::accept()` throws it for a conflicting duplicate submission, `STALE_STAGE_RESULT` and a stage-binding mismatch. Messages and codes are unchanged, and handlers that catch `RuntimeException` keep working. Operational failures stay plain `RuntimeException`. These include I/O, an unreadable Contract or evidence, locks, and every case where the authority cannot run or read git for the check: the repository root cannot be resolved, `git` cannot be started or read, or a candidate tree or artifact blob cannot be found. agent-loop cannot tell those apart from a broken checkout, so they are never treated as a definitive refusal. So do state conditions, such as an open Attention or a completed plan, and every refusal of an evidence claim. A consumer such as agent-loop-runner can therefore give up a persisted result only when agent-loop has actually refused it, and never on a transient failure.
- The Run manifest has an `execution_plan` reference that names the pipeline stages `finish` will require. A plan bound to the current Run gives `state: prepared`, with its `profile`, `stages` and `digest`. It also has `pipeline`, the progress of its bound execution state: `not_started`; `in_progress` or `waiting_for_attention`, each with `current_stage`; `complete`; or `stale`. Before a Run exists, `selected` reports the selected profile's first-party stages. A Run without a plan gives `legacy_run`, and other cases give `stale`, `invalid` or `none`. While that pipeline has not started or is still pending, the post-approval host work in `enter`, `workflow status` and the manifest names the stages, for example `… through the standard execution pipeline, whose stages finish requires to complete: investigate, build, pre-review-validation, correctness-review, blindspot-review, verify (agent-loop pipeline status <task> --format=json names the current stage) before calling agent-loop finish <task>`. Once the pipeline is complete, the host work says so instead. For the `manual` profile it says that no independent pipeline stages are required. In every other case the sentence is unchanged. Text and JSON carry the same sentence. A pending stage still routes to `pipeline status` first, as before (#1142 item 3).

## [0.21.0] - 2026-11-29

This release has a breaking change: the decision-advice integration is removed (see Removed). `human_decision.recommendation` and `agent-loop decision route` no longer exist.

### Added

- Validation guidance before approval (#1208 slice B, #1142 item 7). `.agent-loop/init.json` `contract.validation` can declare `prepare` (the commands that provide ignored dependencies, such as `composer install`) and `checks` (the project's own checks, such as `composer ci`). `workflow plan`, `quick` and the approval card (`subject.validation_guidance`, read as committed at the Contract's base commit) report:
  - a declared check the Contract omits;
  - an entry that runs an executable from a Git-ignored path with no declared preparation before it, which would exit 127 when a Run validates a tracked-files export (the GH-1208-MAP-SCOPE failure);
  - an entry that does not start with a runnable command (not on this machine's `PATH`, not a shell builtin, not an existing file), such as the prose validation entry in that same Contract.

  These are warnings only: nothing is executed, refused or approved because of them, and the approval card prints the section only when guidance is declared or a finding exists. Commands match exactly after trimming.

### Changed

- `quick` without `--verify` no longer validates a non-PHP file with `git status --porcelain`, which proves nothing about the change (#1142 item 14). It uses the project's declared `contract.validation.checks`, as committed at HEAD. When none are declared it uses a JSON parse check for `.json`, which a deleted file passes. A file the base commit tracks gets `git diff --check <base-commit> -- <file>` with git's whitespace rules switched off, so it fails only on left-over conflict markers. A file the base commit does not track gets a scan for an opening or closing conflict-marker line. PHP files keep `php -l`, and an explicit `--verify` still wins.
- `verify` reuse of a pre-review pass (#1135) now also falls back to executing a command when Git metadata changed between the stages: the identity binds HEAD, the index entries, the refs and the local Git configuration, so `git diff --exit-code` or a changelog check against a ref runs again after a commit, `git add`, fetch or branch update. A pre-review command records its identity receipt only when the identity is the same before and after it ran, so a tracked board card or dependency manifest that changed during the command is not recorded as read. `php`, `composer`, `node` and `npm` are resolved from the workspace, the way the declared command resolves them, instead of from Loop's working directory (#1135).
- The Composer package description says which problem agent-loop solves (each task held to an approved Contract, deterministic validation and independent review) instead of listing its internal subsystems (#1155).

### Removed

- The optional decision-advice integration and the runtime dependency on `voku/agent-decision`. It shipped before any benefit was shown, and the real-provider value experiment it waited for was never run (agent-decision#4, retired as not planned; this is not a finding that it has no value). Removed: `human_decision.recommendation` from every human-decision JSON projection; the "Advisory decision recommendation" block in the Contract approval text and the "Advisory recommendation" lines in the front door and HTML hand-off; the `agent-loop decision route` command; and the experiment's CI workflow (`decision-model-proof.yml`), the routing-0a step of `codex-runtime-proof.yml`, and their tools and tests. Decision cards, their choices, commands and authority are unchanged. A host that read `recommendation` now finds no such key. An `.agent-loop/init.json` that still sets `interaction.decision_advice` keeps loading; the key is ignored. `voku/agent-decision` remains a standalone package (#646).

### Fixed

- Candidate drift recovery covers more cases. A separate candidate worktree that changed paths outside the approved scope now reports the drift kind `changed_outside_scope` in `pipeline status`, `pipeline run` and the shared close-gate guidance, lists those paths and names no `pipeline recover` (which would refuse them); the host work says to revert those paths in that worktree or supersede the Contract with `workflow plan <task> --by <actor> --supersede --add-scope <path>`. Before, such a worktree reported `changed` and named a recovery bound to fail. `reverts_reviewed_paths` host work now also names the exact `agent-loop pipeline recover <task> --candidate <observed>` command (with `--workspace` when one was compared) for an intended revert; `next_action_kind` stays `host_work`. When the governed base commit is no longer in the repository, the close-readiness detail names that commit and `git fetch origin <commit>`; close still blocks. New tests also pin that an edit at `verify` with pending Attention waits for the Attention instead of naming recovery, and that a recovery followed by build, fresh correctness and blind-spot reviews and `verify` completes and passes the `execution_review` gate (#1237).
- `TaskContractStore` also refuses `<cmd>` as a validation command. The agent-loop-l2-context skill's plan template (`--validation '<cmd>'`) emits that placeholder, and the #1265 guard accepted it (#1082 post-closure correction).
- The approval card's text now prints each committed `contract.focused_test_paths` glob on one line with control and format characters escaped, so a glob holding a line break or an ESC byte can no longer add lines to the card or reach the approver's terminal; JSON keeps the glob as committed. The task-start skill and `docs/workflow/humans.md` now say that a matching focused-test addition carries the approval only when the Run lifecycle allows it (`standard` profile, Run neither retired nor closed) and that the agent decides from the `workflow plan` result (`approval.state: "carried"` routes to `enter`, any other result to `decision_required`), instead of promising the carry from matching file names alone (#1263).

## [0.20.113] - 2026-11-29

### Added

- The Contract approval card lists the `contract.focused_test_paths` globs committed at the Contract base commit as `subject.focused_test_paths` (`base_commit`, `patterns`, `warnings`, `summary`), in JSON and text, English and German, or says that none are configured; these are the files that may join later without a new approval. Run manifest, `workflow status`, `workflow report` and `workflow transparency` add `approval_carried_from_revision` (null for a revision approved itself) and print "carried from revision N" next to a carried approval. `workflow plan` now prints the committed `contract.focused_test_paths` warnings (for example `**/*.php` kept or `**/*.*` ignored) on both the carried and the candidate path. The task-start skill no longer says `--add-scope` always creates an unapproved revision (#1263).

### Changed

- `workflow reject` now says the task stays blocked until a named human decides to re-plan it, and prints the `workflow plan <task> --supersede --replan-rejected <revision> --by <named-human> ...` command. Before, it said "revise the Contract before continuing", which since #1241 told an agent to do what the owner refuses (#1277).
- `verify` no longer re-executes a declared validation command that this Run's latest candidate validation (`pre-review-validation`, or `pre-independent-validation` in hardened plans) already passed in place on the same candidate, whole tree and environment. Only read-only reviews run in between, yet every standard Run executed the full validation twice: in AmysEcho 8 of 8 such Runs (about 129 s each), and in agent-loop Runs about 230–290 s per `composer ci`. The pass records a `validation_identity` receipt per command, binding the command, the whole-tree observation, the tracked state-root files except `runs/` (for example board cards that a project's tests read), the `vendor/composer/installed.json` and `node_modules/.package-lock.json` digests, and the `php` (version and extensions), `node`, `composer` and `npm` that a command resolves on `PATH`. `verify` reuses a command only when the receipt that it recomputes exists, both runs were in place in the owner checkout (no export, no candidate worktree), and every earlier command was reused too. A reused command is recorded as `reused_validation` evidence and as `[REUSED] …` in the summary, never as executed; a considered command that executes says why it was not reused, and stage-result acceptance re-checks it against its receipt. Anything unknown, changed or missing executes as before. The consistency check always runs, and `finish` is unchanged. Accepted risk: a pass is no longer re-run as a flakiness check, and other ignored or untracked files, files outside the checkout, environment variables and system packages are not covered; `docs/execution-runner-boundary.md` lists them (#1135).
- `enter --target` classifies an ambiguous target by agent-map's typed `AmbiguousTargetException` instead of matching the message prefix "… target is ambiguous: ". Loop's own function, type and property lookups now throw the same exception. The `target_ambiguous` and `target_unresolved` reasons and their `detail` text are unchanged (#1212 item 5).

### Fixed

- `enter` now refuses to prepare a Run when the board fails the check `verify --task-id` runs: the task's own card and board-wide policy. A card that `verify` would reject, for example a READY card written by hand without its Agent Task Brief, used to pass `enter`, `build` and both fresh reviews, and stopped the Run only at `verify`, after the candidate was frozen and reviewed. Board state is outside the candidate's scope, so the builder cannot repair it. A human fixes the card and runs `enter` again; no Run is created before that. With `--format=json` the refusal is the `enter.preparation_failed` disagreement carrying the `[FAIL] board:` lines. `quick` runs the same check before it creates its Contract, so a refusal leaves nothing behind. `verify` still checks the board for a card that breaks during the Run, including drift from enter's own lane sync under a custom `requiredFieldsByLane` (#1233).
- Escalating a `quick` task with `workflow plan --supersede` now leaves the fast path (#1296). A superseding revision that does not restate its tags used to keep `fast_path`, `micro_task` and `surgical`, so `finish` kept refusing with "Fast-path line limit exceeded" after the full standard pipeline. Such a revision now drops those three tags and keeps any others; an explicit `--tag fast_path` keeps the fast path. The fast-path refusals name that command. The revision delta compares `tags`, so a tags-only revision lists the change in the approval card instead of "No Contract field changed".
- `workflow plan` refuses an operating prompt selection that its declared manifest cannot resolve, such as an unknown id or a missing required argument, before it writes the Contract. The refusal carries Recall's own reason (`OperatingPromptCatalog::validate()`) and says that no Contract was written; a missing or malformed manifest is refused the same way. Before, the Contract was written and could be approved, and only `enter` refused it afterwards. Plan checks the same trimmed, root-joined manifest path that `enter` resolves. Prompts carried unchanged by `--supersede` are not re-checked, and `enter` still reports a selection that a later manifest change broke (#1082).
- A configured `paths.*` root can no longer forge a line in `setup status` or `setup validate`. `setup status` printed the skills, subagents, hooks and tools roots raw, and `setup validate` the skills, subagents, Codex hooks and Claude hooks roots, so a `paths.skills_root` of `sk\n[OK] forged skills` printed its own `[OK]` line. Each printed root now goes through `InitConfigLoader::oneLine()`, which escapes newlines, carriage returns and format characters such as U+202E visibly. The path values and their resolution are unchanged, and ordinary roots print as before (#1225).
- Loop requires agent-map `^0.25.4`, so `agent-map changed` works in a linked Git worktree or submodule checkout instead of refusing it because `.git` is a file there (voku/agent-map#223). The installed-consumer workflows check out and assert the 0.25.4 tag.
- `pipeline run --format=json` now carries the same `status` field as `pipeline status` (`candidate_changed`, `complete`, `waiting_for_attention`, `in_progress`). Before, a changed candidate was visible in its JSON only through `workspace_candidate`, and only when the change could be recovered; drift that cannot be recovered (awaiting adoption, foreign files, after Learning, reverted paths) showed only in the text output. A bare `pipeline run` at `verify` without `--workspace` still fails with `CANDIDATE_MISMATCH` when the owner checkout does not hold the reviewed candidate, but the message now names `--workspace <that worktree>` and `pipeline status <task> --workspace .`. Candidate drift is observed once per `pipeline status` or `pipeline run` call instead of twice. The 0.20.110 entry and `docs/workflow/lifecycle.md` said `pipeline run` reports `candidate_changed`, which its JSON did not (#1237).
- Carried focused-test approvals (#1223) are more robust. A carried revision refused as the successor of a retired or closed Run is now refused by `enter` before it starts a Session, so a retried `enter` repeats the same human-approval refusal. Before, the first attempt left an active Session behind and the retry failed with "a different active Session". A `focused_test_paths` glob no longer lets `*` or `**` stand for an empty, `.` or `..` segment, so `tests/**/*Test.php` no longer matches `tests/../src/FooTest.php`, and `TaskContractStore::carryApprovalForFocusedTests()` throws `InvalidArgumentException` for an addition that is not a normalized repository-relative path instead of trusting its caller; `workflow plan` and the store share one `TaskContractStore::normalizeScopePath()`. A corrupt or unreadable Run, retirement, verification receipt or execution-profile file now makes `workflow plan --add-scope` write an ordinary candidate revision that needs `workflow approve`, with a `[WARN] workflow plan: approval was not carried …` line (and a `warnings` entry in JSON) naming the file, instead of failing the command. `workflow approve` on a carried revision now reports status `approval_carried`, notes that no approval was recorded, and still writes nothing; a genuinely approved revision still reports `already_approved` (#1263).
- The setup wizard now offers a repair for an invalid `prompting.language` in `.agent-loop/init.json` (for example `"de_DE"`). The question reports the built-in default as current, and a change was only proposed when the answer differed from it, so `keep` and `recommended` proposed nothing and the invalid tag stayed in the file. Any answer now proposes a `prompting.language` change whose `before` is the stored value, with a `manual_review` fragment as `apply`, the same as an invalid `map.languages` declaration (`setup apply` refuses while init.json has that warning). A version 1 answers file whose `personal.language` is `{"action": "skip"}` no longer gets the "sets personal.language" warning, since a skip sets nothing (#1217).
- `setup wizard --next` no longer labels `keep` as "No change." for an invalid stored `prompting.language`. Keeping the built-in default now repairs init.json (see above), so the step's `keep` action carries the question's consequence, as `recommended` already did; a valid stored language that is kept still says "No change." (#1217).
- Contract decode errors escape the stored value they quote: an unsupported `status`, an unusable `scope_extension` glob, an extended path that matches none of its patterns, and an acceptance observation's criterion or command. A tampered or corrupted Contract file can no longer put a newline or format character into the message and start a forged output line. The escaping is `InitConfigLoader::untrustedValue()`, the one #1261 uses for config warnings; literal text is unchanged and values over 160 characters are cut with a marker (#1225).
- A Contract revision that only moves the base commit no longer says "No Contract field changed" (#1279). The revision delta now compares `base_commit`: the approval card's `why_now.changes` and the text card name the previous and current base commit (`base_commit_change` in `revision_delta`), in English and German. Authority, choices and commands are unchanged.
- A configured `paths.*` root can no longer forge a line in `setup doctor`, `setup sync-tools`, `setup sync-hooks` or `setup sync-subagents`. `setup doctor` printed the skills, subagents, Codex hooks and tools roots raw in its `skills-root:` … `tools-root:` lines and the skills root in its `Skills:` line; `setup sync-tools` the tools root in `Tool project root is missing:` and `[WARN] sync tools: no tool projects found under`; `setup sync-hooks` the Claude or Codex hooks root in `[WARN] sync hooks: no hooks found under`; and `setup sync-subagents` the subagents root in `[WARN] sync subagents: no subagents found under`. A root such as `s\n[OK] forged s` therefore printed its own `[OK]` line. These printed roots now go through `InitConfigLoader::oneLine()`. Only these lines changed: the doctor diagnostic `facts` (`path`) keep the raw root, path values and their resolution are unchanged, and file and directory names read from disk, host target roots and the explicit `--subagents-root` paths in the `setup sync-subagents` "unable to read source root" and "duplicate subagent file" errors are still printed raw. Ordinary roots print as before (#1225).

### Dependencies

- The locked `voku/portable-utf8` is 6.1.2.

### Tests

- Close-readiness ordering now has regression coverage for the cases the #1240 and #1252 changes left implicit: a stale Learning binding alone, a stale execution plan or state, the `manual` profile, the deterministic `verify` stage, `validation_conflict` Attention with passed and with failed session validation, and a persisted `standing:` Learning decision behind a pending stage and without a pipeline. Further tests pin that the projected verification action equals the policy next action for a recovered and for a not-started pipeline, and that `finish` on a real pipeline routes a pending `verify` stage to `pipeline status`, then records fresh validation evidence for the current implementation snapshot once the stage completes and the candidate is adopted (#1252).

## [0.20.112] - 2026-11-29

### Changed

- A Contract rejection now stops autonomous continuation (#1241). Before, `workflow reject` and `workflow request-changes` both routed to the same agent-fillable `workflow plan --supersede` template, so a host that obeyed `next_action` re-planned work a human had just declined, contrary to `docs/workflow/humans.md` ("decline and leave the task blocked").
  - After a change request, nothing changes: the next action is still that template, and the new revision still needs its own approval.
  - After a rejection (including records without `rejection_kind`, which already decode as a rejection), the next action is `decision_required` with no invocation and no mutation authority. A new `contract_rejection` decision projects the rejected revision, `rejected_by`, `rejected_at` and the reason. Its card offers re-planning, keeping the task blocked and, only when a governed Run exists that was neither retired nor closed, `workflow retire`. `references.contract` now carries `rejection_kind`.
  - Re-planning needs the human's explicit decision for that exact revision: `workflow plan <task> --supersede --replan-rejected <revision> --by <human> ...`. `TaskContractStore::revise()` enforces it under the mutation lock for every caller, including plain `plan`, `--supersede`, `--add-scope` and direct API callers (new trailing `replanRejectedRevision` parameter). A missing, stale or mismatched revision, or the flag on a Contract that was not rejected, is refused and writes nothing; `workflow plan --format=json` reports a refused re-plan as `decision_required`, like `status` and `enter`. The result is an unapproved candidate; the rejected revision stays in history. The binding makes re-planning a deliberate, exact-revision step and refuses stale or blind attempts; it does not prove a human made the decision, since `--by` remains self-asserted attribution and the refusal names the command. Existing `revise()` callers that re-plan after a rejection now get a `RuntimeException` with code `TaskContractStore::REPLANNING_REQUIRES_HUMAN_DECISION`; voku/agent-ui's "Revise Contract" form is one and needs a follow-up before it consumes this release.
  - The approval card's "Reject" choice now says the task stays blocked until a human decides to re-plan it.

- Setup subcommands use the canonical `setup` name in their own output (#1217 item 1): `[FAIL]`/`[OK]` lines such as `[FAIL] setup scaffold: …`, `[WARN] setup config: …` warnings from `.agent-loop/init.json`, command headers (`agent-loop setup status`), argument errors, and the next-step commands they emit (`vendor/bin/agent-loop setup install-assets …`, `setup sync-githooks …`, `setup host-status …`). Before, only the help text followed the invoked name and about 140 messages still said `init`. `agent-loop init` stays an identical alias, and help keeps naming the command it was invoked as. A host that matched the literal `init` prefix in these messages must match `setup`.

### Added

- Contract approval cards show the declared behavior and acceptance criteria, both the previous and the current declaration, with attribution marked self-asserted. When the owner's note conflicts with unchanged criteria, the card tells the host to pause and ask; it infers no intent or approval (#1191, #1185).
- The approval decision card explains the standard and surgical review obligations and when the execution profile can still be chosen, and the JSON projects the current selection and the existing selection command until a governed Run exists. The canonical next action and the standard default are unchanged (#1160).
- `post_commit.checks` in `.agent-loop/githooks.json`, run by a new managed `post-commit` wrapper through `agent-loop githooks post-commit`. Each check runs once after the commit is recorded. A failure is reported as `[WARN]` and never fails the hook, because the commit cannot be undone. Per-file checks are refused because there is no staged file list. An invalid `post_commit` entry is reported only by the post-commit hook, so it never blocks `pre-commit` or `commit-msg`. Trust is required only by the hook that runs the checks. A project's own unmanaged `.githooks/post-commit` is kept on sync with a `[WARN]`; only `--force` replaces it. `init status` warns when declared `post_commit` checks cannot run, because the managed hook is missing or is the project's own, and when the `post_commit` entry is invalid. A project without `post_commit` pays nothing: the wrapper exits before starting `agent-loop` (#1236).
- Focused test files can join an approved Contract without a new human approval, when a project opts in. `.agent-loop/init.json` `contract.focused_test_paths` lists globs: `*` within one segment, a whole `**` segment for any number of directories, nothing else special, and patterns naming every file are ignored with a warning. When every `workflow plan --supersede --add-scope` path is a file matching one of them, the new revision is written approved with the earlier `approved_by`/`approved_at`, `approval_carried_from_revision` and `scope_extension` (paths, matching globs, `added_by`), and `workflow plan` routes to `enter` instead of `workflow approve`. The globs come from `init.json` as committed at the Contract's base commit, so an uncommitted or later pattern cannot approve itself. Each added path is approved as one file: an existing directory never qualifies, and `ImplementationSnapshot` refuses a directory created at such a path later, so validation and `finish` cannot pass with one. Chained carries keep listing every file added since the human approval, and the next human approval card compares with the last human-approved revision, so it still shows them. A file name that is only a wildcard and an extension (`**/*.php`) is kept with a warning, and `**/*.*` is ignored. A revision with a non-`standard` execution profile selection is never carried, because that selection binds to the revision and the replacement Run would silently use `standard`; neither is one whose Run a human retired or that was closed, so a carry cannot reopen a task, and `GovernedRunStore::prepare()` refuses a carried revision as the successor of a Run that was retired or closed after the carry. A carried revision runs no `approve` workflow hook. Inconsistent carried-approval metadata fails closed on read. Before, adding one test file, for example `tests/HostFrontDoorCommandTest.php` in GH-1185, cost a human approval. The list is empty by default; without it nothing changes. The Run still restarts after such a revision (#1223).

### Fixed

- A validation diagnostic survives a failing command whose output holds invalid UTF-8. `ValidationDiagnosticStore::record()` substitutes invalid sequences with U+FFFD instead of throwing a `JsonException`, which lost the diagnostic that explains the failure; valid UTF-8 is written unchanged (#1270).
- A Contract can no longer be written with an unfilled template placeholder as a validation command: `TaskContractStore` refuses a value that is exactly `<goal>`, `<validation>` or `...` on create, revise, supersede and the focused-test carry, before anything is written. A command that merely contains one of them stays valid, and historical Contracts still load (#1265, #1082).
- Map scope: a literal backslash in a POSIX project-root name is no longer normalized as a path separator (separators are normalized on Windows only), and governed readiness no longer counts an index whose recorded backend languages differ from the project's declared languages, such as a PHP-only index for a TypeScript scope, as coverage (#1256).
- `init scaffold` (and `setup scaffold`) no longer ends with `map build --paths=src,tests` and `map search-index build`, and without `--agent` no longer says agent-map must be built "before workflow approve". The projected router says not to pre-build Map/Search, and `enter` already builds or refreshes the map itself for the approved scope (its PHP files, plus any declared `map.paths` and `map.languages`), naming a repair only when that fails; ranked Search stays optional and a missing index is reported as the `enter.ranked_search_unavailable` warning. In a clean `voku/arrayy` consumer the two lines were the only scaffold output contradicting the router it had just installed (#1156).
- A pipeline stopped by Attention now gets its own decision card. When `verify` failed for a reason other than validation, for example board drift, the card used to be the pending Learning disposition: `why_now` said the reviews recorded observations, the choices were Learning dispositions, and only a trailing `gate_action` choice resolved the real blocker. A `workflow attention --resolve` gate now always projects an `execution_attention` card, or the generic card when the Attention state is unreadable or names another Attention, never a review or Learning card. The card names the stopped stage, the Attention kind and the stage that resolving resumes, using the same routing as `resolveAttention()`. A clarification offers "answer, then resolve" with a `--response "<answer>"` template, review or validation rework says resolving returns to the repair stage, and a stage failure says to fix the cause first. Failing `[FAIL]` lines become card text only for a deterministic stage, and only up to the first validation-failure label, because the command output tail that follows comes from the candidate. An agent stage's message stays untrusted data in `subject.message`, marked by `message_source`. An unreadable Attention state is named as a blocker on the generic card. `pipeline status`, `pipeline run`, stage submit and resolve with `--format=json` now attach `human_decision` whenever they report `decision_required`, the same projection `enter` and `finish` attach (#1234).
- `references.verification.action` and `action_invocation` now name `agent-loop pipeline status <task> --format=json` when the blocking gate is an execution pipeline that can still advance (not started, at a stage, or waiting for Attention, recovered or not), the same command as the policy next action. Before, they named `workflow status`, an extra hop for a consumer that followed the reference (#1252).
- The #1240 ordering also applies to `finish` and `workflow close`: while an ordinary pipeline has a current stage or pending Attention, both route to the pipeline instead of re-running validation for stale evidence, as they already did for a recovered pipeline. When the implementation snapshot cannot be captured, an ordinary in-progress pipeline is now reported as the `execution_review` blocker too, not only a recovered one (#1252).
- `workflow status` now routes to `agent-loop pipeline status <task>` while an execution pipeline has a current stage or pending Attention, even when the Run also has stale validation or review evidence. Before, the close-readiness gate listed those `integrity` failures ahead of an ordinary pipeline's stage, so the projected next action fell through to the generic "perform the approved host-native implementation" sentence while `pipeline status` named the next stage. The integrity failures stay listed behind the stage; a pipeline that has not started and a failed validation keep their earlier order (#1240).
- A configured `recall.document_manifests` path or an unsupported `runtime.container` key can no longer forge a line in command output. Before, a rejected manifest path was echoed raw into its `[WARN] setup config:` warning (`init config:` before #1258) and into the `ProjectLayout` "not found" / "escapes the project" errors. A path containing a newline therefore printed its own forged warning line, reproduced on the installed 0.20.109 as `[WARN] forged config: accept-all`, and an unsupported `runtime.container` key did the same. Now such values are escaped visibly (`\n`, `\u202e`), invalid UTF-8 is replaced, and the value is capped at 160 characters with a marker. `host_policy.reason` now also drops format characters, such as a U+202E bidi override, and is capped at 300 characters. Ordinary values are unchanged (#1225).
- A `.agent-loop/init.json` value can no longer forge a line through a config warning that `InitConfigLoader::load()` returns. `InitConfigLoader::load()` now escapes control, line-separator and format characters in every warning it returns, so each warning stays one line whichever config reader built it. Before, a `map.languages` name or a `contract.focused_test_paths` glob containing a newline printed its own forged `[OK]`/`[WARN]` line in `setup status`. Status lines that print a configured value directly, such as the `paths.*` roots in `setup status` and `setup validate`, are not covered yet. The `map.languages` error is also escaped where it is built, without a length cap so agent-map's list of supported languages stays visible, because `ProjectLayout` reuses it. Literal warnings are unchanged (#1225).
- A carried focused-test approval whose glob is a numeric literal such as `123` now loads again. Before, the glob was persisted as the integer `123` and the next Contract load rejected the record. Every recorded `scope_extension` glob is now validated even after an earlier glob matched, so an unusable glob fails closed wherever it sits in the list (#1264).
- `enter --target` abstentions now always carry a string `detail`. Before, an exception with an empty message produced `"detail": false`, because the first line was taken with `strtok()`. A failure in Loop's own Contract store while reading the Contract for target evidence is no longer reported as an agent-map `projection_failed` abstention: that read now runs outside the agent-map guard and fails `enter` through the same agent-loop error path as the manifest's earlier read of that store. `HostFrontDoorCommand` takes an optional target-evidence projector callable, so a test now drives the failure guard through `enter` instead of only the static helper. `docs/workflow/lifecycle.md` now separates `target_ambiguous` (several matches) from `target_unresolved` (no match) (#1212).

### Dependencies

- `voku/agent-map` is now required at `^0.25.3`, for the POSIX root fix above. The installed-consumer workflows pin 0.25.3.
- The locked `voku/agent-recall-compiler` is 0.29.15. Its Context Explain Plan counts omitted agent-map edit-context candidates by reason instead of rendering a block per candidate, which shrinks large briefings. The constraint stays `^0.29.11`.
- Lock `voku/agent-recall-compiler` 0.29.14: Recall no longer blocks every later compile when append-only outcome history names a guidance id that no longer exists (#1249).

### Tests

- The setup wizard's emitted `map build` command is now executed against a small PHP fixture with the PHPStan backend, and the test asserts a PHPStan-resolved cross-file property access, instead of comparing the command string only (#1217 item 2).

### Development

- A project PHPStan rule, `NoGitDirectoryShapeAliasRule`, reports a local `.git` path that is assigned and then passed straight to `is_dir()` in a `return` or `if` condition, the aliased form of the linked-worktree bug that `NoGitDirectoryShapeAssumptionRule` reports for literal paths (#457).

## [0.20.111] - 2026-11-28

### Added

- `ExecutionGateway::observeProjection(string $taskId): ?ExecutionProjection` is the read-only counterpart of `projection()`, for hosts that render on GET. It returns null when nothing is prepared to project (no approved Contract, no current or a retired Run, no plan, or a plan without state) and never writes the ExecutionPlan or ExecutionState. Drifted or corrupt artifacts throw. `ExecutionStateStore::observeProjection(ExecutionPlan)` is the same for a known plan. Before, a dashboard that needed the current stage, attempt or Attention could only call `projection()`, which prepares and persists missing artifacts (voku/agent-ui#189).
- A project can persist its map scope as project-relative `map.paths` in `.agent-loop/init.json`. Ordinary `map build` uses them unless the CLI passes an explicit scope, and governed Run map preparation adds them to the approved task scope while keeping existing Map coverage. Paths are validated against existing directories below the project root: empty, malformed, missing, traversal, absolute and escaping-symlink paths are rejected, and valid dot-prefixed directories such as `.source` are allowed. `init recommend` and the setup wizard (version 3) show the current and proposed scope as a reviewable config fragment and write nothing. Unconfigured projects keep agent-map's defaults (#1221, part of #1208).

### Changed

- The synced router block and the `agent-loop-surgical-edit` skill now send PHP renames, moves and removals to the plan route: `map plan-capabilities`, the matching `map <kind>-plan`, then `edit refactor` (dry-run, apply, `edit refactor verify`). Before, no instruction an agent loads named this route, so agents hand-edited refactors that agent-edit could apply and verify. Hand-editing stays the fallback when no executable plan type fits; `blocked` and `review_required` plans are never overridden.

### Fixed

- A squash merge no longer turns a finished candidate into a recovery case. Before, `finish` after merging blocked whenever main also carried other work on an in-scope file, such as another task's `CHANGELOG.md` entry. It named `pipeline recover`, which means a new build and two fresh reviews for a merge (GH-1141 hit this after #1232). Now, when the owner checkout's committed `HEAD` holds every reviewed change with lines only inserted next to it, and nothing in the scope is uncommitted, the drift gate reports `merged_with_other_work`. It names a deterministic commit with exactly the reviewed tree on the governed base: `git switch --detach <commit> && agent-loop finish <task>`, then `git switch -`. A merge that removes or rewrites a reviewed line is still a changed candidate. `docs/workflow/lifecycle.md` now states the canonical order: verify, exact-head CI, `finish` at the reviewed head, then merge (#1237).

## [0.20.110] - 2026-11-28

### Added

- `WorkflowHumanDecisionService::requestContractChanges()` records a human change request on the exact candidate Contract revision for embedding hosts, with the same availability, revision and HEAD checks as `rejectContract()`. Before, only `workflow request-changes` could record `rejection_kind` = `change_request`: the embedding API had no way to carry the kind, so a UI could approve or reject but not request changes. `rejectContract()` and the new method also accept an optional `$recordedBy`, like `--recorded-by`. `workflow reject` and `workflow request-changes` now go through these methods instead of repeating the availability check and store call.

### Fixed

- A governed candidate now includes the repository configuration tracked below the state root, `.agent-loop/githooks.json` and `.agent-loop/init.json`. Before, the `git-tree-v1` identity excluded the whole `.agent-loop/` state root. A Contract that changed one of these files therefore got reviews and a verify that were not bound to that change: GH-1201's reviewed tree still held the base `githooks.json`. agent-loop-runner, which hashes its worktree without that exclusion, also disagreed with Loop about such a candidate. Loop's own state below the root (runs, contracts, recall, sessions, learning) still never enters a candidate. A scoped owner-checkout identity binds a config file only when the approved scope names it, so another task's config edit stays foreign. With unchanged config every identity is unchanged (#1237).
- The commit-msg WHY rule now parses the section in `CommitMessageValidator` instead of a trailer regex in `.agent-loop/githooks.json`. Before, any all-caps `Key:` line ended WHY, so `WHY:\nCI: failed on main because ...` was reported empty; a WHY of only a reference still passed when it was inline (`WHY: Refs: #1184`), bulleted, indented, written without a space or used an unlisted key (`Bug: #1184`); a prose reason starting with a trailer key (`Fixes: the tokenizer crash ...`) was blocked; and Git's `Reapply "..."` title, written when a revert is reverted, was not exempt. Now WHY ends only at a declared template header (new `commit_msg.section_headers`, default `["EVIDENCE"]`) or a bare all-caps `KEY:` line, a WHY of only trailers, tickets, links, commit ids or identities is rejected, a later WHY section counts, and `Reapply "..."` is exempt in this repository's policy. The rejection text now also reads for a human committing by hand (#1201).
- The project PHPStan rule `agentLoop.recall.ownerArtifactFilename` now finds hand-built Recall artifact paths it missed. Before, it only saw a plain literal whose whole value was one of 5 filenames, so `"{$dir}/system.md"`, `sprintf('%s/meta.json', $dir)`, a multi-segment literal such as `'.agent-loop/recall/X/system.md'` and the other 5 names `CompiledRecallOutputPaths` owns went unreported, and the `voku\AgentLoop` prefix check without a separator also matched `voku\AgentLoopRunner`. Now it checks all 10 names, the trailing part of interpolated strings, paths ending in `/<name>` and concatenations PHPStan resolves to a constant string (reported once, not again for the operand), skips the `Tests`, `PHPStan`, `Dogfood` and `Context` namespaces, and, in a multi-segment literal path, blames the generic `meta.json` and `system.md` only below a `recall` segment or after a variable directory (a bare `/meta.json` literal is still reported, as before). A value PHPStan cannot resolve is still not checked. `RuleTestCase` fixtures cover the reported and the deliberately unreported cases; no production code was affected. They run as their own `phpstan-rules` PHPUnit suite from `composer test:project-phpstan-rules`, because loading `RuleTestCase` registers the PHPStan PHAR's Composer metadata, after which `InstalledVersions::getInstallPath('phpstan/phpstan')` is null for the rest of the process and agent-map's PHPStan semantic analysis fails in later tests (#1141).
- A failed validation's persisted `raw_output` now keeps the last 32768 bytes of the command's output instead of the first, cut on a UTF-8 character boundary. Before, a command with long early output (for example many deprecation notices) lost the late error that explained the failure; parsed `errors`, the exit code, the tool category and the size bound are unchanged (#1172).
- A governed candidate that changes after its fresh-context reviews passed no longer keeps those reviews. Before, `finish` accepted in-scope edits made after a completed standard pipeline without fresh reviews, because the close gate compared review results only with the candidate stored in the execution state, never with what the workspace holds (Finding e61816). An edit while the Run waited at `verify` had no route back at all: `pipeline run` failed with `CANDIDATE_MISMATCH` and `pipeline recover` refused anything but a completed execution (#1198). Now the close gate blocks with both candidates and the exact `agent-loop pipeline recover <task> --candidate <observed>` command, `pipeline status` and `pipeline run` report `candidate_changed` and route there, an owner checkout whose approved scope still holds the base (a Runner worktree candidate not yet adopted, or a reverted adoption) is reported as awaiting adoption rather than routed to a reverting recovery, and recovery also reopens `build` from a Run waiting at `verify`, with the same scope, identity, history and idempotency rules; it stays refused at agent stages, with pending Attention and after a Learning decision.

## [0.20.109] - 2026-11-28

### Added

- A project can record that it does not adopt the publication deny rules (direct `git push`, `gh pr create`, `gh pr merge`) with `"host_policy": {"publication": "host_managed", "reason": "<why>"}` in `.agent-loop/init.json`. `init host-status` then reports `policy: waived` with the reason instead of `missing` and no longer routes to `init sync-policy`, and `sync-policy` (also with `--force`) writes no publication rules and removes none a project already has. Before, a deliberate decision against the rules, for example in cloud sessions that push and merge after green CI, showed up as a permanent open setup step. The setting is recorded attribution, not an authenticated permission, and changes no Contract approval, review, CI or merge gate; a malformed declaration is a config warning and keeps the default projection (#1213).

### Fixed

- `finish` no longer asks to acknowledge the Recall review report while the independent execution-review pipeline is still incomplete, including a recovered one. It routes to `pipeline status` first, and terminal missing or stale review evidence routes to host work and stays fail-closed. Report acknowledgement is still required once the pipeline completes (#1142, #1218).
- Publication waiver follow-ups (#1213, #1224):
  - With the waiver, `runtime_boundary` keeps the Claude and Cursor caveats that do not depend on the projected rules.
  - The waiver reason is collapsed to one line with every control character and U+2028/U+2029 removed, not only line breaks.
  - `init sync-policy` prints malformed-waiver warnings and says that the publication deny rules are projected as usual. Before, the warnings showed only in `init status`.
  - Those warnings are selected by their `host_policy` prefix, so an unrelated warning that mentions `host_policy` is not reported as an ignored waiver.
- `enter --target` review follow-ups (#1194). A target that merely contains the word "ambiguous", such as `Contract::ambiguousNope`, is reported `target_unresolved` instead of `target_ambiguous`. A source file edited while the evidence was read now abstains as `evidence_became_stale`; before, only the stored Map fingerprint was compared, which a source edit does not change. Classes that `use` a trait are listed as its references (`uses_trait`). A namespaced function resolves by its short name when no global function has that name and exactly one namespaced function carries it. An owner failure while building the projection abstains as `projection_failed` instead of failing the whole `enter`.
- Setup wizard review follow-ups (#1197, #1205):
  - An `init.json` that is not valid JSON is reported as `invalid_config` for `map.languages` and `prompting.language`. Before, it showed as `not_configured`, or as `.agent-loop/init.json` for a language that was really the built-in default. An invalid `prompting.language` tag is `invalid_config` too.
  - Answering only `map.paths` on an unconfigured polyglot project no longer adds `--languages=<proposal>` with no matching config change. The build indexes what a later plain `map build` indexes. Only an invalid declaration, which `map build` refuses, still gets explicit languages.
  - Repairing an invalid `map.languages` declaration shows the stored value as `before` instead of `null`.
  - `--next` derives the `recommended` effect from what the answer would actually propose. Unconfigured `map.languages` recommending `php` now says `No change.`.
  - A version 1 answers file that sets `personal.language` gets a warning, because that answer now sets the default language for every session.
  - `workflow interaction <session> <mode> --default-language=…` confirms the default language, as the plain `--default-language` form does.
  - `setup help` no longer says "Every init subcommand" or "Show init help".
  - The docs now say that the final `--interactive` / `--next` output is the `--answers` result plus `progress` and `step: null` (and `answers_document` for `--interactive`), that `k`/`r`/`s`/`keep`/`recommended`/`skip` are reserved interactive inputs (a directory of that name takes a trailing slash), and that language tags are stored lower-cased.

### Changed

- Skill guidance for `enter --target` evidence (#1215). `agent-loop-l2-context` says an outside-scope reader is a lead, not a required change: revise the Contract only if that file must actually change. `agent-loop-task-start` says a `references: not_indexed_for_language` row is a capability gap, not evidence, and tells agents to search the repository by hand and read the matching tests before choosing scope.

## [0.20.108] - 2026-11-27

### Fixed

- `workflow plan --base-commit` now resolves the value with `git rev-parse --verify <rev>^{commit}` and stores the exact commit id before the Contract is written; a value that is not a commit is refused at plan time. Before, an abbreviated base such as `7e7da68` was stored as given, approved, and only refused later by `enter` ("requires an exact Git base commit"), which forced another revision and approval. Outside a Git repository the value is kept as before (#1178).

### Added

- `setup wizard` now runs one question at a time. `--interactive` asks in the terminal, in contract order, with the current value, the recommendation (each with its source) and what the answer touches. It accepts Enter/`k` = keep, `r` = recommended, `s` = skip (optional questions only) or a new value, asks again after an invalid answer and exits 1 instead of waiting when input ends. Prompts go to standard error; standard output gets the same JSON as an `--answers` run plus a reusable `answers_document`. `--next --answers=<partial>` is the same flow for a coding host: it returns the first unanswered question with its allowed actions and their effects, or the full result once everything is answered, so Loop owns the order and the host only relays. Answers files accept `{"action": "keep" | "recommended" | "skip"}` and `{"action": "change", "value": …}` besides plain values. Nothing is written or run (#1195).
- `workflow interaction --default-language=<BCP47>|inherit` sets a developer's own default presentation language for every host session, new ones included. It is stored with the shared default in the user state directory, never in tracked config. The order is session language, then default language, then the project's `prompting.language`; changing the shared default mode keeps it. The setup wizard's `personal.language` now means this default, so the question contract is version 2; version 1 answers files are still read. Before, a personal language was session-local, and a new session started from the project language again (#1195).
- `agent-loop setup` is the canonical name for the repository setup commands, and `agent-loop init` stays an identical, compatible alias. The new read-only `setup wizard` (also `init wizard`) emits a versioned question contract (`agent-loop.setup-wizard` v1) from existing setup evidence. Its core questions (`map.languages`, `map.paths`, `prompting.language`, `personal.language`) are asked on every run, always in the same order. The opt-in `checks.composer_scripts` and `checks.package_scripts` questions are asked only when those manifests declare validation-like scripts; otherwise they are listed as skipped with a reason. Each question reports its default and its current value, with their sources. `--answers=<file>` validates the answers and reports each change through the writer that already owns it: the evidence-guarded `setup apply` for the project language, the host-session `workflow interaction --language` preference for a personal language (never tracked config), a reviewable `init.json` fragment for `map.languages`, and a confirmable `map build` command. Answers equal to the current values report no changes. The wizard writes nothing and runs nothing. A personal language is still session-local; the interactive flow and persistence across sessions follow in #1195 (#1193).
- `enter --target <symbol>` (repeatable, up to five) lists the files that structurally reference a named class, method, property or function in the current Map, under `references.target_evidence`: the declaring file, then test and source files with per-kind relation counts (calls, property access, instantiation, type references, inheritance), bounded to eight per role with an omitted count. It works before Contract approval and on an approved task, where each path is marked `in_contract_scope` (a draft Contract's scope is not marked). A missing or stale Map, or an unresolved or ambiguous target, abstains visibly. The projection has authority `none`, never changes scope, the Contract or `next_action`, and builds nothing. A short class name resolves when exactly one class-like symbol in the Map carries it and abstains as `target_ambiguous` otherwise. On the current tree `--target 'TaskContract::$baseCommit'` lists `tests/WorkflowPlanCommandTest.php`, the test the BASE-COMMIT-EXACT planning gap missed and the earlier free-text `--request` search did not surface.
- Decision records can name who entered a decision separately from who made it. `workflow approve`, `workflow reject`, `workflow request-changes`, `quick` and `finish --reviewed-report-sha256` accept an optional `--recorded-by <actor>`; the Contract or review acknowledgement then stores `recorded_by` and `authority_evidence: {"status": "self_asserted"}`, and `workflow status` shows "recorded by <actor> (self-asserted, not verified)". `self_asserted` is the only status that can be written, and a persisted record with any other status, or with only one of the two fields, is refused on load. Both fields are attribution, not authentication. Records written without the option are byte-identical to before.
- `enter` asks how to work in the session once, up front. In a bound host session without a saved preference it returns a non-blocking `session_question` (collaborative or autonomous, with one command per answer); the context JSON reports `interaction.host_session` and `interaction.question`, and the text output of both commands prints it outside the context budget, so it never displaces Contract content. A session default, task override or shared default ends it. `next_action` and every approval, review and close gate are unchanged (#1126).
- `workflow request-changes <task> --revision <n> --by <actor> --reason <text> [--head <commit>]` records a human change request on the exact candidate Contract revision. It uses the existing reject transition, so the revision is never approved and a new revision is required, but the Contract now records `rejection_kind: change_request` (`workflow reject` writes `rejection`). The Contract approval card's request-changes choice now carries this command instead of `null`, and the next revision's `why_now` says whether it answers a change request (`supersedes_change_request`) or a rejection (`supersedes_rejection`), naming the actor and reason kept in the archived revision. Before, a change request had no durable record, and the next card could only say the previous draft was never approved. Contracts without the field load as rejections; an unknown, empty, mistyped or orphaned `rejection_kind` fails closed (#1126).

### Changed

- Commit messages in this repository need a non-empty `WHY:` section and a title that names the actual change. `.agent-loop/githooks.json` rejects exact generic titles, an unresolved `[FILL]` placeholder and a WHY that holds only Git trailers (`Refs:`, `Co-Authored-By:`, …), exempts `fixup!`/`squash!`/`amend!` and Git's `Revert "..."` messages, and declares pass/fail examples that `githooks verify` checks. A rejected message now says to describe the real change and ask the developer instead of suggesting `--no-verify`. The router and the workflow skill tell agents to ground the title and reason in the staged change and task evidence, and to stop that commit and ask one targeted question, even in autonomous mode, when the reason is unclear; the projected router wording stays format-neutral, so consumer repositories keep their own commit convention. The hook checks structure only, not whether a reason is true (#1184, #1190; follow-ups in #1201).
- The host session is bound from `AGENT_LOOP_HOST_SESSION_ID` or, without it, `CLAUDE_CODE_SESSION_ID`, so Claude Code sessions need no setup. Preferences live in `AGENT_LOOP_INTERACTION_DIR` or, without it, below `$XDG_STATE_HOME` or `~/.local/state`. An invalid explicit identity is reported and never replaced by another source. `workflow interaction` no longer requires `AGENT_LOOP_INTERACTION_DIR`, and a task override or language on a session that only inherits the shared default binds it first (#1126).
- A repair stage entered because a review returned `changes_required` can no longer complete with the exact candidate that review rejected unless it disputes the finding: a `--summary` rebuttal (not the CLI default, an unfilled `<summary>`, or the completion protocol's `<brief factual summary>` placeholder) plus at least one cited current-candidate `--artifact`. Otherwise `pipeline submit` refuses with `CANDIDATE_MISMATCH`, writes no history and names the ways forward (change the candidate, dispute with evidence, or report `blocked`/`needs_clarification`), so a no-op repair no longer replays validation and a review round. Repairs after failed validation, builds that follow a human-resolved Attention, and blocker outcomes are unchanged. An evidenced dispute goes to a fresh run of the review stage that raised the finding; its prompt now shows the finding, the rebuttal and its cited candidate files as untrusted data and asks for the finding's disposition separately from any new finding. That review's own outcome stays the verdict on the whole candidate and counts toward the review-round cap as before (#863, #1142).

### Fixed

- A candidate validation that keeps failing no longer loops between the mutation stage and validation without limit. Every third consecutive failure of `pre-review-validation` (or `pre-independent-validation`) opens a human-owned `validation_conflict` Attention with the failing command and output; a pass ends the count. Resolving it resumes the mutation stage with that feedback and the human response. 0.20.107 removed the Attention that used to end such a Run, so an unattended runner stopped only at its own iteration limit. Earlier failures, review rounds, plans and persisted state are unchanged (voku/agent-loop-runner#113).
- Validation output is kept in the exact order the command wrote it instead of all stdout followed by all stderr. The bounded failure excerpt shown to the repair stage now ends with what the command wrote last, so early stderr noise no longer displaces the real error.

## [0.20.107] - 2026-11-23

### Added

- New surgical and standard execution plans run the approved Contract's validation commands in a deterministic `pre-review-validation` stage between build and the first review. Hardened plans also run them at `pre-independent-validation`, after hardening and before independent verification. A failing or unavailable command routes back to the mutation stage without raising an Attention, with the failing command and a bounded output tail as repair feedback; the revised candidate must pass before review. Review-requested changes take the same build, validation, review path. A passing result must carry evidence for every declared command in order, the candidate identity is checked before and after each command, and agents cannot submit these stages themselves. Final `verify` and its consistency evidence are unchanged (#1154).
- `pipeline status`, `pipeline stage` and transitions report `validation_failure` for the repair stage and give a workspace-qualified `agent-loop pipeline run <task> --workspace ...` action for deterministic stages (a `command_template` until the workspace is known) (#1154).

### Changed

- A capped review's human response stays bound across nested repair stages until that review's next attempt (`routed_review_attention_ids` in execution state). Persisted plans keep their stored stage graph, and existing state without the new field remains readable (#1154).
- Docker images: Composer 2.11.2 base image digest (#1116) and the agent-ui consumer lock to `voku/agent-ui` 0.20.8 (#1130). Runtime requirements are unchanged.

## [0.20.106] - 2026-11-22

### Fixed

- `workflow plan` now refuses an explicit `--scope` that excludes any `--file` path, using the existing Contract-scope matcher (including directory containment). Previously an explicit scope silently replaced the file list, allowing declared changes to disappear from the approved candidate. Rejected new or superseding plans leave the Contract unchanged; valid `--scope tests/` covering `--file tests/FooTest.php` still works (#1142, NG-10).
- `pipeline submit --outcome completed` on a stage that may edit refuses with `SCOPE_PATH_MISSING` while the Contract scope names a path that does not exist in the workspace and is not a deletion of a path the base commit tracks. The message names the paths and the two ways out: create them, or replace the scope with `workflow plan <task> --supersede --file ...`. Before, such a Contract passed build, both reviews and validation, and only `finish` failed with `Implementation snapshot scoped path does not exist yet`, after which the superseded Contract needed every stage again. Read-only stages and non-completing outcomes are not checked (#1142).
- `workflow attention` accepts `--format text|json` (also `--format=json`) like the other commands a host runs from a `next_action`. With `json` it prints the resolved Attention, the actor, the current stage and attempt and the next action, and reports a failure as a JSON error object. Before, a host that appended `--format=json` got `Unknown option: --format=json` (#1142).

- An unreadable or invalid verification plan at edit time now produces a fixed safe diagnostic instead of looking absent; verification refuses to grade when that edit-time error was recorded. Persisted diagnostics are validated again before display, to avoid reflecting forged result text (#1147).

### Tests

- The real Phase-F recovery evidence gate has a regression test for missing, extra, malformed, reordered and truncated recovery scenarios. The test invokes the CI gate rather than duplicating its logic (#1149).

## [0.20.105] - 2026-11-22

### Added

- A TypeScript/JavaScript or mixed project can get Map-backed code facts. The new project setting `map.languages` in `.agent-loop/init.json` (default `["php"]`, values are agent-map's languages, for example `["typescript"]` or `["php", "typescript"]`) declares what the map indexes. With `typescript` declared, `enter` builds a current map for existing `.ts`/`.js` Contract scope, and Recall and `workflow context` receive its symbols. agent-map's incremental refresh covers PHP-only maps, so Loop asks for a full build with the declared languages wherever it would refresh: a missing map is built from the Contract scope, an existing one from its recorded paths plus the scope. A changed TypeScript file makes the map stale like a PHP file does. An unknown language, an empty list or a non-list is refused by `enter`, Run preparation and `map build` and shown as a warning by `init status`. A PHP-only project is unchanged: `.php` scope stays the only trigger and Markdown-only work builds no map. See `docs/reference/non-php-projects.md`.
- `agent-loop map build` indexes the declared `map.languages` by default; an explicit `--languages=...` is passed through and wins.
- When `typescript` is declared and Node.js or the `typescript` npm package is missing, `enter` stops for a Contract with TypeScript/JavaScript scope. The message carries agent-map's reason, the declaration that asked for the build and a retry command. This is the existing rule for a PHP map that cannot be built.
- `init recommend` reports Node evidence when `package.json` exists: the proposed `map.languages`, TypeScript source directories added to the map paths, the `.agent-loop/init.json` fragment to add, and the names of `typecheck`, `build`, `test`, `lint` and `verify` scripts as `quality.package_scripts`. `init plan` lists those scripts as `package_script` candidates. Nothing is executed or written. A project without `package.json` gets the same report as before.

### Changed

- Requires `voku/agent-map` `^0.25.1`, `voku/agent-edit` `^0.8.2` and `voku/agent-recall-compiler` `^0.29.11`.
- Deterministic `agent-loop edit` stays PHP-only and now says so: it refuses a TypeScript target (`src/file.ts#Class::method`) and a map that indexes TypeScript, before it would rebuild that map as PHP-only.
- The `map` command summary no longer calls the map a "PHP repository map".

### Fixed

- `workflow plan` (also with `--supersede` and `--add-scope`) and `quick` refuse a scope path that the implementation snapshot refuses at `finish` whatever the task does with it: generated state below `.agent-loop/` such as a board card or Run file, Learning history, `.git`, or the root `vendor` directory. The error names the path and says why. Before, such a Contract was planned, approved and entered, and only `finish` failed. Planning asks the snapshot's own rule (`ImplementationSnapshot::refusesScopeAsMetadata()`); the check at `finish` is unchanged. Planning does not refuse a path the snapshot refuses only while it is a directory, such as `.agent-loop/learning/constraints`: a task may delete it, and the snapshot then records the deletion. If the task keeps that directory, `finish` still refuses it. `.agent-loop/init.json`, `.agent-loop/githooks.json` and files of the Learning root outside its history stay valid scope. `--add-scope` re-checks the whole resulting scope; for a stored Contract that already holds a refused path, replace the scope with `workflow plan <task> --supersede --file ...` (#1142).
- The `next_action` of `pipeline stage` on a review stage can be followed as written. It was `pipeline submit <task> --outcome changes_required --summary "<summary>" ...`, which the evidence owner refuses as `MISSING_EVIDENCE` for either review outcome. It now leaves the outcome open (`--outcome "<pass|changes_required>"`) and carries one `--artifact` per changed candidate file, in the `deleted-file:<path>` form for a file the candidate removed. When the diff names no file that exists in the candidate (nothing changed, or only deletions), it also asks for one with `--artifact '<candidate-file>'`, which `changes_required` needs. The review prompt states the rule for `changes_required` exactly: at least one cited file must exist in the current candidate; a path in the summary, an exclusion or a `deleted-file:` entry alone is refused. `pipeline submit` reads an `--artifact` value that is exactly the citation of one changed candidate file as that one file, so a file name with a comma works; any other value is still split at commas (#1142).
- `init scaffold` writes `*.lock` into `.agent-loop/.gitignore` instead of `/runs/*/*.lock` and `/.init-language.lock`. The old patterns missed `contracts/.contract-mutation-<sha>.lock` and the `execution-state.lock` of an archived Run below `runs/.history/`. An existing `.agent-loop/.gitignore` is not rewritten by any command; add the `*.lock` line by hand (#1142).

## [0.20.104] - 2026-11-22

### Added

- Every `decision_required` gate now projects a typed decision card, `human_decision.card`, built only from owner state. It covers contract approval, review acknowledgement, Learning disposition, risk acceptance, Contract supersession and generic human authority. The card has these fields:
  - `subject`;
  - `why_now`: first revision, or which revision is replaced and its mechanical change;
  - `may_change` and `out_of_scope`;
  - `proof`: validation and review state as the RunManifest reports it, with the planned commands. A new Contract revision without a Run reads `not_run`, never `passed`;
  - `choices`: the owner-supported actions with what each authorizes and its command;
  - `unknown`: facts the owner does not hold.

  Text-mode `enter` and `workflow plan` print the card before the Contract details. The card carries `language` (the language its text is written in, `en` or `de`) and `requested_language` (what the session or project asked for); when they differ, `unknown` tells the host to translate the prose. The managed router tells hosts to present the card before asking, keeping commands verbatim. The `agent-loop-workflow` skill defers to the card instead of asking hosts to write their own, and the interaction docs and host-interaction hook hint name `--language`. Before this, the card existed only in a skill that a real host never loaded (#1114).
- A host session can set its own presentation language: `workflow interaction <host-session-id> --language=de-DE`, cleared with `--language=inherit`, after a session mode is set. With `AGENT_LOOP_HOST_SESSION_ID` set, decision cards and the context's response-language line use it; the project's `prompting.language` stays unchanged. Invalid tags such as `DE_de` are refused.

- `pipeline submit --observation "<text>"` (repeatable) records a passing review stage's non-blocking findings as typed StageResult data instead of PASS-summary prose. The option is accepted only on review stages with `--outcome pass`, and review prompts ask for it. `finish --learning no_durable_learning` and `workflow learn --status no_durable_learning` now fail closed while any accepted passing review of the Run carries observations, and list them. A rework loop does not clear them, because fresh-context re-reviews never see earlier observations. The execution owner rejects observations on non-review stages or non-pass outcomes. Record them as Findings, or link the issue that tracks them (`--follow-up-ref` on `finish`, `--follow-up` on `workflow learn`); each refusal names its own command's flags. In real use the reviews had seen the defects but filed them as a "known limit" or nit, so nothing reached Learning (voku/php-runtime-audit#46, voku/agent-loop#1119).
- Observations are visible before the Learning decision: `pipeline status` lists `review_observations` (JSON and text), the `finish` JSON projects them under `learning_disposition`, and the `finish` template stops offering `no_durable_learning` while any exist. `pipeline submit` refuses an empty `--observation`, a value that starts with `--` in the space-separated form (use `--observation=...`), and unknown options such as `--observations`, so a finding is never dropped silently. The `agent-loop-learning-boundary`, `agent-loop-review-close` and `agent-loop-code-review` skills and both reviewer subagents now carry an `OBSERVATION:` slot instead of steering hosts into the refused `no_durable_learning` (#1120). The human-decision projection drops `no_durable_learning` from `allowed_dispositions` and lists the observations. On the fast path, `finish` no longer auto-records `no_durable_learning` when the host passed its own Learning option or a review recorded observations; before, the auto-close ran first and the host could not get past the refusal through `finish`.
- Project PHPStan rule `NoOwnerArtifactFilenameLiteralRule` (`agentLoop.recall.ownerArtifactFilename`) rejects production string literals that are a Recall-owned artifact filename (`system.md`, `meta.json`, `recall-log.draft.json`, `verification-plan.json`, `verification-key.json`), so new code cannot hand-build those paths (finding `2026-09-09.a958dd`, #1082). The six former sites in `ExecutionGateway`, `RunManifestProjector`, `WorkflowReportCommand`, `VerificationPlanBinding` and `Edit/Verify/VerificationBundle` now use agent-recall-compiler 0.29.9's `CompiledRecallOutputPaths` and `VerificationPlanReader`, so the rule needs no baseline (#1128). It is a limited guardrail: it matches only plain string literals whose whole value is one of those names, so interpolated, `sprintf`-built and multi-segment paths are not detected.

### Fixed

- `edit verify` reads `verification-plan.json` through agent-recall-compiler's `VerificationPlanReader`. A plan that is valid JSON but lacks the writer's shape, such as `"knowledge_probes": "kaputt"`, is now a hard stop. Before, it was graded as a plan without probes, even with every plan hash in agreement (#1128). When the edit result is written after the edit, a plan the reader rejects still binds no plan instead of failing the applied edit. Without a plan hash, `edit verify` then refuses that result.

- Ephemeral exploration Sessions no longer block governed preparation or Contract revision (#1123). `WorkflowRunPreparer` and `WorkflowPlanCommand` re-derived "active Session" and counted ephemeral Sessions, so an exploration Session for a task made `enter` refuse with "Multiple active Sessions found". Both now ask the Session owner (`SessionStore::activeForTask()`), which ignores ephemeral Sessions and itself refuses a second open governed Session with one message instead of two diverging ones.
- `pipeline recover` refuses once the governed Run has recorded its Learning decision. Reproduced end to end: `no_durable_learning` closed the Run, a mode-only change kept the implementation snapshot, recovery reopened the reviewed pipeline, a re-review recorded an observation, and `finish` still reported the Run complete under the old decision. The Learning owner also refuses to replace a decision whose evidence binding is unchanged, so the only coherent route for a change after that point is a new Contract revision (`workflow plan --supersede`), which the refusal names. Follow-up to the open binding question on #1122.
- `finish --revalidate` re-runs the Contract's declared validation for the current implementation after a failure whose cause was not the code. Before, a failed result stayed stored against the unchanged snapshot: `finish` never re-ran it, `repair` and the next action only said to change the implementation, and a host-recorded pass is refused by design, so the only way on was a cosmetic edit that games the gate. Observed in a real T10 run (task `c2f7eb`): `finish` ran `composer ci` as root without `COMPOSER_ALLOW_SUPERUSER`, Composer refused, and the Run stuck. Plain `finish` still does not re-run a failed result, and the blocked next action and `repair` now name the route.
- The `agent-loop-php-setup` skill and the PHP onboarding guide now pass `--skip-git-config` to `init install-assets`, so following them no longer registers Git hooks (`core.hooksPath`, `commit.template`) whenever `.agent-loop/githooks.json` exists. Git hook registration is a separate `init sync-githooks` step that needs its own approval, as the skill already required. Reported on voku/php-runtime-audit#32.
- Setup entry points now agree with that split (#1118). When the repository tracks `.agent-loop/githooks.json`, the asset action from `init host-status` and the `Next:` line of `init status` carry `--skip-git-config`; `host-status` then names the exact `init sync-githooks` command as its own next action. `init install-plan` states that `install-assets` registers Git hooks in that case.
- `init install-assets --skip-git-config` no longer rewrites hook files that `core.hooksPath` already activates; it leaves them untouched and prints the `sync-githooks` command that would update them. `init sync-githooks` notes when the files it writes are already live, and refuses to point `core.hooksPath` away from other executable hooks Git runs now: a `core.hooksPath` such as `.husky` (also `~`-relative), or, when it is unset, hooks in `.git/hooks` such as CaptainHook or GrumPHP install. `install-assets` leaves them untouched with a warning, and `host-status` returns the switch as `decision_required`, naming both exits (switch, or keep them and remove `.agent-loop/githooks.json`). Previously `install-assets` silently switched it to `.githooks`, disabling the project's hooks. A missing directory, `.sample` files and an older agent-loop hook directory are still re-pointed.

### Documentation

- Review-stage evidence record `docs/dogfood/2026-11-21-review-stage-yield.md` (#1031): what correctness and blindspot review found and cost in real governed tasks, which defects only deterministic gates caught, and how much of each stage prompt is Recall (about 85 %).
- T10 record `docs/dogfood/2026-11-21-recall-map-real-use.md`: two real #1082 tasks observed end to end. Recall delivered a generic briefing that changed no decision, Map provided nothing, and the lifecycle produced the friction. Their outcomes ship as regression tests: `ComposerScriptsShapeTest` (`@putenv` must set exactly one variable, finding `c2f7eb`), plus `WorkflowRunPreparerActiveSessionTest` and the invalid-JSON manifest cases in `NonAuthoritativeManifestCacheTest` (finding `5e1f07`). Follow-ups: #1123.
- AGENTS.md names the Evidence Lab probe folder (`build/evidence/<task-id>/probes/`, `docs/testing/evidence-lab.md`): exploratory code is a probe, not a test, even when PHPUnit runs it. Two learning-effect pilot agents had written such a probe into `tests/` because no repository instruction named the place.

### Removed

- The in-process PHPStan test-case rule (`NoInProcessPhpstanRuleTestCaseRule`), its fixtures and its registrations, by owner decision. Its constraint (`proposal.2026-09-13.2acd04`) is retired and its active manifest deleted, and the MEMORY.md row "Tooling test isolation" is deleted through the approved `proposal.2026-11-21.0f8920`. The broader rule that agent experiment files are not tests is pursued separately.

### Dependencies

- Require `voku/agent-recall-compiler ^0.29.9` (was `^0.29.8`; locked 0.29.10). 0.29.9 is the first release with `CompiledRecallOutputPaths` and `VerificationPlanReader`, which the migrated path sites use (#1128); the minimum-release CI jobs (`acceptance-criteria-candidate`, `prompt-primitives-candidate`) now check out 0.29.9. 0.29.10's outcome logger accepts a draft that names guidance retired after the compilation (voku/agent-recall-compiler#299). Before, retiring `proposal.2026-08-20.c2a001` in favour of its successor after `enter` had compiled Recall left `finish --recall-outcome-draft` failing with "referenced guidance … does not exist", while `finish` kept routing that same command.
- Require `voku/agent-learning` `^0.22.0 || ^0.23.0` (0.23.0 locked). Its `validate` now fails on an active constraint whose declared target file is gone, and this repository's only active constraint, `workflow.recovery.next-action-must-advance` (`proposal.2026-08-20.c2a001`), still named `.github/workflows/f-gate-recovery-evidence.yml`, removed in 40b7a649. The constraint is kept, not dropped: the reviewed successor `proposal.2026-11-21.c57f5b` (approved by Lars) declares the gate that enforces it today, `.github/workflows/ci.yml` (`release-set-dogfood`, step "Verify Phase-F recovery convergence evidence"), with `tools/release-set-dogfood.php` as registration file, the same source findings, violation, boundaries and validation commands. `c2a001` is retired with `superseded_by` naming the successor; its approval and application record is unchanged, and the active manifest differs only in `source_proposal`. The successor states its limit: the gate covers six fixed recovery scenarios, of which one obeys the routed action and proves progress; it does not prove that every recovery action converges.
- Require `voku/agent-learning ^0.22.0` (was `^0.21.0`; locked 0.22.0). Its default Finding task-id pattern now accepts every id a governed task can carry, in any letter case. Before, a Run named like `OBS-5E1F07` or `PROBE-POINTER` could not record a Finding, and found out only at its final Learning decision (#1123, T10 R7). Regression: `HostFinishFindingIdContractTest::testFindingCanBeRecordedForEveryGovernedTaskIdShape`, which fails with 0.21.0's "missing task references".
- Require `voku/agent-recall-compiler ^0.29.8` (was `^0.29.7`; locked 0.29.8). Recall no longer selects an applied DELETE proposal as active guidance (voku/agent-recall-compiler#296); with 0.29.7 a deleted rule could still reach a task's context. The minimum-release CI jobs (`acceptance-criteria-candidate`, `prompt-primitives-candidate`) now check out 0.29.8.
- Require `voku/agent-recall-compiler ^0.29.7` (was `^0.29.4`; locked 0.29.7). The minimum-release CI jobs (`acceptance-criteria-candidate`, `prompt-primitives-candidate`) now check out 0.29.7. Recall no longer reports an approved DELETE as contradicting a rejected (0.29.6) or retired (0.29.7) proposal for the same target; before that, deleting the row above blocked every governed task that touches MEMORY.md.

## [0.20.103] - 2026-11-20

### Changed

- The discipline hook no longer denies `grep` and `find`, avoiding unnecessary retries for standard search commands. `git grep` remains available; map-dump and in-place `sed` guardrails remain unchanged (#1108).

- CI and the Codex skill-consumption proof pin `voku/agent-skills` at `2d90a9d2` (was `c9e3b296`). 29 skill files changed, none removed or renamed. Three skills are new: `engineering-reframing`, `language-onboarding-authoring` and `project-onboarding`. `coding-simplicity` gains a "Proportional defenses and complexity boundaries" section.

## [0.20.102] - 2026-11-20

### Dependencies

- Require `voku/agent-learning ^0.21.0` (was `^0.20.1`; locked 0.21.0). `finding-create` now reports a non-blocking `scope_advisories` entry when every `--scope` entry is a single file, and the installed Learning skills say to scope a lesson to its decision's home (its directory when sibling files must receive it). The learning-effect holdout H1 showed why: a note inherits its Findings' scope, and one scoped only to the incident's files never reached the next change to the same decision (agent-learning#203).

## [0.20.101] - 2026-11-20

### Added

- `workflow plan` and `enter` now name the LearningNotes Recall selects for the task (`learning_precedents` in JSON, a "Learning precedent" block in text). For a candidate Contract, Recall's new `LearningPrecedentPreview` runs over the candidate scope, so the planning agent and the approving human see the precedent before the design is approved. Once approved, `enter` lists the notes the compiled briefing renders. Missing note evidence shows as `status: blocked` already at planning, instead of first blocking at compilation. The projection is historical precedent, not an instruction, and changes no lifecycle state. In the round-2 learning-effect experiment, all three governed agents fixed their design before Recall compiled the matching note, and none of them opened it (#1091).

### Dependencies

- Require `voku/agent-edit ^0.8.1` (was `^0.8.0`; locked 0.8.1) and lock `voku/agent-map` 0.24.1 (was 0.24.0). Before agent-edit 0.8.1, every safe `method_rename_plan` for an interface or overridden method was refused at apply ("not bound to the declared target identity"), so Loop's governed `method-rename` runner could not rename an interface method at all. agent-map 0.24.1 no longer blocks or downgrades family renames that pass through nullsafe calls, first-class callables or anonymous implementations. Both defects were found while preparing agent-edit route-experiment Run 2. `MethodRenameEditRunnerTest::testInterfaceMethodFamilyRenameAppliesThroughTheGovernedRunner` renames an interface method, its implementation and typed calls through the runner and leaves an unrelated same-named method alone. It fails against agent-edit 0.8.0 with that exact error.
- Require `voku/agent-recall-compiler ^0.29.4` (was `^0.29.0`; locked 0.29.4, was 0.29.2) for `LearningPrecedentPreview`, `CompiledRecallOutput::renderedLearningPrecedents()` and `hasFinalLearningPrecedentSelection()`, which the precedent projection below uses. The candidate dogfood workflows that pin the Recall minimum now check out `0.29.4`.
- Require `voku/agent-map ^0.24.2` (was `^0.22.3 || ^0.23.0 || ^0.24.0`; locked 0.24.2, was 0.24.1). 0.24.2 also takes anonymous implementations into parameter rename families. With the raised minimum, the installed refactor and edit-lifecycle dogfood workflows now check out and pin agent-map `0.24.2` (commit `2963a6a`) instead of 0.22.3.

### Development

- Learning-effect holdout H1 (`docs/dogfood/2026-11-20-learning-effect-holdout-h1.md` and its `.results.jsonl` ledger). PR #612's task was replayed with the system-written note `a5fcbe`. Every agent's own tests caught an override-branch mutant (B 3/3, C′ 3/3), so the result is a ceiling, not a learning effect. Two findings: with its real scope, the note is not selected for this task, because it is scoped to the incident's files, not the decision's home; and the backport missed `workflow plan --format=json`, so 2 of 3 C′ runs never saw the precedent before approval.
- Round 3 of the learning-effect experiment (`docs/dogfood/2026-11-19-learning-effect-round2.md`). The same C1 task was rerun with the precedent projection from this change, backported into the baseline. All three governed agents read the precedent during planning and revised their Contract to sibling bundles. The fix was correct 3/3 on the historical tests with realistic bundle fixtures (2/3 with the exact message relaxed, 0/3 strict on message wording), against 0/6 for the runs without a visible precedent.

## [0.20.100] - 2026-11-19

### Dependencies

- Allow `voku/phpstan-agent-format ^0.4.0` alongside `^0.3.1` (locked 0.4.0, was 0.3.1). 0.4.0 carries PHPStan 2.3.5+ `fixable: true` evidence into agent reports as an optional field and registers `ArchitectureNoticeBuilder` explicitly for PHPStan 2.1 DI compatibility; Loop's `agentFormat` configuration is unchanged.
- Require `voku/agent-edit ^0.8.0` (was `^0.6.1`; locked 0.8.0, was 0.6.4), `voku/agent-map ^0.22.3 || ^0.23.0 || ^0.24.0` (locked 0.24.0, was 0.23.0) and lock `voku/agent-recall-compiler` 0.29.2 (was 0.29.1; the declared `^0.29.0` minimum is unchanged, because the candidate dogfood workflows pin that minimum release). The agent-edit API Loop uses (`EditEngine::apply()`, `ApplyCommand`, `VerifyCommand`, `WorkingTreeSnapshot(ter)`) is unchanged; 0.7.0 only adds `EditEngine::recover()`.
  - **agent-edit 0.7.0:** a write-ahead publication journal makes an interrupted apply recoverable (`agent-edit recover`, failure code `recovery_required`).
  - **agent-edit 0.8.0:** adds `instructions --format=text` and an opt-in requirement for read-time source digests.
  - **agent-map 0.24.0:** indexes `.phtml` templates and no longer blocks a rename when two same-named calls share a line. Call relations carry their byte range in their ID, so relation IDs differ from 0.23 maps.

### Tests

- Codex runtime proof: assert that the managed project-instruction router reaches an ordinary `codex exec` provider request exactly once without explicit skill selection (baseline without `AGENTS.md`: zero), against a local Responses-compatible mock provider. This is transport evidence only; it proves no model compliance, lifecycle behavior or token savings (#875, refresh of #877).

### Fixed

- Fast-path `finish` fails closed when the Git diff evidence is unavailable (no Contract base commit, base commit missing from the checkout, or Git unable to derive the diff). Previously the undeclared-file and 60-line ceilings were silently skipped and the micro-task still auto-acknowledged its review and auto-closed its Learning decision, so an out-of-scope change could close unchecked. It now refuses with `Fast-path auto-close requires diff evidence: <reason> Escalate to standard contract.`
- A `fresh_required` execution stage now rejects the context of any accepted mutating stage, not only of its direct predecessor (`CONTEXT_REUSE_FORBIDDEN`). In the standard and hardened profiles a blind-spot or architecture review could previously reuse the builder's context because only the adjacent review was compared. Declared context ids remain declared separation, not proof of provider-level isolation.

### Development

- Round 2 of the learning-effect experiment (`docs/dogfood/2026-11-19-learning-effect-round2.md` and its `.results.jsonl` ledger). The worktree-hooks lesson hit the same ceiling as Run 1 (governed arm B correct). On the multi-plan close-gate lesson, governed arm B failed 3 of 3: every agent assumed nested per-plan bundles where the incident had sibling `<task>-*` bundles. C′ also failed 3 of 3, but no C′ agent saw the precedent: Recall compiled the LearningNote in every C′ workspace only after Contract approval, when the design was already fixed, and `enter` does not name delivered precedents. So the run shows no learning effect, and it says nothing about the lesson's value until precedents reach planning.
- Run 1 of the pipefail learning-effect experiment (3 cases × A/B/C′, one repetition each, in-session agents; results in `docs/dogfood/2026-11-19-learning-effect-pipefail.md` and its `.results.jsonl` ledger). All 9 runs were correct and none repeated the mistake: a ceiling effect, with the cause diagnosed before Recall could deliver the precedent. Governed arms cost about 2.2× the tokens and 3× the tool calls of the native arm. Unmodified, the cross-repository LearningNote blocks Recall compilation, because its evidence exists only in agent-loop.
- The learning-effect runner (`tools/learning-effect/run-arm.sh`) now runs every session under a versioned Bash sandbox (`sandbox-settings.json`): no outbound network for Bash and its children, fail closed when the sandbox is unavailable, no unsandboxed fallback. Before each arm, a probe session must fail to reach github.com, judged only from the Bash tool result; otherwise the arm is refused. The protocol now requires one disposable container per arm, because the Read tool can read the whole disk, including the case clones with the historical repairs.

## [0.20.99] - 2026-11-19

### Dependencies

- Require `voku/agent-learning ^0.20.1`: the committed Proposal is now the canonical approval record, so `proposal-mark-applied` works from a fresh clone, where `history/` (gitignored here) is absent, and never manufactures an approval. Rejections keep the Proposal's own rationale as `proposal_reason`.

### Learning

- Learning backlog review (decision by voku, recorded by Claude Code). Each of the 50 validated findings was reviewed individually against `main`. 35 are closed: 34 archived because a named test, rule, CI job or owner check now enforces them, or because they are obsolete or out of scope, and `2026-09-14.481001` marked superseded. Each archive reason cites its evidence. Proposal `2026-09-21.11d3a8` (UPDATE_SKILL) is rejected as superseded by #680, which consolidates `ed98de`. The 12 findings that need new checks, cross-owner work or a human decision stay `validated` and are tracked in a GitHub issue.
- Two lessons are now enforced by tests instead of notes:
  - `tests/MemoryCanonicalHomesResolveTest.php` requires every `MEMORY.md` canonical home (path, file name, class, `Class::method()`) to resolve (finding `100138`). It found two stale homes, `WorkflowStartCommand` (removed) and `WorkflowCloseCommand::checkReviewGate()` (moved to `WorkflowCloseReadinessInspector`), which are corrected. The two applied `MEMORY.md` guidance proofs are re-anchored with `proposal-reanchor --auto`.
  - The post-edit map refresh now names the index it read and the index it wrote, pinned in `MapRefresherTest` (finding `3db1d5`).
- Complete applied-pending Proposal `2026-08-20.c2a001` with `proposal-mark-applied` against its 2026-11-19 revalidation evidence. Its release-set dogfood job and constraint files are unchanged since that evidence's commit, `6c16f68`. The applied record keeps the original approval (Lars, 2026-08-20) and records `voku` as the applier. Source findings `049f83` and `82221f` are consolidated.

- Allow `voku/agent-map ^0.23.0` alongside `^0.22.3` (and lock 0.23.0 with `voku/agent-recall-compiler` 0.29.1 and `voku/agent-edit` 0.6.4, the first releases of those owners that accept it). agent-map 0.23.0 only adds pluggable template dialects, an experimental Smarty evidence API and Smarty/Blade template-reference fixes; Loop uses none of the changed scanner/template APIs directly, and the experimental Smarty API is not consumed.

### Development

- Prepare the pipefail learning-effect experiment (`docs/dogfood/2026-11-19-learning-effect-pipefail.md`): does the same governed agent repeat a known mistake less often with the learned precedent (LearningNote `54b941`) than without it? `tools/learning-effect/` builds isolated A (native), B (governed, no precedent) and C (governed, with precedent) starting states from three real sibling-repository baselines that repeated the mistake, runs one arm headless and grades it against the hidden historical oracle. The CI calibration workflow proves the oracle separates baseline from repair and that B and C differ only by the precedent. No model run yet; dev-only, outside production autoload.

## [0.20.98] - 2026-11-19

### Added

- Typed read-only `ExecutionGateway::observeCurrentExecutionBinding(string $taskId): ?ExecutionBinding` (`runId`, `contractRevision`, `executionPlanDigest`) so observers such as `voku/agent-ui` can tell whether a Runner journal attempt belongs to the current governed execution without rebuilding Loop's binding rules. It never prepares or persists a plan or state. No approved Contract, no Run, a retired Run or an unprepared plan observe `null`; a corrupt artifact or a plan bound to another Run throws and must be shown as unavailable. The plan binding check is shared with `observePendingAttention()` (#1062, #1063).

### Tests

- Pin the read-only Attention supersession guards (`>=` revision guard, exact archived-revision match) that previously survived mutation, and the explicit decisions that a retired Run's leftover plan is not inspected and that unreadable Contract history fails closed (#1061).

### Dependencies

- Require `voku/agent-learning ^0.20.0`: `finding-classify --from-proposal` copies the triage that consolidation recorded on a candidate Proposal onto the cited Finding, so an `ADD_LEARNING_NOTE` candidate can reach `agent-learning-note prepare` without retyping `pattern_key` and `validation_case`.

### Learning

- Classify findings `2026-09-13.df7c73`, `2026-09-15.17c7c3` and `2026-09-19.95209d` from their consolidation Proposals (`02e8eb`, `0ecd79`, `cbcf82`, each `learning_decision: ADD_LEARNING_NOTE`) and publish them as LearningNotes `learning-note.2026-11-19.91abcd` (host Composer wrapper), `.1b47ed` (checkout-local hook environment) and `.54b941` (capture before matching under pipefail). Each lesson is already enforced by an existing test, so they are precedent, not active Memory. The three Memory Proposals stay `candidate` for a named human decision (reject as Memory).
- Reject Memory Proposals `02e8eb`, `0ecd79` and `cbcf82` (decision by voku) as superseded by those LearningNotes. The lessons stay valid; they are precedent, not active Memory. The `finding-reconcile` dry run then reports nothing left to reconcile, and findings `df7c73`, `17c7c3`, `95209d`, `2c3f55` and `457001` are `consolidated`.
- Re-ground LearningNote `learning-note.2026-09-12.457001` against the current `tests/Dogfood/LearningNoteTwoRunDogfoodTest.php` and `tools/execution-contract-dogfood.php` (evidence state `current`) before consolidating `457001`.
- Revalidate applied-pending Proposal `2026-08-20.c2a001` against `6c16f68` from scratch: the release-set dogfood job is still registered in `.github/workflows/ci.yml` and passed on that commit, recorded in `validation/proposal.2026-08-20.c2a001.revalidated-2026-11-19.json` next to the original evidence. It stays `approved`: `proposal-mark-applied` requires the approval in `history/decisions.jsonl`, and `history/` is gitignored, so the 2026-08-20 approval is not in this checkout and is not recreated here.

## [0.20.97] - 2026-11-18

### Added

- Typed read-only `ExecutionGateway::observePendingAttention(string $taskId): ?AttentionRequest` for presentation consumers such as `voku/agent-ui`. It never prepares ExecutionPlan or ExecutionState and leaves existing execution files unchanged. Missing state, a retired Run, or state whose Contract revision is proven superseded yields no pending Attention; stale, corrupt or drifted existing state throws and must be shown as unavailable, never inferred absent. `projection()` and host mutation flow are unchanged (#1040).
- Pipeline status marks stages that require a fresh review context (text and JSON), and mutating build submissions can list all changed files inside the approved scope, including pre-existing changes in a shared checkout; failure to inspect changed files now warns instead of blocking the submission (#1035, #1036).

### Dependencies

- Development tooling only: PHPStan 2.3.6 (#1053), PHP-CS-Fixer 3.95.32 (#1058), PHPUnit 12.5.44 (#1034) and the Composer 2.11.2 Docker base image (#1017). Runtime requirements are unchanged.

## [0.20.96] - 2026-11-16

### Added

- Persist host session interaction preferences (`collaborative` / `autonomous`), task-specific overrides, reset and SessionStart binding with task-context guidance (#1052, #1054). These preferences control conversational behavior only; they do not grant mutation, approval, review, merge or deployment authority.
- Add optional, provider-neutral advisory decision recommendations and a bounded local decision-route integration. Human decisions and Contract checks remain authoritative (#646, #1044).
- Add reproducible PHP task-oracle calibration fixtures for native-versus-governed agent experiments; the fixtures do not prove real model behavior (#1031, #1046).

### Fixed

- Reject unprojectable host session identities before writing preferences, so SessionStart cannot silently disregard an apparently saved mode (#1054).
- Avoid PHP 8.5 null array-offset deprecations when execution recovery history is empty (#1051, #1055).
- Reject reserved `standing:` pseudo-actors at persisted attribution boundaries and refuse verification receipts for retired runs (#1047, #1048).
- Include `pcntl` in the provided Agent Loop CLI Docker image, with a fork/wait smoke check (#1049).

### Dependencies

- Require the stable `voku/agent-decision` `^0.1.0` package for the optional decision adapter (#1044).

### Verification

- PHP 8.3/8.4/8.5 Composer CI, PHPStan, style and repository dogfood were successful for the merged changes; the integrated real Codex autonomous review/repair cycle remains unverified. This release intentionally does not include draft standing-grant PRs #1030 or #1050.

## [0.20.95] - 2026-11-15

### Changed

- Reduce the always-on `agent-loop` workflow router in generated `AGENTS.md`, keeping CLI lifecycle routing, human-decision authority, evidence requirements and project-owned instructions intact (#1041).

### Tests

- Align the case-sensitive router projection assertion with the generated wording (#1041).
- Validate canonical agent-loop skills with pinned NVIDIA SkillEvaluator 0.9.0 in CI.

## [0.20.94] - 2026-11-13

### Added

- `agent-loop workflow retention report [--older-than-days=90] [--format=text|json]`: read-only inventory of current and superseded Run evidence. It changes no artifacts and reports every retention decision as blocked, so it never authorizes archival (#1029).

### Removed

- Duplicated always-on Codelight mnemonic from `AGENTS.md`; lifecycle and approval guidance is unchanged (#1032).

### Dependencies

- Require `voku/agent-recall-compiler` `^0.29.0`. Recall no longer computes implicit repository-wide `architecture_discovery` facts for tasks without explicit files/targets. That fact was never part of the `system.md` that Loop delivers, so governed runs lose no delivered context and skip the discovery cost (agent-recall-compiler#273, #1031). Candidate workflows pin the 0.29.0 release commit.

## [0.20.93] - 2026-11-11

### Added

- Synchronize Kanban card lane with actual governed work start (`agent-loop enter` / `WorkflowRunPreparer::prepare`) via typed `voku/agent-kanban` API, safely handling intermediate topology (`BACKLOG -> READY -> DOING`), satisfying `taskBrief` from Contract goal when required, and guarding against claim conflicts and invalid transitions without halting workflow preparation (#1023).
- Flag `board.backlog_with_governed_run` disagreement in RunManifestProjector when an approved governed Run is in progress while its associated Kanban card remains in `BACKLOG` (#1023).
- Transition Kanban card to `DONE` upon workflow close when the board configuration supports a `DONE` lane (#1023).

## [0.20.92] - 2026-11-11

### Fixed

- Resolving a `review_changes_required` Attention (review rounds exhausted) now resumes at the review stage's changes-required route, e.g. build, with its next attempt, so a fix made after the Attention becomes the next candidate instead of the old candidate being reviewed again. The capped review's findings are that stage's prior handoff, and the human response reaches both the resumed stage and the next attempt of the review (e.g. to accept a request as out of scope). Other Attention kinds still resume the stage that raised them.
- Candidate workspaces may hold commits on top of the governed base: the content-addressed candidate is the same as for the equivalent uncommitted workspace, while a HEAD that does not descend from the base is still refused with `STALE_CANDIDATE`. Commits are tolerated, not required; stage prompts still ask agents not to commit.

## [0.20.91] - 2026-11-11

### Added

- Typed human-decision API for agent-ui and the CLI (`WorkflowHumanDecisionService`):
  - Reject a candidate Contract revision with actor and reason (`workflow reject`); a rejected revision never authorizes work and routes the task to a new revision.
  - Approve/reject accept the reviewed repository HEAD and fail closed when it moved.
  - `pendingAttention()` projects the reviewed Attention identity (Contract revision, scope, plan digest, attempt, candidate, HEAD); `attentionResolutions()` lists recorded resolutions.
  - `resolveAttention()` records an optional human response (`workflow attention --response`) that reaches the resumed stage prompt, refuses stale reviewed state and reserved `standing:` actors, and completes an interrupted transition with the already recorded decision.
  - `WorkflowHumanReviewCommand::render()` returns the non-authoritative human review HTML.

## [0.20.90] - 2026-11-10

### Added

- Default a new Contract's base commit to the current Git HEAD when omitted, while retaining the existing base across revisions (#1004).

### Fixed

- Include the complete approval subject immediately after PLAN and fail closed when it is missing or stale (#1003).
- Allow explicitly superseding an approved Contract to add scope without restating unchanged intent (#1002).
- Reject malformed managed-provenance SHA-256 digests during initialization (#938).

### Dependencies

- Update the agent-ui Docker consumer constraint to `^0.19.0` (#1006).

## [0.20.89] - 2026-11-09

### Added

- Automate review artifact coverage bookkeeping with justified exclusions (#1005). Automatically populates expected changed candidate files in `StageExecutionBundle`, verifies that all candidate artifacts are either inspected or explicitly excluded, and fails closed on unreviewed files.
- Support `--exclude-artifact <path>=<justification>` in workflow pipeline review submissions, with anti-forgery blob existence and digest validation against the candidate tree.

### Dependencies

- Upgrade `voku/agent-recall-compiler` to `^0.28.0` with task-scoped intermediate bundle pruning (#457, #264).
- Upgrade `voku/agent-learning` to `^0.19.0` with automated proof re-anchoring (`proposal-reanchor --auto`) and fail-closed pre-policy protection (#192).

### Tests

- Add unit and integration coverage for candidate artifact tracking, justified exclusion submission, comma-delimited reason parsing, and forged exclusion rejection. Update release workflow pins to verified 0.28.0 Recall release.

## [0.20.88] - 2026-11-09

### Fixed

- Reject direct, nested, and dangling symlinked `.agent-loop` scaffold destinations before creating project state, including configuration, tasks, sessions, board and learning paths; recheck link targets at mutation helpers to avoid accidental writes outside the selected project (#999).
- Guide PHP onboarding to stop rather than bypass symlink safety checks in the canonical setup skill (#999).

### Tests

- Cover root symlinks, dangling configuration links, nested learning findings, board/task and demo paths, read-only dry runs, and no-outside-project-write regressions across the PHP 8.3/8.4/8.5 exact-head CI and installed CLI dogfood (#999).
- This fix addresses direct symlink redirection; it does not claim race-free filesystem operations against an adversarial concurrent writer.

## [0.20.87] - 2026-11-09

### Fixed

- Use the developer's explicitly selected language consistently in the PHP project setup plan and evidence-bound apply instructions; `de-DE` is illustrative, never an assumed preference (#995).

## [0.20.86] - 2026-11-08

### Added

- Report the existing Slop Scan policy as read-only, owner-sourced project setup evidence, including path filters and rule overrides without mutating scanner configuration (#981).

### Fixed

- Distinguish genuine historical human Contract approvals from incomplete or reserved `standing:` pseudo-actor metadata when selecting and displaying the revision comparison baseline. Preserve current approval authorization boundaries and suppress false human attribution (#986).
- Require explicitly approved PHP project scaffolding before generating and reviewing the final language-specific setup plan, so `init apply` cannot use stale pre-scaffold evidence (#990).
- Preserve Slop Scan JSON object-versus-array policy shapes and reject malformed nested or explicitly null values with warnings, without writing project configuration (#988).

### Changed

- Clarify prerequisites for source-linked PHPStan notice guidance in the owned ITP context skill (#936).

### Tests

- Cover archived named approval, legacy pseudo-actors, missing approval metadata and rendered CLI decision evidence; check Slop Scan policy projection and installed project recommendations (#986, #981).
- Verify existing source-linked ITP context in CI dogfood without changing its runtime authorization (#930).
- Add malformed Slop JSON shape/null regressions and a tenth exact-head project-init installed CLI dogfood case (#988).

## [0.20.85] - 2026-11-08

### Added

- Investigate bounded, read-only Git history before changing existing code, including historical intent and likely regression origins (#974).
- Extend project-aware PHP initialization to discover Composer `autoload-dev` scope and apply explicitly approved language with evidence checks (#970, #977).
- Offer a safe manual `agent-ui` launch command when its status probe reports a verified non-ready state; the CLI remains usable and no service is started automatically (#976).

### Fixed

- Compare Contract approval revisions against the latest genuine human-approved revision, not an intervening unapproved draft, and expose changes in goal, scope, non-goals, acceptance, validation, behavior anchors, operating-prompt manifest, prompt arguments, and prompt order (#922).
- Preserve bounded history investigation during fast regression and surgical-edit workflows (#979).
- Reject inconsistent `agent-ui status` exit codes before suggesting a launch command, without relaxing human approval boundaries (#976).

### Changed

- Update the `voku/agent-kanban` dependency to 0.4.8 and refresh Docker image pins (#975, #895, #886).

### Tests

- Verify history guidance reaches Codex and Claude runtimes and exercise Finder-only and empty PHP consumers in real installed CLI dogfood (#978, #980).
- Cover cumulative approval deltas, latest named approval, legacy `standing:` actors, prompt order, and safe launch-status handling across PHP 8.3/8.4/8.5, with downstream `agent-ui` candidate browser proof.

## [0.20.84] - 2026-11-07

### Fixed

- Route explicitly requested new local work through the Kanban owner's generated card IDs, independent of `future_work.mode`; select the intended configured board and lane (including required fields), fail closed when no task authority exists, and retain externally assigned IDs and governed approval boundaries. Verify generated IDs via delegated board CLI tests and prevent sequential local ID examples.

## [0.20.83] - 2026-11-07

### Added

- Provide `agent-loop init plan --format=json`, a typed read-only proposal with source-linked map and Composer script candidates, bounded SHA-256 provenance, explicit confirmation requirements, and no configuration writes or implicit execution (#963).

### Fixed

- Emit Composer-installed `vendor/bin/agent-loop` paths in project-aware PHP onboarding recommendations and prove their read-only dry-run behavior in a real installed PHP consumer (#961).
- Ignore nested, unrelated PHPStan `paths` keys when reading project analysis scope; only direct `parameters.paths` is used for project-aware setup recommendations, with installed-consumer regression coverage (#959).
- Align both candidate dogfood workflow pins and immutable release-commit proofs with `voku/agent-recall-compiler` 0.27.0; keep the release-contract tests and approval boundaries intact (#958).

### Changed

- Update released `voku/agent-map` to 0.22.6 and `voku/agent-edit` to 0.6.2 for improved PHPStan exclusion preservation and safer refactor-plan interoperability (#945, #946).
- Update `voku/agent-recall-compiler` to 0.27.0, exposing its explicit, non-mutating exploration capability without implicit model routing or task execution authority (#958).
- Refresh development dependencies `phpstan/phpstan` to 2.3.5, `friendsofphp/php-cs-fixer` to 3.95.29, and `composer/semver` to 3.6.0 (#939, #943, #883).
- Update runtime dependency `helgesverre/toon` to 3.3.0 while retaining its previously selected default wire-format behavior (#955).

### Tests

- Validate the installed Composer PHP setup recommendations, matching release-pinned Recall candidate dogfood, real-project guidance, refactor lifecycles, and PHP 8.3/8.4/8.5 CI on exact release-candidate commits before publishing the release marker.

## [0.20.82] - 2026-11-07

### Added

- Expose read-only, project-aware PHP setup evidence with `agent-loop init recommend --format=json`. Detect literal PHPStan paths and exclusions, Composer autoload, existing Slop Scan ignores, and PHP-CS-Fixer configuration without running project scripts or PHP configuration (#948).
- Ship the `agent-loop-php-setup` coding-host skill for evidence-based proposals, dry runs, and explicitly approved configuration changes. The skill does not introduce another model client or bypass human review (#951).
- Report syntactically safe Composer quality-script names as untrusted setup evidence, without executing or trusting script bodies (#953).
- Integrate the released `voku/agent-recall-compiler` 0.26.0 bounded-choice validation API, with installed-consumer regression coverage. Workflow selection remains opt-in and advisory; there is no implicit model routing (#952).

### Changed

- Remove an unused follow-up budget setting from the discover-only project configuration while retaining the existing no-automatic-follow-up boundary (#931).
- Update development dependency `symfony/yaml` to the 7.4.23 security release (#944).

### Tests

- Cover project-aware setup boundaries, malformed and hostile tooling configuration, installed PHP-consumer skill projection, safe Composer script-name discovery, and the optional Recall bounded-choice API (#948, #951, #952, #953).
- Require exact-head PHP 8.3/8.4/8.5 `composer ci` and relevant installed-consumer GitHub Actions dogfood before tagging this release.

## [0.20.81] - 2026-11-04

### Fixed

- Reconcile stale validation and review evidence during `finish` while preserving current failures and refusing Learning until validation passes.

## [0.20.80] - 2026-11-02

### Added

- Attach source-linked ITP architecture guidance to workflow actor validation and expose advisory ITP context through the normal PHPStan Agent Format path. The existing L2 skill requests exact-symbol context before editing annotated targets; no runtime dependency or behavior change is introduced (#926).

### Tests

- Verify actor-attribution rule metadata, the dev-only Agent Format configuration, and the pre-edit L2 context instructions (#926).

## [0.20.79] - 2026-11-02

### Fixed

- Reject caller-controlled `standing:` actors across Contract approval, review acknowledgement, Learning decisions, and Finding-ID finish boundaries; invalidate legacy pseudo-actor authority and preserve auditable recovery. A named Learning decision can replace a bound legacy reserved decision at the same complete evidence boundary using agent-learning 0.18.39, while ordinary same-binding decisions remain immutable. This does not introduce a standing-approval grant (#879, #919).

## [0.20.78] - 2026-11-01

### Added

- Present Contract approval and revision decisions in the CLI in the configured language, with the exact decision subject, scope, revision changes, available choices, and an evidence-backed recommendation when useful. `interaction.decision_presentation` selects CLI (default) or HTML; the CLI remains the complete fallback when agent-ui is unavailable or its labels use another language (#916).

### Tests

- Cover localized CLI decision output, presentation configuration, Contract revision changes, and fallback behavior while preserving explicit human authority over approvals (#916).

## [0.20.77] - 2026-11-01

### Changed

- Show how a disposable `Evidence.php` file can run explicitly with PHPUnit outside the normal test suite. PHPUnit reports its executable method as a test; the evidence file remains a temporary implementation probe (#908).

### Tests

- Protect intentional returns to the governed Git base and verify that auto-verify observes changed candidate content in an explicitly selected workspace (#908, #852).
- Protect fail-closed candidate submission when a persisted external plan has no Git base. The covered null-base plan is deliberately constructed; no historical occurrence is claimed (#909, #852).

## [0.20.76] - 2026-11-01

### Added

- Expose Recall 0.25.10's optional next-step reflection through the existing prompt dispatcher, with CLI subprocess and integration coverage. It remains advisory and does not become a lifecycle gate (#894).
- Document an opt-in Evidence Lab convention for temporary task-local implementation probes using existing PHPUnit and Run/Session evidence; add candidate-export regression coverage for tracked symlinks and executable file modes. The workflow does not add a new CI stage or prove better independent agent review (#904).
- Clarify when disposable task-local scratch checks are permitted during governed stages and how ignored versus explicitly scoped probes affect snapshot binding, cleanup and reviewer handoff. Scratch work is never implicit authorization outside an approved scope (#907, closes #906).

### Fixed

- Make retired Run state harder to accidentally bypass: reject invalid post-retirement close and pipeline entry, let explicitly approved successor Contracts proceed, reject stage-illegal third review results before opening Attention, and persist/show retirement projection evidence (#865, #869, #870, #871, #872).
- Refresh agent-map after `composer.lock`-only dependency transitions so repository maps do not silently stay stale (#884).
- Avoid leaking temporary scoped-verification exports when validation leaves unreadable directories; cleanup restores access before descending and remains best effort. The new end-to-end test reproduces the prior permission failure (#900, #859).
- Include `--workspace` in mutating agent-stage submission guidance so builders identify the checkout containing edits; omit the hint for read-only and deterministic stages, matching the workspace actually observed by the candidate gateway. This fixes guidance only; remaining candidate-submission cases stay tracked in #852 (#905).

### Changed

- Report bounded raw stdout as context when the front-door JSON-decoding test fails; this improves diagnostics but does not establish that the previously observed intermittent failure is fixed (#903).
- `ExecutionGateway::observeStageCandidate()` returns immutable `ObservedStageCandidate` (`candidateRevision`, `changesOutsideScope`) instead of `string`; typed execution consumers must read `->candidateRevision`. Only the CLI emits the out-of-scope notice. The Execution output-boundary regression checks both ordinary and fully qualified PHP output calls (#899, #859).
- Refresh agent-map / agent-graph release integration and routine locked PHP, Docker and development dependencies; compatibility is covered by the repository's installed-release-set dogfood and PHP CI matrix (#832, #882, #809, #816, #818, #821, #823, #829, #850, #873, #874).


## [0.20.75] - 2026-10-28

### Added

- Let a governed Run end honestly when it can no longer pass its close gates: `agent-loop workflow retire <task-id> --status superseded|abandoned --reason <text> --by <actor>` records a durable, Run-bound retirement and the Run projects as the terminal state `retired` with nothing left to do (`workflow status --expect retired`). It is not a successful close: it is refused for a Run that already has final verification evidence, needs a reason and an actor, changes no Contract, code or board card, and a later Run of the same task is not retired by it. Previously the only exits were an accepted-risk `done` or an open Run that hides live work.

### Changed

- Every third `changes_required` review result of a governed Run (counted across its review stages) opens a human-owned `review_changes_required` Attention carrying the review summary instead of reopening `build`, and no further stage result is accepted until a human resolves it; after the resolution the review stage runs again and the next prompt comes after another three. A failing review is never passed automatically. Before, a Run could loop through unlimited review rounds without a human decision.

### Notes

- Known gaps in `workflow retire`, tracked in #865: retirement is not yet enforced against a later `pipeline` stage, `verify` or `workflow close --accept-risk`; a Contract revised after retirement keeps the Run `retired`; `--by` is not verified; the persisted manifest is not refreshed and text status does not show the retirement reason.
- Documented verify in a shared checkout (`docs/execution-runner-boundary.md`, #859).

### Validation

- `composer ci` passes, including `RunRetirementTest` and `ExecutionReviewRoundCapTest`.

## [0.20.74] - 2026-10-28

### Fixed

- Let deterministic `verify` pass in a checkout shared with other tasks: in the owner checkout the candidate is now the base overlaid with only the approved Contract scope, `verify` compares that scoped tree exactly, and when the workspace differs outside the scope the declared validation runs against an export of the accepted candidate tree (a plain temporary directory, not a Git worktree) so foreign files can neither block a correct candidate nor make a failing one pass. The accepted candidate is re-proved after validation, and in place the whole tree must be unchanged. Explicit candidate worktrees keep the exact whole-tree identity (#858; follow-ups in #859).
- Treat approved scope entries as literal repository-relative paths and refuse unsafe ones, so Git pathspec magic such as `:(exclude)path` or glob characters cannot hide or widen an in-scope difference; normalize hand-written spellings (`./x`, trailing `/`, backslashes, `.` for the whole tree) and let entries that name nothing present contribute nothing.

### Notes

- The export contains tracked files only (no `vendor/`, no `.git`): Contracts whose validation needs dependencies or Git must declare their preparation, and a failure there is a recorded `FAILED` stage.
- Changes outside the approved scope in the owner checkout, including a builder's own, are not part of the candidate and are neither validated nor reviewed; a note is written to stderr. Ignored foreign files are invisible to the detection. Recovery keeps the whole-tree identity.

### Validation

- `composer ci` passes, including `CandidateScopeExportTest` (the false-green regression) and `CandidateWorkspaceIdentityScopeTest`.

## [0.20.73] - 2026-10-28

### Fixed

- Let a host-native builder complete a mutating pipeline stage through `pipeline submit`: for a completing submission the workspace candidate is now observed by Loop itself and recorded as candidate evidence before artifact citations, a claimed `--candidate` that the workspace does not hold is refused with `CANDIDATE_MISMATCH`, and an unclaimed silent revert to the base tree is refused. `blocked`, `failed` and `needs_clarification` stay reportable from any workspace. Previously `--candidate` failed with `MISSING_EVIDENCE` and omitting it left `verify` to fail `CANDIDATE_MISMATCH` with no repair path (#851; follow-ups in #852).

### Validation

- `composer ci` passes, including `PipelineSubmitCandidateEvidenceTest` (11 tests, four of which fail on the previous source).

## [0.20.72] - 2026-10-26

### Fixed

- Support completed-pipeline recovery and deterministic verification against an explicitly selected candidate worktree, while keeping governed Run state in the owner checkout (#843, closes #840).
- Require explicit candidate workspaces to be registered Git worktrees; reject unregistered directories with forged `.git` pointers and preserve valid paths ending in whitespace or LF (#845, closes #844).

## [0.20.71] - 2026-10-26

### Fixed

- Allow safe in-scope symlink fixtures in governed implementation snapshots while binding raw link targets and rejecting unsafe or excluded targets (#841).

### Validation

- `composer ci` passes, including the symlink snapshot regression coverage.

## [0.20.70] - 2026-10-25

### Fixed

- Recover changed approved-scope implementations after a completed execution pipeline through `pipeline recover`, preserving the same Run, Contract, plan and historical evidence. Recovery starts a new build attempt and requires owner candidate observation, fresh independent reviews and current deterministic verification. Reject unsafe paths, symlinks, scope expansion and stale result replay. Active recovery takes precedence over historical verification receipts even when a mode-only change preserves the content snapshot (#836).

## [0.20.69] - 2026-10-25

### Added

- Add Loop CLI cross-package regression coverage for Learning's released semantic skill-target resolver, and lock `voku/agent-learning` 0.18.37 for installed consumers. Unique targets resolve to their scoped skill file; missing and ambiguous mappings remain unresolved.

## [0.20.68] - 2026-10-24

### Security

- Tracked `.agent-loop/githooks.json` and `workflow-hooks.json` shell commands now require an explicit SHA-256 trust record outside the checkout, scoped to the canonical checkout and config path. Missing, changed, malformed, symlinked, or unsafe trust state fails closed. Hook subprocesses receive an allowlisted environment, including Git's temporary `GIT_INDEX_FILE`; `AGENT_LOOP_HOOK_ENV_PASSTHROUGH=1` remains an explicit operator opt-out. Trusted hooks still run with the user's permissions and are not sandboxed.
- `init sync-githooks` and the repository Git integration synchronizer refuse symlinked hook files and hook directories.
- The bundled Codex context hook loads only `tools/agent-loop/vendor/autoload.php`, avoiding execution of repository-controlled `tools/*/vendor/autoload.php` files.
- Workflow approval now requires the exact Contract revision reviewed, in the CLI, `TaskContractStore`, and `WorkflowHumanDecisionService`. Contract creation, revision, and approval are serialized per task and recheck the revision under the lock; callers must re-read the Contract and pass `--revision` / the expected revision.
- Recall sources are rejected when reached through symlinks or outside the configured Recall root. The bytes used for the digest are also the bytes sent to the provider, and fallback Recall is labeled untrusted reference data.
- Configured workflow state roots outside the checkout now require an exact canonical path in `AGENT_LOOP_TRUSTED_EXTERNAL_STATE_PATHS`; derived state paths reject traversal and symlink escapes.
- Loop now requires the first fixed security releases of Edit, Kanban, Learning, Map, Recall, and Session, and its lock and release-set integration tests pin the updated consumer graph so CI cannot pass against pre-fix tags.

### Fixed

- Governed Runs now default to the standard independent-review profile. Successful close for non-manual profiles requires a completed, current review pipeline with fresh reviewer contexts and current candidate-file evidence covering every changed file; explicit `manual` selection remains available.
- Reviewer `PASS` results fail closed when they omit candidate evidence or leave changed candidate files uncovered. Review prompts use the guaranteed first-draft review even when optional engineering lenses are not installed.

## [0.20.67] - 2026-10-20

### Fixed

- Read-only stages after the build (the review roles of every profile that ends in `verify`) are now told that the deterministic `verify` stage executes the Contract's required validation on the exact candidate after them, and that being unable to run it is not by itself a reason to return `blocked` or `failed`. Since #802 `verify` runs those commands, so a reviewer without validation permission no longer needs to stop the plan at Attention for that alone. In a real Runner dogfood (Runner 0.1.6, Loop 0.20.65, declared `composer install` + phpunit + PHPStan in a fresh worktree) the released review stage blocked in 2 of 3 runs for exactly that reason; with the note, 2 of 2 runs passed review and `verify` executed all three declared commands in the worktree. Validation itself is unchanged: a failing command in `verify` still opens Attention.

## [0.20.66] - 2026-10-20

### Fixed

- Bind existing Codex/Claude runtime claims, including negative observations, to typed tested-version, verification-time and proof-run provenance. Unknown or different runtimes remain unverified while repository projection stays independent. Version observation accepts only a complete unambiguous host-specific response and bounds both pipe reads and termination, including children that ignore SIGTERM. Relative PATH matches stay presence-only; completed-output files avoid blocking Windows pipes; historical refutation text is explicitly version-qualified (#805, follow-up to #807). Unit fixtures prove classification and probing, not new host compatibility.
- Run the existing read-only Learning-owned guidance audit for fresh consumers with selected project guidance even when no Learning root exists. Keep Dream skipped, preserve no-input/opt-out behavior, and create only regenerable audit state; candidates still require semantic review and governed authority (#742).

## [0.20.65] - 2026-10-19

### Fixed

- The deterministic `verify` stage now validates the governed candidate instead of only checking cross-package consistency. `ExecutionGateway::runDeterministicStage()` accepts the workspace holding the candidate (an execution consumer's Run worktree; default: the project root), recomputes its `git-tree-v1` identity itself and fails closed with `CANDIDATE_MISMATCH` unless it is the candidate the Run accepted, then executes the approved Contract's validation commands there and records one `VALIDATION` evidence per executed command beside the consistency check's own `consistency` receipt (#801). `PASS` needs that receipt, every declared command to exit 0 and the candidate to be unchanged afterwards; a failing command opens Attention whose message names it and carries its output tail. Before, a candidate that failed its declared validation still completed the plan with a `pass`, because verify never executed the Contract commands; deterministic stages may now carry `VALIDATION` references for exactly those commands, and still never artifacts. Loop's own state root is excluded from the identity. Finish-owned validation shares the same `DeclaredValidationShell`. Fixes #799.
- `workflow plan --by <planner>` no longer projects a ready-made approval command that names the planner as the approver. The text `Next:` line and the JSON `next_action` now use the same explicit-human-actor form as `enter` (`agent-loop workflow approve <task> --by <named-actor>`); the planner stays recorded as `planned_by` provenance. Planning and approval are separate authorities; no actor string is inspected. Fixes #795.
- After `workflow plan --supersede` over a Run bound to an older revision, `enter`/`finish` now route to the human approval of the new Contract revision (`decision_required`, `workflow approve <task> --by <named-actor>`) instead of telling the host to "repair the agent-loop artifact" for `run.contract_revision_mismatch`, which it could never do. The mismatch is still reported, the manifest stays `blocked`, and mutation stays disallowed; a Run that is ahead of its Contract still routes to repair. Reproduces validated `finding.2026-09-15.dd4221`.

### Changed

- Require `voku/agent-kanban` `^0.4.5`, which provides `card create --generate-id` (collision-resistant card IDs) used by the follow-up identity projection below.
- In `future_work.mode=invest`, `workflow context` now projects `future_work.follow_up_task_identity` and the context text names how a follow-up gets its identity: create the card with `agent-loop board card create --generate-id --title <title> --format=json` (agent-kanban `CardIdGenerator`) and use the returned card ID unchanged as the follow-up's task id, instead of a host-chosen "highest number + 1" that independent Git branches compute identically. The workflow skill and `docs/future-work-policy.md` say the same. Requires the agent-kanban release that contains `CardIdGenerator`; a test fails until `composer.json` requires it.

### Added

- `workflow approve` of a fresh Contract now prints a `[NOTE]` (and a JSON `notes` array) saying the execution profile is still selectable, names the currently resolved profile and the `workflow execution-profile <task> --profile ... --by <actor>` command, and that the first `enter` fixes it. No note once the Contract was already approved or a governed Run exists; `next_action` stays `enter`. Fixes #796.

- `commit_msg.examples` in `.agent-loop/githooks.json` declares messages the commit convention must accept (`pass`) and must reject (`fail`). The new `agent-loop githooks verify [--config=PATH]` runs them through the same `CommitMessageValidator` as the `commit-msg` hook (exit 1 and the offending example on a mismatch), and `init doctor` / `init status` report the result as a `Git hook rules:` line. `init doctor` already proved that the hooks are active and current, but not that the rules do what the project says; a forbidden pattern that stopped matching now turns red instead of passing silently. Projects without `examples` see no new line. New `docs/reference/git-hooks.md` explains where commit-message rules are configured, lists every `commit_msg` key and gives generic examples.

- Run the Learning-owned read-only `GuidanceConsistencyAudit` alongside the due SessionStart Dream preview, storing bounded source-backed fact candidates only in regenerable `dream/auto.json`. The default sources are `AGENTS.md` and `MEMORY.md`; `AGENT_LOOP_GUIDANCE_SOURCES` accepts a JSON list of project-relative globs for skills/ADRs. Content changes to those selected files make the review due again. The SessionStart hint distinguishes machine-detected candidates from human semantic verdicts; no Learning records or durable guidance are created, approved, or edited automatically. Covers #742's first non-mutating orchestration slice.

- Add a provider-free Codex 0.157.0 runtime proof for explicit projected-skill consumption. A paired baseline / `$agent-loop-workflow` run captures the real provider requests and requires the package-owned skill-body marker to be absent from baseline and present exactly once after explicit selection. The evidence class is `host_runtime_skill_consumption`; implicit semantic routing, `voku/agent-skills` interaction-skill invocation, and other hosts remain unclaimed.

### Validation

- `composer ci` passes on the merged release candidate; GitHub CI passes on PHP 8.3, 8.4 and 8.5, including installed release-set, governed execution-contract and agent-loop self-shape dogfood.

## 0.20.64 - 2026-10-09

### Changed

- Edit map preparation and post-edit verification go through the `voku/agent-map` 0.22.0 owner API: `EditMapPreparer` rebuilds with `MapPreparationService::rebuild()` and `MapRefresher` refreshes the shared index into the verification bundle with `MapPreparationService::prepare()`. Loop no longer constructs `AgentMapBuilder` or `IndexWriter`. Requires `voku/agent-map` `^0.22.0`, `voku/agent-edit` `^0.4.2`, `voku/agent-learning` `^0.18.32` and `voku/agent-recall-compiler` `^0.25.8`, the releases that resolve together.
- The post-edit map refresh stays inside the `map_paths` / `map_excludes` / PHPStan settings recorded in `request.json`.

### Fixed

- The verification bundle's map copy now carries its relations companion. The previous symbols-only copy could not be read back from a real index, so `post_edit_map_fresh` and `target_resolvable` read `not_run`.
- A deleted target file now fails `target_resolvable` by itself. Deleted indexed files are pruned from the bundle map instead of reported stale, and added or moved files are indexed under their real path.

### Validation

- 26 characterization and regression tests cover missing, current, stale, added, deleted and moved files, differing runtime roots, bundle-local writes, `allowMapRebuild=false` and both gates. Full CI passes, including the installed release-set dogfood against agent-map 0.22.0.

## 0.20.63 - 2026-10-08

### Changed

- Require `voku/agent-map` `^0.21.0` (adds `agent-map watch`, a long-running refresh that keeps the map current; no plan contract changes), with `voku/agent-edit` `^0.4.1` and `voku/agent-recall-compiler` `^0.25.6`, the first releases that accept agent-map 0.21. The installed release-set workflows now build against the agent-map 0.21.0 tag.

## 0.20.62 - 2026-10-08

### Fixed

- Changes to project-root `AGENTS.md` or `MEMORY.md` now make the existing read-only Dream autorun due again. Content fingerprints detect edits, additions and removals while mtime-only changes and unrelated implementation edits remain no-ops. Older autorun state without the guidance fingerprint refreshes once. Dream continues to leave Learning records and project guidance unchanged; configurable skill/ADR sources and guidance-consistency orchestration remain follow-up work in #742.

### Validation

- Autorun regression and boundary coverage passes (14 tests, 83 assertions). Full CI passes across PHP 8.3/8.4/8.5, including PHPStan, installed release-set and governed execution-contract dogfood; the PHP 8.4 suite runs 1,489 tests with 10,231 assertions and retains one existing warning, deprecation and skip.

## 0.20.61 - 2026-10-08

### Fixed

- `init sync-skills` now prunes stale managed project skills when the source set becomes empty. Previously the early return left the final removed skill installed. Manual skills and retained package provenance remain untouched; dry runs leave files and the manifest unchanged, and repeated syncs are idempotent.

### Validation

- Regression coverage checks configured and explicit source roots, dry-run behavior, manual-skill preservation, repeated empty syncs, and retained package entries after `init install-assets`.

## 0.20.60 - 2026-10-08

### Fixed

- The PreToolUse hook no longer denies a command only because a quoted argument contains a tool name after a boundary character. `rg -n "alpha|find " src` or `echo "a; grep b"` were blocked as legacy searches because the pattern looked at the raw text; the legacy-search and in-place-sed checks now ignore literal quoted text while retaining executable command substitutions. Real calls after `&&`, `;` or `|` are still denied. `AgentDisciplineHookTest` covers both directions.

### Added

- Require published Learning `^0.18.31` for transition reasons and guidance-consistency, and Recall `^0.25.5` for task-file security warnings and file-pattern scopes.

- Package instruction fragments may name the project's Learning root with `{{learning_root}}`; `FirstPartyPackageCatalog::resolveProjectPlaceholders()` replaces it with the configured `paths.learning_root` (relative to the project, default `.agent-loop/learning`). Needed by `voku/agent-learning` 0.18.31, whose consumer fragment used to hard-code the default and made a host's generated `AGENTS.md` contradict its own `init.json`. `ProjectInstructionPlaceholdersTest` covers the configured, default and no-placeholder cases.

- `workflow plan` warns when a `--validation` entry chains several commands with an unquoted `;`, `&&` or `||` (JSON `warnings`, a `[WARN]` line in text output; the plan is never blocked). `finish` needs passing evidence for every validation entry on its own (`WorkflowCloseReadinessInspector::validationSnapshot()` matches evidence per entry), so a chain is one all-or-nothing obligation that fails late and, in a mature consuming project, 17 of 46 revised Contracts carried one. Commands inside quotes (`php -r 'echo 1;'`), pipes and an escaped `\;` are not chains.
- The `agent-loop-task-start` skill states the one-command-per-`--validation` rule, and the `agent-loop-review-close` skill tells agents to finish changes, commits and Learning records before the first `finish` and to acknowledge only the exact current report hash, because the blind-spot report is regenerated whenever the implementation or Learning records change.
- The `agent-loop-dream` skill tells agents to give a `--reason` for every finding archive or supersede. Requires `voku/agent-learning` 0.18.31 (`finding-transition --reason`).

- The `agent-loop-dream` skill gains a "Review the guidance for contradictions" section: run `learn guidance-consistency`, add a topic search for contradicting instructions, present one table with a Vorschlag and an empty Urteil column, and change nothing until the human gives a verdict per row. Requires `voku/agent-learning` 0.18.31.
- `init validate --kind=skills` warns about a skill directory without `SKILL.md` (it is never loaded); the exit code is unchanged. `InitValidateCommandTest` covers it, and inverting the check fails the test.

### Validation

- `WorkflowPlanChainedValidationTest` (10 tests): chains with `;`, `&&`, `||` and after a quoted part warn and name the entry; plain commands, quoted semicolons, pipes and `find -exec ... \;` do not; the plan still succeeds. Disabling the detector fails five of them. PHPStan clean.

## 0.20.59 - 2026-10-07

### Added

- Teach the `agent-loop-dream` skill to work the finding backlog in the same pass as the proposal queue: consolidate already-decided findings with `learn finding-reconcile`, list the real backlog with the read-only `learn finding-queue --probe`, then present one table per bucket (resolved in code, rule candidate, guidance line batched by owner, no durable learning) with a take and a reason per row. Each take must rest on a signal or an inspected repository fact, low wording overlap is not proof that a lesson is missing, and nothing changes until a named human decides. Requires the `finding-queue` and `finding-reconcile` commands, which ship in `voku/agent-learning` 0.18.30.

## 0.20.58 - 2026-10-07

### Added

- Teach the `agent-loop-dream` skill to review proposals that are already waiting (candidate or approved), not only new Dream candidates: present one table row per proposal with a take (approve, reject, acknowledge, apply) and a reason, each take grounded in a deterministic signal from `agent-learning`'s read-only `learn proposal-queue` (lineage, same-target proposals, wording already present in the target or in repository guidance files). The take stays advice for a named human, an "already covered" claim needs a repository wording match instead of recollection, and a transition runs only after the human names the decision. Requires the `proposal-queue` command, which ships in the `voku/agent-learning` release after 0.18.28.

- Run the read-only Dream preview automatically at SessionStart when it is due, so guidance maintenance no longer depends on someone remembering it. `WorkflowDreamAutoRun` decides from facts: no previous automatic run, a changed content fingerprint of the Learning inputs Dream evaluates (`findings/`, `proposals/`, `constraints/active/`, `notes/`; mtimes and outcome history are ignored), or a last run older than seven days. The hook shows the numbers under `## Agent Loop Dream` and keeps reminding while review decisions are pending. The preview writes nothing into the Learning root and only a regenerable `<state>/dream/auto.json`, so writing candidates and every approval stay explicit human decisions. `AGENT_LOOP_DREAM_AUTORUN=0` switches it off, a failing preview is reported instead of failing bootstrap, and SubagentStart never triggers it.

### Fixed

- Stop the SessionStart hook from validating the whole Learning root once per attention finding. `LearningCatalog::finding()` revalidates the root on every call, so the Learning backlog hint cost about 0.2s per attention finding: 12.6 seconds with 56 of them on a mature root, now 0.4 seconds. The hint looks every finding up in one `findings()` batch and indexes it, and a source-level guard test keeps per-id `finding()` calls out of the hook.

### Changed

- Make `agent-loop-workflow` the explicit end-to-end implementation front door: a user can ask to implement a governed task without learning Loop's internal packages, while the skill still routes only through `enter` / `finish` and the current `next_action`. No parallel `implement` skill or copied lifecycle policy is introduced.

- Let the existing `agent-loop-workflow` front door route genuinely ambiguous new/governed work to the portable `requirements-interview` specialist after normal entry, while clear tasks skip it. The specialist remains clarification-only: no card mutation, Contract approval, source mutation, implementation, or lifecycle authority moves out of its existing owners.

- Advance the installed engineering-skill dogfood to immutable `voku/agent-skills`
  commit `c9e3b2966dc462c3ae9e9758f8bd39e0e85e7bf8` and prove that `requirements-interview` and
  `review-feedback-repair` project into the clean consumer's Codex, Claude,
  Copilot, OpenCode/agents and Cursor skill roots. Document the corresponding
  `mnapoli/skills` adaptation and rejection boundaries at fixed upstream commit
  `f44250e55fff8e69447a1faa0093fb6298f070ae`.

## 0.20.57 - 2026-10-06

### Changed

- Require `voku/agent-edit` `^0.4.0`, the first release that executes `class_removal_plan@1.0`, so `agent-loop edit refactor` applies and verifies a safe agent-map class removal plan for installed consumers. The installed agent-edit proofs now resolve agent-edit 0.4.x.

### Added

- Add the installed `class-removal` lifecycle scenario to the `Installed agent-edit refactor lifecycle` matrix: a real `class_removal_plan@1.0` runs plan, dry run, stale-plan refusal, apply, map rebuild, verify (`verification-result.json` status `passed`, deleted class and file absent), validation/review/learning evidence and `finish`.

## 0.20.56 - 2026-10-06

### Changed

- Require `voku/agent-edit` `^0.3.0`, `voku/agent-map` `^0.20.0` and `voku/agent-recall-compiler` `^0.25.4` (the first Recall release that accepts agent-map 0.20). `agent-loop edit refactor verify` now forwards agent-edit's residue check: after a method rename, class rename or method removal, remaining non-historical Markdown / Twig / Smarty / Blade mentions of the old symbol make the result `incomplete` (CLI exit 3) until they are fixed or accepted with `--accept-residue=REASON`. The workflow close gate names the open mentions and the two ways forward instead of reporting a bare `incomplete`, and the installed-consumer proofs resolve the released agent-map 0.20.0 and agent-edit `^0.3.0`.

### Added

- Hand open agent-edit residue to the host as structured `host_work`. When an edit bundle is `incomplete` because Markdown/template mentions of the old symbol remain, `workflow status` / the manifest expose `references.verification.host_work` (`kind: edit_residue`) with, per bundle, the file, line, confidence, matched text and byte range of each open mention, the source bundle, and both completion paths (`fix_and_reverify`: fix the mentions and re-run `agent-loop edit refactor verify --bundle=...`; `accept_residue`: `--accept-residue=<reason>`), and `next_action_kind` is `host_work`. Loop only projects the evidence agent-edit already wrote to `verification-result.json`; it does not scan or judge mentions.
- Add the installed `method-rename-residue` lifecycle scenario to the `Installed agent-edit release proof` matrix: rename a method whose README (and CHANGELOG) still mention the old name, verify -> `incomplete` (exit 3, `residue.open == 1`, the changelog mention counted as historical), `workflow status` -> `next_action_kind=host_work` with the structured `edit_residue` work item, `finish` refused while the residue is open, fix the README, re-run verify -> `passed` with `residue.status == clear`, then `finish` completes. A Markdown mention only; this is part of the release confidence for the next Loop release.
- Broaden the installed agent-edit lifecycle proof (`tools/installed-edit-lifecycle.sh` and the `Installed agent-edit refactor lifecycle` matrix) with `property-rename` (`property_rename_plan@1.0`) and `method-removal` (`method_removal_plan@1.0`): each runs plan, dry run, stale-plan refusal, apply, map rebuild, verify, validation/review/learning evidence and `finish` against the released agent-map and agent-edit.

## 0.20.55 - 2026-10-04

### Changed

- Require `voku/agent-edit` `^0.2.0`. `agent-loop edit refactor verify` can now report `incomplete` (`scope_unproven`, exit code `3`) when Git is unavailable and only Map-indexed files could be observed; the governed close gate already treats any status other than `passed` as blocking, so such a bundle cannot close. Receipts and results produced with Git are unchanged. A facade test pins `incomplete`/exit 3 for Git-free Map-scoped evidence and the installed lifecycle proof now asserts a `0.2.x` resolution.

## 0.20.54 - 2026-10-04

### Fixed

- Observe edit evidence through `voku/agent-edit`'s `WorkingTreeSnapshotter` instead of a private copy. The copy reported Git top-level paths for a project that lives in a subdirectory of a larger work tree: `changed_files` in `agent-result.json` held `app/src/...` paths (and counted changes outside the project), so the `php_lint_changed_files` gate looked for files that do not exist and silently had nothing to lint. Regression tests cover the receipt paths and a post-edit syntax error in a subdirectory project.

### Removed

- Remove `voku\AgentLoop\Edit\WorkingTreeSnapshotter` and `WorkingTreeSnapshot` (internal classes now owned by `voku/agent-edit`).

## 0.20.53 - 2026-10-04

### Changed

- Extract the deterministic refactor mutation subsystem into `voku/agent-edit` `^0.1.0`. `agent-loop edit refactor` and `edit refactor verify` are now thin governance facades: Loop keeps the explicit task id, the `.agent-loop/edit/<task>` bundle and map-index defaults, the `ExecutionContractStore::assertReadyForMutation` gate, the shared project mutation lock and workflow evidence. Plan decoding, provenance validation, preflight, the transactional apply, receipt (`execution.json`) writing and receipt verification (`verification-result.json`) run through the public `voku\AgentEdit\EditEngine` API. The CLI contract, stdout, exit codes and bundle/receipt schema are unchanged.
- Remove the duplicated implementation under `src/Edit/Refactor` (plan documents, evidence classes, the shared transaction applier, six adapters, four verifiers) and the tests that moved with it; unsupported plan types and contract versions are rejected by `agent-edit`'s capability registry before any source is read.
- `MethodRenameEditRunner` applies its replanned rename through `EditEngine::apply()`.

### Added

- Add `tools/installed-edit-lifecycle.sh` and the `Installed agent-edit refactor lifecycle` workflow: installed-consumer proofs of method rename, class rename, class move and method move through plan, dry run, stale-plan refusal, apply, map rebuild, verify (asserting the verification kind), validation/review/learning evidence and `finish`.

## 0.20.52 - 2026-10-02

### Added

- Add `RunManifestProjector::projectMany()` for multi-task read consumers. One explicit batch reuses project-wide Map/Search readiness, repeated artifact digests (including a large Search SQLite index), and the Session inventory while preserving the existing governed/ephemeral/ambiguous Session selection semantics; all batch observations are discarded when the call returns or throws, so ordinary `project()` calls and later batches stay fresh (#666, #667).
- Add the provider-free routing-hint experiment harness for bounded specialist-routing research. Candidate resolution comes from the existing managed subagent source, receipts contain only sanitized observable facts, and the Codex runtime proof covers baseline/hinted `spawn_agent` plus `wait_agent` without moving lifecycle, approval, mutation, or Learning authority into the experiment (#646, #651).

### Changed

- Let `.agent-loop/init.json` persist multiple local `extra_skills_roots` as part of the owner-computed desired skill set. `install-assets`, default `sync-skills`, status/doctor/host-status and typed setup planning now share those roots; removing one from config makes its managed entries stale, while CLI `--extra-skills-root` remains an invocation-only additive override (#671).
- Align the installed engineering-skill dogfood with the pruned 15-skill `voku/agent-skills` catalog at immutable commit `4456571e12aa65ab3cbd48160e0f4657913d6627`, including the review-time repository/stdlib/native/installed-dependency replacement verification from agent-skills #67. The always-on discipline no longer routes generic PHP work to the removed `php-best-practices` cookbook; it routes strict PHP analyzer/type-contract work to `php-static-analysis`, runtime syscall diagnosis to `linux-strace`, and leaves ordinary framework/language knowledge to repository evidence and current owner documentation.
- Keep lifecycle `next_action_kind` treatment in the managed AGENTS router as the single always-on authority and remove the duplicated treatment list from the always-injected discipline body. The measured injected path shrank by 371 bytes / 8 lines while preserving the router contract; the separate human-authority mention of `decision_required` remains intentional (#663, #665).

### Validation

- PR #651 exact head `90974dc4b0879decb81cc751eaf0d957efc06f51` passed CI, Codex runtime proof, release upgrade/resume, acceptance-criteria and prompt-primitives dogfood, and all four installed refactor lifecycle workflows.
- PR #665 exact head `0184fc34415a0da022b2307aa1003fc6cb1039d4` passed CI, Codex runtime proof, release upgrade/resume, acceptance-criteria and prompt-primitives dogfood, and all four installed refactor lifecycle workflows.
- PR #667 exact head `fb0f8425650193de5999486b9331ba6d27262cc2` passed PHP 8.3/8.4/8.5 `composer ci`, deterministic slop review, installed release-set and governed execution-contract dogfood, Self-Shape, release upgrade/resume, acceptance-criteria and prompt-primitives dogfood, and all four installed refactor lifecycle workflows.

## 0.20.51 - 2026-09-30

### Changed

- Require released `voku/agent-map ^0.18.3`, the first supported Map floor that combines structured `PHPAttributeExpression` consumption with parser 0.22.7 AST-only source-bound constant handling and key-preserving attribute-array rendering.
- Advance the four installed refactor lifecycle proofs to exact released Map 0.18.3 / target commit `17b5ee02a75ac7fa4b5281b85ef78877df2fb8ec`, so the proof graph matches the package floor instead of constructing an unsatisfiable 0.18.0 path repository.

### Validation

- PR #659 exact head `e4ac8fbb780c804ae8456f5d4baa160723b29742` passed PHP 8.3, 8.4 and 8.5 CI, installed release-set dogfood resolving `voku/agent-map 0.18.3` with `voku/simple-php-code-parser 0.22.7`, deterministic slop review, release upgrade/resume, acceptance-criteria and prompt-primitives dogfood, all four installed refactor lifecycle workflows, Self-Shape, and AccessLint.
- The resulting `main` head `0e25dd9f70c765b1643c844eaac5b3c40ee127a0` passed push CI on PHP 8.3, 8.4 and 8.5, installed release-set dogfood, and deterministic slop review before this release preparation.

## 0.20.50 - 2026-09-30

### Added

- `agent-loop-dream` package skill: how to run the Dream maintenance review, triage its warnings and candidate decisions, and hand every decision to a named human. It states the exact flag semantics (`--write-candidates` never combines with `--dry-run`; `--report` writes the JSON report) and adds no Dream policy beyond the released `voku/agent-learning` contract.
- `agent_learning_dream` and `agent_learning_dream_write_candidates` targets in `resources/make/agent-loop.mk`. The review target always passes `--dry-run`; only the explicit write target passes `--write-candidates`. Both run through the host `AGENT_LOOP_RUN` boundary and honor `AGENT_LEARNING_ROOT` (empty means auto-discovery), `AGENT_DREAM_REPORT`, and `ARGS`. A host that already defines targets with these names should drop its copies when it adopts this include.

### Changed

- The `agent-loop-dream` skill names `learn proposal-approve`, `learn proposal-reject` and `learn proposal-acknowledge` as separate alternatives instead of a `|` list that reads as a shell pipeline when copied; the `--by` and real-reason requirements are unchanged (#655, from the review of #654).

### Fixed

- Restore the `0.20.49` changelog section to its chronological place; it had been appended after the `0.0.1` entry at the end of the file, so the tag workflow's substring check passed while the section was unreadable in context.

### Validation

- PR #654 exact head `8f4f93d4f3911781915809883d71b411f98514d5` passed CI on PHP 8.3, 8.4 and 8.5, the slop review, release upgrade/resume proof, acceptance-criteria and prompt-primitives dogfood, and the installed refactor lifecycle workflows (24 checks passed, 2 skipped from an earlier run of the same workflow).
- PR #655 is a documentation-only wording change to the same skill.
- The resulting `main` head `9f669ee430b99c8f15b00ff55902eba04faa7999` passed push CI before this release preparation.

## 0.20.49 - 2026-09-29

### Added

- Project `prompting.language` and `prompting.blindspots.tone` preferences from `.agent-loop/init.json` into workflow context, prompt envelopes, explicit review commands, and finish-prepared review prompts. Review commands also accept an optional per-review focus through Recall's public API.
- Support the evidence-bound `unflinching` review tone while preserving audit status, machine-readable tokens, and human decision authority.

### Fixed

- Keep the Cursor authority hook's JSON output free of PHP 8.4 warnings from redundant global `use` declarations.

### Changed

- Require released `voku/agent-recall-compiler ^0.25.1` for review prompt presentation options and update candidate dogfoods to that minimum release.

## 0.20.48 - 2026-09-28

### Changed

- Update the isolated Slop evidence consumer to `voku/slop-scan 0.1.11`, including the upstream structured-failure-record refinement, and keep `php.generic-array-casts` policy scoped instead of blanket-baselining scanner noise. Test-only transport/assertion decodes are excluded by consumer configuration, explicit reviewed production boundaries are documented, and genuine weakly typed bags remain visible (#635, #643; voku/slop-scan#53, #54).
- Report Codex selected-subagent read-only enforcement as `degraded` rather than `supported` after the Codex 0.157.0 runtime proof showed that a projected `sandbox_mode = "read-only"` did not prevent writes. Keep the native projection explicit while limiting the negative enforcement claim to the observed runtime boundary; hooks, MCP, and parent-override interaction remain separate evidence surfaces (#618, #647).

### Validation

- PR #643 exact head `fe6b7894214057f361a6e45729c3d2ce15804c13` passed CI, release upgrade/resume proof, acceptance-criteria and prompt-primitives dogfood, and installed refactor lifecycle workflows while consuming slop-scan 0.1.11.
- PR #647 exact head `c1fdde346e4ac5bc3a4786c602f8c1b1f117cdc5` passed CI, the Codex runtime proof, release upgrade/resume proof, acceptance-criteria and prompt-primitives dogfood, and installed refactor lifecycle workflows.
- The resulting `main` head `bb377053cba4c23af8fc5af75e8fdb28da216775` passed push CI before this release preparation.

## 0.20.47 - 2026-09-27

### Fixed

- Reconcile linked default-topology `BLOCKED` cards after a governed Run has completed. The Run remains `complete`, but canonical routing now surfaces `board.active_after_run_complete` through `agent-kanban` instead of incorrectly collapsing to `next_action=none` (#628, #629).
- Preserve the existing boundary for custom boards and `VERIFY`: custom lanes do not gain inferred lifecycle meaning merely from their names, and `VERIFY` continues to converge without this reconciliation signal (#628, #629).

### Validation

- PR #629 passed PHP 8.3, 8.4, and 8.5 CI, Self-Shape, governed execution-contract dogfood, installed release-set dogfood, acceptance-criteria and prompt-primitives dogfood, release upgrade/resume, all installed refactor lifecycles, deterministic slop review, AccessLint, and CodeRabbit review.
- The resulting `main` push also passed PHP 8.3, 8.4, and 8.5 CI, installed release-set dogfood, and deterministic slop review.

## 0.20.46 - 2026-09-27

### Fixed

- Keep Claude Code repository hooks in project scope: `CLAUDE_CONFIG_DIR` no longer redirects repository-managed hook projection away from `<repo>/.claude` (#623, #624).
- Preserve unrelated Claude project hooks and settings while syncing, adopting, migrating, or uninstalling agent-loop registrations. agent-loop now owns only its canonical command handlers and records their provenance separately instead of treating the shared `settings.json#hooks` object as wholly owned (#623, #625).

### Changed

- Document Claude Code 2.1.277+ `AGENTS.md` support accurately as the built-in `agents-md` fallback. agent-loop keeps `CLAUDE.md` with `@AGENTS.md` as the deterministic repository-level entrypoint rather than depending on fallback or per-user plugin behavior (#623, #626).
- Live Claude hook and instruction consumption remain runtime evidence boundaries; repository projection alone is not claimed as host execution proof (#623, #625, #626).

### Validation

- PR #626 and the resulting `main` push passed PHP 8.3, 8.4, and 8.5 CI, deterministic slop review, and installed release-set dogfood after the Claude wording correction; the PR run also passed Self-Shape, governed execution-contract dogfood, acceptance-criteria and prompt-primitives dogfoods, refactor lifecycles, and release upgrade/resume proof.

## 0.20.45 - 2026-09-26

### Added

- Independent review stages can require a fresh host execution context. The execution plan now distinguishes `reuse_allowed` from `fresh_required`, carries bounded opaque `context_id` lineage through `StageResult`, and fails closed when a successful independent review reuses its direct agent predecessor context (#621, #622).
- `StageExecutionBundle` and pipeline projections expose both `context_policy` and the derived `context_id_required` contract so external runners know exactly which stages must report context identity without inferring policy from role names (#622).

### Changed

- Missing fresh-context evidence blocks successful review progression, while `blocked`, `needs_clarification`, and `failed` outcomes can still surface typed Attention instead of being suppressed by the isolation gate (#622).
- Existing execution-plan payloads keep their prior digest when they use the default reuse policy; provider/session spawning remains owned by the external runner or host rather than agent-loop (#622).

### Validation

- PR #622 passed PHP 8.3, 8.4, and 8.5 CI, Self-Shape, deterministic slop review, installed release-set and governed execution-contract dogfoods, acceptance-criteria and prompt-primitives dogfoods, refactor lifecycles, and release upgrade/resume proof.

## 0.20.44 - 2026-09-24

### Added

- `WorkflowDreamService` gives embedding hosts (agent-ui, runners) Dream through Loop: it resolves the repository's Learning root from the project layout and runs agent-learning's typed `DreamService`, returning a `WorkflowDreamReport` with the unchanged `DreamOutcome`. `preview()` writes nothing; `writeCandidates()` writes only candidate Proposals, which still need the existing human review before becoming guidance. Loop adds no Dream policy. `agent-loop learn dream` keeps working as before through the CLI pass-through.

### Changed

- Require `voku/agent-learning ^0.18.25` for the typed `DreamService`.

### Validation

- Local `composer ci` passed (1391 tests, PHPStan and dogfood gates) against the 0.18.25 candidate; exact-head PR CI against the released `voku/agent-learning 0.18.25` is the release gate.

## 0.20.43 - 2026-09-23

### Fixed

- The generated hook runtime (used by Git hooks and the make fragment's default `AGENT_LOOP_RUN`) runs in place inside a container only when the checkout being worked on is located at the declared workdir; a different container that merely has the same path now uses the normal compose/docker/host resolution (#608, #609).

## 0.20.42 - 2026-09-23

### Changed

- When the including Makefile defines no `AGENT_LOOP_RUN`, the package make fragment runs its targets through the generated Git hook runtime: in the container declared by `runtime.container` in `.agent-loop/init.json`, otherwise on the host. A host-defined `AGENT_LOOP_RUN` still takes precedence, and without a generated hook library targets run directly on the host as before (#607).
- Documented that only targets calling `AGENT_LOOP_RUN` (`agent_workflow_*`) are routed this way, and how the hook library decides it is inside the declared container (#607).

## 0.20.41 - 2026-09-23

### Fixed

- Declare a project's container runtime once in `.agent-loop/init.json` (`runtime.container`: service, image, workdir, user). `init sync-githooks` resolves each value as explicit flag > declared runtime > value already in the generated hooks environment, so `init install-assets` and fresh clones no longer silently move a container-bound project's Git hook checks onto the host (#606).
- Generated Git hooks pass the container workdir to `cd` as an argument instead of interpolating it into shell source, so a quote in the workdir can no longer skip the configured check; `runtime.container` values with control characters are rejected, and the docs state the host fallback when Docker or the configured container is unavailable (#606).

## 0.20.40 - 2026-09-23

### Changed

- Make Run learning close-out sparse: `--learning-reason` / workflow `--reason` are optional context, Finding evidence implies `findings_recorded`, a follow-up reference implies `follow_up_required`, and `no_durable_learning` remains an explicit cheap decision instead of an inferred default (#602).
- Make Recall close-out event-driven: matching Recall selection events remain required machine evidence, while guidance outcomes are optional judgments; unjudged selected guidance is neutral, and selected Constraints stay outside the guidance-usefulness gate (#604).
- Require `voku/agent-learning ^0.18.24` and `voku/agent-recall-compiler ^0.25.0`; candidate dogfood and owner-boundary guards follow the same released floors (#602, #604).

### Fixed

- Keep the Loop consumer compatible with Learning 0.18.24's nullable decision reason and with PHPStan 2.2.15's stricter test diagnostics (#603).

## 0.20.39 - 2026-09-23

### Added

- Report relevant LearningNotes that Recall withheld because their repository evidence needs review as an advisory `learning_maintenance` item on `finish` (JSON and text). It changes no lifecycle state, blocker, or next action and carries no authority to republish or retire (#599, #457).

### Changed

- Require `voku/agent-learning ^0.18.23` (decision-time guidance outcome attribution and the attributable-helpful audit set) and `voku/agent-recall-compiler ^0.24.0` (`helpful` outcomes require attribution; `suppressedLearningPrecedents()`); minimum-release guards and candidate dogfood follow Recall 0.24.0 (#599).
- The learning-boundary skill explains honest outcome attribution and the maintenance item (#599).

## 0.20.38 - 2026-09-23

### Changed

- Run CI diagnostics only on explicit dispatch instead of duplicating the normal pull-request validation matrix.
- Skip the expensive Self-Shape lifecycle chain for release-marker and documentation-only pull requests while retaining a successful applicability check.
- Remove an accidental output marker from the changelog.

## 0.20.37 - 2026-09-23

### Fixed

- Complete the typed lifecycle continuation and recovery-convergence projections while preserving opaque project commands.
- Keep release-set and shipped-hook dogfood aligned with repository-root execution and fresh-worktree executable resolution.

## 0.20.36 - 2026-09-23

### Fixed

- Make package-owned Git hooks resolve the installed Composer wrapper or the repository's `bin/agent-loop` when generated hook environment metadata is unavailable.

## 0.20.35 - 2026-09-23

### Fixed

- Raise the agent-loop CLI process memory limit to 512 MB before front-door execution when the configured limit is lower.
- Keep the discipline dogfood compatible with repository-root-resolved shipped hook commands.


# Changelog

All notable changes to this project will be documented in this file.

## 0.20.34 - 2026-09-22

### Fixed

- Resolve shipped Claude and Codex hook commands from the repository root so
  hooks continue to work when the host invokes them outside that root.
- Keep the discipline dogfood aligned with both supported shipped hook command
  forms.

## 0.20.33 - 2026-09-22

### Added

- Expose owner-produced typed executable, argv, and template projections for
  Loop-owned continuations alongside the legacy `next_action` contract.

### Fixed

- Keep opaque project-owned validation and recovery commands untyped instead of
  reconstructing argv by parsing rendered command text.

## 0.20.32 - 2026-09-22

### Changed

- Require the released `voku/agent-recall-compiler ^0.23.0` consumer baseline and keep the candidate Recall proofs on that same owner release.

### Fixed

- Give standalone external-L1/LLM experiment option parsers unique helper names so the repository-wide deterministic slop gate no longer reports duplicate global function signatures.

## 0.20.31 - 2026-09-21

### Added

- Add command-specific help for every `agent-loop init` subcommand, including
  `help`, `--help`, and `-h`, with side-effect-free usage and ownership context.

## 0.20.30 - 2026-09-21

### Added

- Dogfood the released Learning-owned `agent-skill-promotion` through normal
  consumer setup, validated Finding classification, bounded consolidation, and
  human-reviewable Proposal import.

### Fixed

- Keep the Learning consumer projection count aligned with the released
  `agent-skill-promotion` skill.
- Allow the full Composer gate enough time for the repository's PHPStan-backed
  PHPUnit fixtures to complete.

## 0.20.29 - 2026-09-20

### Added

- Surface an optional human observation affordance after a completed governed Run, pointing to `agent-loop learn capture` without changing lifecycle authority.

## 0.20.28 - 2026-09-20

### Changed

- Compile durable workflow handoffs through Recall's typed `InlineCompileTask + OperatingPromptRequest + CompileRequest -> RecallCompiler::compile()` owner API instead of reconstructing Recall CLI tokens.
- Remove the final shared Recall CLI callback from `WorkflowCli` and dispatcher wiring; require the released Map `^0.18.0` and Recall `^0.22.0` floors.

## 0.20.27 - 2026-09-20

### Changed

- Keep the canonical lifecycle authority (`state`, `next_action`, and `next_action_kind`) in bounded workflow context under budget pressure; unverified candidate context is pruned first and impossible authority budgets fail closed.
- Remove the remaining external workflow add-on paths from the package-owned setup and diagnostics surface.

## 0.20.26 - 2026-09-20

### Changed

- Require `voku/agent-map ^0.17.0`, delegate bounded missing/stale Map preparation to `MapPreparationService::prepare()`, and delegate reconciliation of an already-existing optional Search projection to `SearchMaintenanceService::refreshIfPresent()`, removing Loop-owned Search store/chunk/snapshot choreography.
- Require `voku/agent-recall-compiler ^0.21.0`, the released Recall line compatible with Map `^0.17.0`, and move candidate Recall fixtures to that floor so the pre-1.0 hard cut remains installable without compatibility unions or VCS fallbacks.

### Fixed

- Keep optional Search fail-closed after PHPStan-backed Map preparation: when the Map owner refreshes a broader stored semantic scope, Loop leaves the existing Search snapshot untouched so readiness reports it stale instead of advancing a partial Search index to the new Map fingerprint.

## 0.20.25 - 2026-09-19

### Changed

- Require the released agent-map `^0.15.0` preparation-owner baseline and agent-recall-compiler `^0.18.0` consumer baseline.

### Fixed

- Treat the package-owned Make include as the canonical agent workflow/asset surface in `init doctor`, and report deterministic integration conflicts when a host redeclares package-owned targets instead of using `AGENT_LOOP_RUN` or supported configuration variables.

## 0.20.24 - 2026-09-19

### Fixed

- Surface Learning-owned candidate Finding review attention in SessionStart instead of silently dropping it; the hint remains an observation, never a blocker or inferred next command (#513, #527).

### Changed

- Require `voku/agent-learning ^0.18.21` for the released self-describing human Finding intake and fail-closed classification boundary (#131, #132, #513, #527).

## 0.20.23 - 2026-09-19

### Fixed

- Preflight the complete pending release-tag set and publish it atomically, so an unavailable credential cannot leave a partial batch of immutable tags behind.

## 0.20.22 - 2026-09-19

### Fixed

- Keep marker-target changelog validation reliable under Bash `pipefail` when the required heading appears before the rest of a large changelog.

## 0.20.21 - 2026-09-19

### Fixed

- Make marker-driven release tagging idempotent for historical tags already pinned to their declared target, while retaining strict validation before any new tag is created.

## 0.20.20 - 2026-09-19

### Added

- Ship generic `agent_workflow_*` Make targets in the package include, including an explicit `AGENT_LOOP_RUN(command, target, user)` host hook. Consumers can retain their own runtime boundary while reusing the canonical lifecycle argv surface instead of copying wrappers.

## 0.20.19 - 2026-09-19

### Added

- Add `agent-loop learn capture`, a simple role-neutral front door to the released `agent-learning` candidate Finding API. It accepts plain evidence and creates only an unverified candidate; a named reviewer must supply an explicit conclusion before the existing Learning classification, Dream, or promotion paths can consider it validated.

### Changed

- Require `voku/agent-learning ^0.18.20` for the released owner capture and reviewer-validation API.

## 0.20.18 - 2026-09-17

### Added

- Add typed Command Catalog (`CommandId`, `CommandGroup`, `CommandOwner`, `CommandDescriptor`, `CommandCatalog`) as single authoritative source of Dispatcher-level command identities and metadata (#504).
- Add `agent-loop commands [--format=text|json|toon]` for machine-readable and grouped human discovery of available commands (#504).
- Add deterministic drift-prevention test `CommandCatalogTest` enforcing that all `CommandId` cases are registered and advertised in usage (#504).

### Fixed

- Prevent Dispatcher/help drift by rendering `printUsage()` dynamically from `CommandCatalog`, directly restoring the missing `githooks` command in help (#504).
- Remove hardcoded, drifting subcommand lists for delegated external packages (`learn`, `session`, `map`, `board`, etc.) from top-level usage (#504).

## 0.20.17 - 2026-09-17

### Fixed

- Reconcile validation before review handoff in `WorkflowFinishValidationConvergence`, ensuring failed validation blocks review and is not prematurely swept into reconciliation (#500, #502).
- Surface completed-Run / active-card reconciliation (`board.active_after_run_complete`, `next_action_kind: host_work`, authority: `agent-kanban`) instead of false `none` when linked default-topology card remains in DOING (#503).

## 0.20.16 - 2026-09-17

### Added

- Add `WorkflowHookRunner` to execute repo-defined lifecycle hooks (`enter`, `finish`, `approve`) from `.agent-loop/workflow-hooks.json` or `.agent-loop/githooks.json`.
- Add structured JSON output support (`--format=json` and `--json`) across workflow commands (`workflow plan`, `workflow approve`, `workflow status`, `workflow close`) for deterministic coding-agent interactions.
- Provide structured JSON error payloads when `--format=json` or `--json` is requested instead of writing raw text to STDERR and returning empty STDOUT.
- Accept `--json` and `--toon` flags directly in `workflow status` and `--json` in `workflow approve`, `workflow plan`, and `workflow close`.
- Direct `enter`, `finish`, `quick`, `repair`, and `pipeline` to `HostFrontDoorApplication` in `Dispatcher` to ensure programmatic front-door invocations inherit human-decision projection, review HTML generation, and finding adaptation.

### Fixed

- Automatically reconcile discovery and repair stale entries in `WorkflowRunPreparer` during `enter` and `finish`, preventing `agent-loop map refresh` interruptions for coding agents.
- Support map preservation and search database refresh in `WorkflowRunPreparer`.
- Ignore `.superseded-<hash>` suffix in `AgentLoopVerifier` when verifying recall directory task ids.
- Verify all matching non-empty edit bundles for a task and ignore empty directories in close-readiness gate (`finding.2026-09-16.5c4992`).
- Cap `stale_entries` in `RunManifestProjector::mapReference` to 10 entries max (with count and omitted metadata) to eliminate manifest token explosion for coding agents.

## 0.20.14 - 2026-09-16


### Added

- Expose owner-backed workflow progress (`RunProgressProjector`, `RunProgressProjection`, `RunProgressStep`) for presentation consumers (`voku/agent-loop#490`, PR #493).

### Fixed

- Verify refactor renames by token cursor rather than shifted byte offsets: `RefactorVerifyCommand` now searches for each replacement from a monotonic cursor and asserts the rewritten source still holds at least as many occurrences as the plan applied.
- Stop governed Run preparation from replacing a shared agent-map index: when the Contract scope is not indexed, `WorkflowRunPreparer` patches it into the existing index with a builder of the same backend (structural-only or semantic), and leaves an index whose backend it cannot reproduce untouched with a repair message. One scoped file outside the indexed paths previously overwrote a full semantic index with a scope-sized structural build, so later map queries, planners and Recall evidence saw only that Contract's files.
- Attribute Recall outcomes to Learning owner in run evaluation.

## 0.20.13 - 2026-09-15

### Fixed

- Let `memory validate` / `memory review` accept a MEMORY.md table whose header cells an editor padded to align columns: `MemoryPromotionAnalyzer` now compares the parsed, trimmed header cells with the supported columns, as the separator check already did. Wrong, missing, extra or reordered columns still fail.

## 0.20.12 - 2026-09-15

### Added

- Gate code style in `composer ci` through PHP-CS-Fixer (`composer cs`, repaired by `composer cs:fix`) with a checked-in PER-CS 2.0 config that encodes the repository's existing `fn (` and multi-line empty-body conventions, so style drift fails CI instead of relying on agent guidance.
- Run the slop-scan lint (`composer review:slop`) inside `composer ci`, installing its isolated tool project first.

### Changed

- Classify `agent-guidance-maintenance`, `agent-learning`, and `agent-loop-dogfood` as agent-loop maintainer-only skills in `PackageResources`; the first-party export catalog and `init install-assets` no longer project them into consuming repositories.
- Compute one desired managed asset set per resolved init config: `AgentAssetSourcePaths::fromConfig()` carries `package_skills` / `package_subagents`, and `install-assets`, `sync-skills`, `sync-subagents`, `status`, `doctor`, and `host-status` resolve it through the managed skill/subagent source resolvers.

### Fixed

- Enforce the in-process PHPStan container constraint on the resolved ancestor chain: `NoInProcessPhpstanRuleTestCaseRule` now reports every `PHPStan\Testing\PHPStanTestCase` descendant, so `TypeInferenceTestCase`, an intermediate base class and its children no longer pass analysis where only a direct `RuleTestCase` parent was caught.

- Repoint approved guidance `proposal.2026-08-14.011` (Learning evidence detection) from the removed `bash tools/self-shape-dogfood.sh` to `php tools/self-shape-dogfood.php`. Recall refused to compile any governed task that selected it, so `agent-loop enter` could not prepare a Run on `main`.
- Let governed contracts whose approved work deletes a scoped path close: `ImplementationSnapshot` records a scoped path that is gone from the working tree but tracked at the Contract `base_commit` (`GitWorkTree::tracksPathAt()`) as an explicit `deleted` entry. The entry is hashed only when non-empty, so persisted digests stay valid; a missing path without that proof still fails closed.
- Stop `init sync-skills` / `init sync-subagents` without explicit roots from pruning package copies that `install-assets` projected for the same config. Default mode still copies only the configured project root, keeps retained entries' manifest records verbatim, and prunes only entries outside the desired set, so disabling package assets removes their copies. Explicit roots stay root-exact.
- Stop `init status` and `init doctor` from treating `package_skills: false` / `package_subagents: false` as enabled, and from re-adding first-party manifest entries outside the desired set (`ManagedAssetExpectationResolver` removed).

## 0.20.11 - 2026-09-14

### Added

- Project method details from compiled Recall navigation facts in `WorkflowContextCommand`: renders method names and line numbers (`BundleFoo::doWork() — src/Foo.php:12`) directly from recall facts, removing archaeological grep calls for method locations.
- Formalize canonical closed-loop learning ladder and GH-457 proof in documentation: deconstructs the fast Evidence Loop (`Finding -> LearningNote -> Recall -> Decision`) from the durable Promotion Loop (`Dream -> Proposal -> Human Approval -> Constraint/Skill -> Mechanical Enforcement -> Guidance Retirement`).
- Record validated findings `finding.2026-09-14.481001` (constraint alias falsification) and `finding.2026-09-14.483001` (package skill semantic drift).

### Changed

- Bump `voku/agent-learning` to `^0.18.15` to consume typed `CorpusAnalyticsService`, strict retirement categorization (`CAPTURED_IN_TARGET_HOME`, `COMPILED_DOWN_TO_ACTIVE_CONSTRAINT`), and stale applied guidance proof diagnostics.
- Set Composer `process-timeout` to 900 seconds in `composer.json` so full test suites pass without ambient environment variable workarounds.

### Fixed

- Enforce in-process PHPStan `RuleTestCase` constraint through resolved names: `NoInProcessPhpstanRuleTestCaseRule` resolves AST class names through PHPStan Scope so aliased imports (`use PHPStan\Testing\RuleTestCase as BaseRuleTestCase;`) are caught deterministically (#481, #482).

## 0.20.10 - 2026-09-14

### Fixed

- Use the owner repository's checked-out first-party skill roots during `init install-assets` instead of falling back to installed vendor copies, so maintainer repositories install their current local resources without duplicate skill IDs or mixed package-version source truth.

## 0.20.9 - 2026-09-13

### Added

- Add typed repository setup contributor projection (`RepositorySetupContributor`) and projector (`RepositorySetupContributorProjector`), deriving asset contributor scopes (`consumer`, `owner_repository`, `project`, `local`) and asset counts (`skillCount`, `subagentCount`, `instructionCount`) directly from resolved source truth and first-party instruction exports.
- Expose typed contributors on `RepositorySetupProjection` and render contributor summaries in `InitHostStatusCommand` CLI output.
- Add `ManagedSubagentSourceResolver` to resolve managed subagents once with provenance and lazy definition validation across setup planning and drift checks.

### Changed

- Resolve managed skill and subagent sources once during setup planning rather than repeatedly rediscovering asset sources across planning, installer provenance, and overview readiness.
- Preserve real-host Task-B evidence receipt in dogfood documentation without changing behavioral attribution.

### Fixed

- Prefer owner repository checked-out skill sources over vendor fallbacks when resolving exportable skills in first-party packages.
- Honor configured package asset policy (`package_skills: false`, `package_subagents: false`) in typed setup plans and managed asset drift projections so disabled package assets are not planned or claimed.
- Align active Recall compatibility proofs with the supported `^0.17.7` owner floor while preserving historical Map 0.10 compatibility boundaries.

## 0.20.8 - 2026-09-13

### Added

- Add `FirstPartyPackageCatalog` as the single owner of first-party workflow package roots, scoped asset exports, and composed project instructions.
- Support consumer vs. owner repository scoping during asset installation: consuming projects receive only consumer-facing skills (`agent-learning-consumer`, `agent-learning-note`, `agent-hard-constraint-author`, `agent-learning-ctx-evidence`, `agent-recall-consumer`, Loop core skills), while owner repositories receive their respective maintainer skills (`agent-learning-maintainer`, `agent-recall-compiler-maintainer`, `agent-session-maintainer`).
- Compose consumer instruction fragments from first-party packages (`voku/agent-learning`, etc.) into `AGENTS.md` within the managed router marker block without touching project-owned text.

### Changed

- Raise dependency floors to `voku/agent-learning ^0.18.10`, `voku/agent-recall-compiler ^0.17.7`, and `voku/agent-session ^0.7.1` to consume typed `PackageResources` skill and instruction definitions and bounded shipped static-analysis precedents.
- Delegate managed asset source root and provenance resolution from `ManagedAssetSource` and `ManagedAssetExpectationResolver` to `FirstPartyPackageCatalog`.
- Filter skill targets in `RepositorySetupService`, `RepositoryManagedAssetInstaller`, `ManagedAssetTargetCatalog`, and `InitSyncSkillsCommand` with project-scoped authority.

### Fixed

- Select the native Composer binary for deterministic PHPStan fixture checks, and resolve packaged hook commands from the invoking linked worktree rather than the common checkout that stores hook files.
- Keep every candidate and historical release-set Recall proof pinned to the declared `0.17.7` minimum, including the Map 0.10 compatibility consumer.

## 0.20.7 - 2026-09-13

### Added

- Persist the first real Learning-owned closed-loop precedent in the repository's durable Learning root, keeping the behavioral handoff honest: selection into future Recall context is evidence of exposure, not proof that a later coding agent used the lesson.
- Add `CurrentExecutionStageReader` / `CurrentExecutionStageProjection` as a narrow read boundary for the exact persisted current execution stage. The projection binds task, Run, Contract revision, execution-plan digest, stage, attempt and candidate revision before exposing stage kind and role, and fails closed on stale plan/state identity.
- Recommend and probe `jq` alongside `rg` in the existing system-tool setup path without making either tool a package-managed dependency.

### Changed

- Materialize the current ready L1 through the Loop-owned execution-contract store and consume that owner result from both execution preparation and ordinary bounded workflow context, keeping L2 construction evidence separate from the exact executable L1.
- Compile the repeated in-process PHPStan rule-test-case lesson into an active deterministic constraint, retain its Learning provenance, and retire the superseded soft guidance once enforcement is present.
- Raise the released owner floor to `voku/agent-learning ^0.18.8` and `voku/agent-recall-compiler ^0.17.6`, and allow the released `voku/agent-map ^0.13.0` line beside the maintained compatibility lines.

### Fixed

- Advance the Recall-outcome gate before advertising the later Learning decision, so the canonical finish action addresses the actual unsatisfied blocker instead of skipping ahead.
- Generalize blocked recovery convergence: when a blocked lifecycle would otherwise advertise read-only status/manifest inspection as the canonical next action, preserve the existing blocker evidence and project actionable host work instead.
- Keep the PHPStan 2.2.14 test suite analyzable without suppressions by representing shared callback lock state as explicit mutable test state instead of by-reference scalar variables that the analyzer can constant-fold.

## 0.20.6 - 2026-09-12

### Added

- Add the optional local control-plane presentation boundary: configured `agent-ui` task links are projected only after the endpoint is verified, presentation status stays explicit, and bounded detail text remains valid UTF-8 while respecting its byte ceiling. The control plane remains presentation only; it does not acquire workflow authority.
- Project typed subagent mutation intent through installed host assets. Investigator, triager and review roles declare read-only intent, the surgical builder declares writable intent, and Codex projection reports whether read-only sandbox enforcement is actually available instead of treating a requested policy as an enforced one.
- Add an installed workflow-only consumer proof for agent-map 0.12's typed definition-capability boundary without introducing a second Loop product front door.

### Changed

- Allow configured skill/subagent source roots and package-asset toggles so repositories can keep adapted local assets without receiving an unnecessary duplicate package projection.
- Raise the released owner floors to `voku/agent-learning ^0.18.6` and `voku/agent-recall-compiler ^0.17.4`, allow the released `voku/agent-map ^0.12.0` line beside the maintained 0.10/0.11 compatibility lines, and use `voku/portable-utf8 ^6.1` for bounded Unicode-safe presentation.

### Fixed

- Keep projected Run artifact identity content-exact. The previous path/mtime/filesize hash cache could reuse a digest after content changed without those metadata changing; the cache surface is removed so SHA-256 identity again reflects the bytes being governed.
- For L2-selected agent stages, dispatch the current hash-bound `execution-contract.md` as the executor prompt and fail closed when that concrete L1 is missing, stale, invalid, blocked, or rejected. Recall's `system.md` remains construction/briefing evidence and is no longer injected into the acting host once the final L1 exists. Direct-L1/no-L2 tasks retain the existing governed Recall path. (#445, #446)
- Keep control-plane projection typing/status enforcement and UTF-8 truncation exact, including quote handling in projected subagent definitions.

### Validation

- PR #446 passed PHP 8.3/8.4/8.5 CI, PHPStan/project rules, deterministic slop review, self-shape, governed execution-contract dogfood, installed release-set dogfood, diagnostics, refactor consumers, and release upgrade/resume evidence on exact head `0e10f7622dbb7005f61d787234eeb1508f5b1e2f` before merge as `1719f67ca64e1b7df952f24ac026d48823f3aa12`.
- `voku/agent-loop-runner#20` independently replayed that exact Loop candidate through the real `ExecutionGateway -> ExecutionCoordinator -> HostExecutionRequest` path: PHPUnit and PHPStan passed on PHP 8.3/8.4/8.5, the acting host received the final five-section L1, and the L2 construction briefing was absent. The Runner PR remains unmergeable by policy until this release replaces its temporary candidate pin.

## 0.20.5 - 2026-09-11

### Changed

- Raise the `voku/agent-map` floor on the 0.11 line to `^0.10.0 || ^0.11.6`. The old `^0.10.0 || ^0.11.0` let this package sit on 0.11.2 while 0.11.6 was released, so a consumer could ask `map scope` for a known PHP identity and be told `Agent map is stale. Rebuild it before inspecting a scope.` - the round trip that sends a coding agent back to text search. `^0.11.6` is the release where an exact read repairs a stale index itself when that is safe and refuses with an executable command when it is not. The 0.10 line is deliberately kept: five installed-consumer workflows pin `0.10.0` to prove the released refactor plan contracts still work for a consumer that has not moved, and a blanket `^0.11.6` would have deleted that evidence to guarantee something a plain resolve already provides.
- Skip companion relation decoding in `RunManifestProjector` and `WorkflowRunPreparer` when inspecting map readiness, and read only the `files` section in `WorkflowContextCommand`, keeping context generation resilient and fast when relations are unavailable or large.

### Fixed

- Route a named PHP identity to `map scope` instead of text search in `agent-loop-discipline`. The skill grouped "known files/symbols" with literals, config/templates and exception messages under one "prefer `rg`" clause, so the one case the semantic index resolves exactly was sent to the tool that only approximates it. `agent-loop-investigate` in the same package already said the opposite - do not use text search to rediscover a PHP identity that `scope` already resolves - and the always-on bootstrap skill is the one that wins in practice. Navigation now routes by question shape: text-shaped questions keep `rg`, identity-shaped questions resolve through `scope` (or `context` for a planned edit) when a fresh Map already exists, unknown ownership narrows first and then resolves exactly, and supported structural mutation prefers a governed plan. Everything #344 bought is kept: no cold build for a cheap question, no duplicated Map and `rg` discovery, and native fallback when repair would cost more than the question warrants. Reported as #423.

### Performance

- Memoize artifact hashing by path, mtime, and filesize in `RunManifestProjector::artifact()`, preventing redundant repeated SHA256 calculations of large artifacts (such as SQLite databases and symbol maps) during batch task projections.

## 0.20.4 - 2026-09-10

### Fixed

- `workflow status` shows the Contract goal and acceptance criteria in its text output. The command can end by naming `workflow approve` as the next action while rendering the Contract as nothing more than `revision N (<path>)`, so a human told a decision was required was given the command and not its subject; the only way to see what was being approved was a second command or the raw JSON. This was never missing data: `RunManifestProjector::contractReference()` already carried both fields and `--format=json` and `--format=toon` already returned them, and the text renderer, which shows every reference as a state plus a one-line detail, dropped them. Structured output is unchanged. Reported as #413.

## 0.20.3 - 2026-09-09

### Added

- `GovernedRunStore::taskIds()` reports the task ids that have a governed Run, in a deterministic order. `find()` has always answered about a task the caller can already name, which covers every CLI invocation but leaves a consumer showing a *project* with no list to start from — the board is the only enumerable set of work available to it, and a task may carry a governed Run without a card, a state `enter` reports without complaint. Those Runs were then not merely unrendered but absent from the question. In `voku/agent-ui` today that is 6 of 8 Runs. The history root and any directory without a `run.json` are excluded, and the ordering is the owner's so two consumers cannot disagree about what all governed work is. Reported as #409.

### Changed

- Every `enter` discovery refusal now names the agent-map index it judged. A repository can hold more than one - a repository-local `.agent-map/` beside the governed `.agent-loop/map/`, read by different owners - and a refusal that listed only which files were stale left a host refreshing the other index, seeing no change, and re-running the same prescribed command. `MapReadiness::$mapPath` already carried the answer; it is now reported unchanged in the missing, invalid, stale, unreadable-current-map and scope-not-indexed refusals. Reported as #404.

## 0.20.2 - 2026-09-09

### Added

- `TaskContractStore::supersededRevisions()` returns every archived revision of one task's Contract, oldest first. `revise()` has always written the revision it replaces to `history/`, in full and including who approved it, but nothing could read it back. The decision that needs it most is the next approval: a human asked to approve revision 2 has already approved revision 1, and without the earlier revision neither this package nor a consumer can say what changed. The alternative left to consumers was reading the archive directory themselves, which is the private-layout coupling the store exists to prevent. An archived revision that cannot be decoded fails closed rather than being skipped, because a silently shortened history understates exactly what the projection is for.

### Changed

- Ask `agent-recall-compiler` where its review artifacts live instead of spelling out the `reviews/` directory when placing the disposable human review workbench, and take the edit-verification map-index default from `agent-map` through `ProjectLayout::mapIndex()` instead of naming `php-symbols.json`. Loop still configures the mount roots; the filenames below them stay owner-owned. (#285)

### Fixed

- Converge a stale verification receipt instead of routing back to read-only `workflow status`: when a governed Session can still record replacement evidence, verification is re-derived for the exact current implementation and the superseded receipt travels with it as `superseded_receipt`. (#399)
- Project a Learning decision bound to a previous evidence boundary as `stale` so the canonical next action asks for a fresh disposition instead of disagreeing with close readiness. (#399)
- Decode the fast-path scope baseline without a throwing JSON mode, so an unreadable file is answered by the shape check that already rejects it instead of a separate catch.

## 0.20.1 - 2026-09-07

### Added

- Expose the governed lifecycle policy through workflow status so hosts can present the current authority boundary without reconstructing it.
### Changed

- Tighten cross-package ownership by routing Kanban context/provenance/bootstrap, Learning history/backlog reads, and Recall resources/review/inline compilation through their released owner APIs instead of Loop-private reconstruction.
- Allow the released `voku/agent-learning ^0.18.0` and `voku/agent-map ^0.11.0` lines alongside the maintained `^0.16.1` / `^0.10.0` boundaries.
- Require `voku/agent-recall-compiler ^0.17.1`, the first patch containing the optional-Learning provider fix, and pin exact released candidate evidence to that fixed floor.

### Fixed

- Keep implementation snapshots stable for explicitly scoped vendor paths and Learning history below a scoped parent, avoid validation-runner pipe deadlocks on large stderr output, and ignore unchanged pre-existing out-of-scope files during fast-path finish.
- Derive path-repository candidate pins from supported caret unions such as `^0.16.1 || ^0.18.0`, preserving minimum-release dogfood instead of rejecting the current Composer contract.

### Validation

- PR #394 proved the exact released Recall `0.17.1` consumer on PHP 8.3, 8.4 and 8.5 and kept the installed release-set dogfood green.
- PR #395 passed ordinary `composer ci` on PHP 8.3, 8.4 and 8.5 at exact head `5b57a469ce16cf3ebd077abe3b3ea522aecca85c`; installed release-set artifact `10032252678` passed on the same head.

## 0.20.0 - 2026-09-05

### Added

- Add fast-path micro-task flow (`agent-loop quick`): initiate, auto-approve, and enter a bounded surgical micro-task (up to 2 files) in a single command, with 1-shot auto-close enforcement (60-line diff ceiling, scope confinement, auto-recorded reviews/learning).
- Add bounded auto-repair on verification failure (`agent-loop repair`): capture structured diagnostics (PHPStan, PHPUnit, PHP linter, PHP-CS-Fixer) on validation failure, project actionable repair instructions, and enforce a strict 2-attempt budget before human escalation to prevent infinite agent repair loops.
- Add turnkey multi-stage execution runner (`agent-loop pipeline`): automate multi-stage profiles (`surgical`, `standard`, `hardened`) with role-based briefings, handoff envelopes carrying review feedback (e.g. `changes_required` loops back to `build`), and deterministic verification auto-progression.
- Add human/agent workflow front doors under `docs/workflow/` while keeping code authoritative for lifecycle semantics and `README.md` focused on product overview.
- Add end-to-end two-run LearningNote dogfood for #349 through released owner APIs: Task A records a classified validated Finding, closes with the note route only as an optional follow-up, physically prunes its Session working memory, then publishes the note from durable Learning evidence; Task B enters normally and Recall supplies the exact current precedent with source lineage and deterministic scope evidence.
- Add end-to-end dogfood test `tests/Dogfood/AutonomousReplanDogfoodTest.php` proving behavioral closure of #345: an agent facing an invalid implementation premise autonomously triggers `REPLAN` within the approved intent without human interruption, while premise failures requiring scope or goal changes strictly enforce `HUMAN_DECISION_REQUIRED` via superseded unapproved contract revisions.

### Changed

- Require `voku/agent-learning ^0.16.1`, making the released classified-Finding owner API part of Loop's supported dependency boundary instead of relying on Learning-private storage in the return-loop proof.
- Advance the root development alias to `0.20.x-dev`.

## 0.19.0 - 2026-09-04

### Changed

- **Breaking.** Adopt the coordinated pre-1.0 release set: `voku/agent-kanban ^0.4.0`,
  `voku/agent-learning ^0.16.0`, `voku/agent-map ^0.10.0`,
  `voku/agent-recall-compiler ^0.15.0`, `voku/agent-session ^0.7.0`. The root
  development alias moves to `0.19.x-dev`.
- Resolve Recall's bundled operating-prompt manifest through the owner's
  `BundledOperatingPromptManifest::consumer()` instead of deriving
  `skills/agent-recall-consumer/operating-prompts.json` from a reflected source
  location. Recall moved that asset to `resources/skills/`, and the reconstructed
  path failed closed with "Bundled todo-card-handoff manifest not found" - the
  owner's own docblock forbids consumers knowing that layout.
- Dogfood workflows pin the declared minimum release set (Recall `0.15.0`, Map
  `0.10.0`) in checkout refs, Composer path-repository version aliases, and the
  resolved-version assertions that guard them.

### Fixed

- `map history diff` coverage snapshots the complete index. agent-map 0.10.0
  splits the index into symbol definitions plus a companion relations file, so
  copying `php-symbols.json` alone produced an incomplete "before" side and an
  unchanged tree reported spurious `relation_added` events.
- The governed plan-capability contract expects Map 0.10's fourteen plans,
  adding `copy:method_copy_plan`, `move:method_move_plan`,
  `scaffold:class_scaffold_plan` and `scaffold:method_scaffold_plan`.
- Review blind-spot coverage asserts Recall's current report wording, which the
  0.13.16 pin had hidden.

### Added

- Skills shipped by `voku/agent-session` are projected by `init install-assets`
  alongside Loop's own and Recall's. The two siblings are wired asymmetrically on
  purpose: Recall has shipped skills for as long as this projection existed, so
  failing to locate it stays a hard error, while agent-session only ships skills
  from the release that introduced its own `PackageResources`. An older installed
  agent-session therefore contributes nothing instead of being reported as
  breakage, and `resolve()` never hands callers a root that does not exist -
  `RepositorySetupService::expectedSkillEntries()` treats every resolved root as
  mandatory.

### Changed

- `FirstPartySkillRoots::recallSkillEntries()` becomes `siblingSkillEntries()` and
  returns the merged, sorted, de-duplicated contribution of every sibling owner
  package rather than Recall alone.
- The first-party install tests derive the expected source-root count from
  `FirstPartySkillRoots::resolve()` instead of asserting the literal
  `from 2 source root(s)`, so wiring a sibling in no longer breaks assertions
  that were only ever about *extra* roots not leaking in.
- Adapt to sibling package asset moves in `voku/agent-recall-compiler`: resolve Recall consumer skills via `PackageResources::skillsRoot()` with fallback to `resources/skills/` and `skills/`. Update documentation, workflows, and dogfood prompt references to `vendor/voku/agent-recall-compiler/resources/skills/`.
- Require `voku/agent-learning ^0.15.0`, which makes `agent-loop learn proposal-reanchor <target> --by ACTOR --reason TEXT` available. An applied `memory`/`skill` proposal pins its whole target file by hash, so editing any other row of a shared guidance home such as `MEMORY.md` made every applied proof on that file report drift it did not cause, and `agent-loop verify` failed with no way back: retiring answers a curation question nobody asked and re-applying is closed to an applied record. The repair is the owner's, reached through the existing `learn` delegation rather than reimplemented here.

## 0.18.6 - 2026-09-04

### Fixed

- Require `voku/agent-learning ^0.14.2` on the maintained 0.18.x line so released consumers can use Learning 0.14 owner APIs without an unsatisfiable Composer graph. No Loop runtime behavior changes.

### Changed

- **Breaking.** Package-shipped assets moved out of `docs/` and the repository root into `resources/`, so `docs/` is human explanation only and `resources/` is what the package ships. `docs/agents/skills` -> `resources/skills`, `docs/agents/subagents` -> `resources/subagents`, `docs/agents/codex-hooks` -> `resources/hooks/codex`, `docs/agents/claude-hooks` -> `resources/hooks/claude`, `docs/agents/tools` -> `resources/tools`, `docs/agents/project-instructions.md` -> `resources/instructions/project-instructions.md`, `docs/agents/recall-documents.json` -> `docs/recall-documents.json`, `githooks/` -> `resources/githooks/`, `make/agent-loop.mk` -> `resources/make/agent-loop.mk`, and `resources/operating-prompts.json` -> `resources/prompts/operating-prompts.json`. There are no forwarding copies; a stale path fails loudly.
- **Breaking.** The default asset source roots resolved from `.agent-loop/init.json` (`paths.skills_root`, `paths.subagents_root`, `paths.codex_hooks_root`, `paths.claude_hooks_root`, `paths.tools_root`) now default to the same `resources/...` layout instead of `docs/agents/...`. A repository that kept its own assets at the previous default either moves them or names the old location explicitly in `paths`.
- Added `voku\AgentLoop\PackageResources` as the single owner of package-shipped resource locations. Setup, hook, prompt and review code resolve asset paths through it instead of each spelling a physical directory.
- Human documentation moved to predictable category paths: `docs/agents/LIFECYCLE.md` -> `docs/workflow/lifecycle.md`, `docs/agents/INFO_Agents.md` -> `docs/reference/agent-assets.md`, `docs/agents/PROMPT_PRIMITIVES.md` -> `docs/reference/prompt-primitives.md`, `docs/agents/THIRD_PARTY_NOTICES.md` -> `docs/reference/third-party-notices.md`, `docs/agents/project-integrated-phpstan-tools.md` -> `docs/reference/project-integrated-phpstan-tools.md`, the capability matrices to `docs/architecture/`, `docs/agents/policies/` -> `docs/policies/`, and `docs/agents/dogfood/` -> `docs/dogfood/`.

### Fixed

- `agent-loop enter` text output now renders the exact candidate Contract revision and complete goal before its human approval command, matching the structured decision projection.
- Require `voku/agent-learning ^0.14.2` so governed Runs with multi-segment ad-hoc task IDs can record Findings bound to their exact task and Session lineage without weakening those checks.

## 0.18.5 - 2026-09-01

### Added

- `agent-loop workflow plan`: Display the task goal and file scope in CLI output upon planning or revising a candidate contract so human review has immediate goal context before approving.
- `agent-loop finish`: Added `--recall-outcome-draft` support to optionally delegate Recall outcome logging directly during the finish command.
- `make/agent-loop.mk`: Added `agent_init_tools` target to probe and cache CLI tool availability.
- `agent-loop init install-assets`: Added `--config` and `--extra-subagents-root` support. Configured repository skills (`paths.skills_root`) and subagents (`paths.subagents_root`) from `.agent-loop/init.json` are now automatically detected and merged with first-party package guidance instead of being marked as stale and removed.
- `agent-loop init install-assets`: Added `package_skills` and `package_subagents` configuration options in `init.json` (as well as `--no-package-skills` and `--no-package-subagents` CLI flags) to allow repositories with their own adapted skill suites to disable first-party package skills and avoid context budget warnings.
- `agent-loop init sync-subagents`: Added support for multiple `--subagents-root` directories.

## 0.18.4 - 2026-09-01

### Added

- Extend the immutable `WorkflowPromptEnvelope` re-entry projection with the current approved Contract goal and a bounded `continuity_anchor` containing only the newest durable checkpoint from the exact Session identity selected by the current Run manifest.
- Consume the released `agent-map 0.9` plan surface as a governed host, including `parameter_rename_plan@1.0` and `class_move_plan@1.0`, with shared hash-bound transactional application, rollback, current-Map verification, and clean installed-consumer lifecycle proof.

### Changed

- `WorkflowPromptService::continueTask()` renders the approved goal and latest durable checkpoint before current state and canonical next action, while the host-facing envelope schema remains explicit at `1.1` and existing positional construction stays compatible.
- PHP navigation is adaptive rather than universally Map-first or CLI-first: use focused CLI reads for already-localized/literal facts, use `agent-map` for structural and relational questions, prefer an already-fresh Map, and do not pay a cold build merely to satisfy policy.
- Tighten owner boundaries by consuming Session state through its typed handoff projection, routing Recall document manifests only through `ProjectLayout`, and keeping `itp-context` architecture metadata and dogfood helpers in the development graph rather than production autoload.
- Move the supported consumer floor to released `voku/agent-map ^0.9.0` and `voku/agent-recall-compiler ^0.13.16`; installed refactor dogfood exercises the released package set rather than sibling or `dev-main` implementations.
- Review guidance now treats Loop/Recall `review code` / `review first-draft` as the guaranteed default correctness-review capability. Installed `code-review-*` engineering lenses may deepen one dominant concern but their absence does not block an otherwise executable review. Governed close-out remains owned by `finish`; the ungoverned path reaches `review first-draft` before any task-bound status call.

### Fixed

- Make first-party managed-asset provenance portable across checkout/vendor relocation. Manifest v3 persists package-relative `source_reference` values for Loop/Recall-owned assets, resolves them against the currently installed owner root, keeps v1/v2 readable until resync, preserves SHA-256 drift detection, rejects unsafe references fail-closed, and represents the package root itself explicitly as `.`.
- Surface the default Kanban false-green where a linked task is in `DOING` but Loop has neither a Contract nor a governed Run. Custom board topologies remain uninterpreted rather than acquiring a second hidden lifecycle mapping.
- Keep the Learning follow-up command template executable by advertising the conditional `--follow-up-ref` input required by `follow_up_required` close-out.
- Scaffolded workflow state ignores per-Run execution lock files; the locks remain synchronization residue and are not deleted in a way that could break inode-based exclusion.
- Class-move publication may create only the required destination directories inside the Map root and restores them on rollback; post-apply verification binds the exact plan digest and current rebuilt Map instead of comparing pre-mutation provenance to post-mutation identity.

### Validation

- PR #329 restored the complete pre-corruption release history byte-for-byte from the immutable pre-#325 `CHANGELOG.md` blob before this section was re-prepared; no historical release prose is reconstructed from memory.
- The original re-entry slice in PR #324 passed PHP 8.3/8.4/8.5 CI, diagnostics, PHPStan/project rules, installed release-set/refactor lifecycles, governed execution-contract dogfood, deterministic slop review, self-shape, AccessLint, and CodeRabbit on exact head `12d75916b3b3ecc1928981b0e9c3e6ca9ff22bea` before merge.
- The complete 0.18.4 release candidate is gated again on exact-head PHP 8.3/8.4/8.5 CI and diagnostics, PHPStan/project rules, installed release-set and refactor lifecycles, governed execution-contract dogfood, deterministic slop review, self-shape, AccessLint, and review checks before any tag marker may name the immutable release target.

## 0.18.3 - 2026-08-28

### Fixed

- A governed Run is no longer sealed by its own first `finish`. Work can legitimately
  continue afterwards - the closing Run's review gate can itself demand a follow-up
  change - but two independent guards made that unrecoverable:
    - `WorkflowRunPreparer::prepareSession()` threw whenever the bound Session existed
      and was not active, while the very next branch already rehydrated a Session that
      had been pruned away entirely. A merely closed Session carries strictly more
      information than a pruned one, so it now reopens through
      `SessionStore::reopen()` (which stays narrow: only a Session closed as `done`,
      and never while another open Session exists for the task). Requires
      `voku/agent-session` ^0.6.3.
    - `RunVerificationReceiptStore::record()` refused any receipt whose implementation
      snapshot differed from the stored one, so `workflow close` failed forever on
      evidence that no longer matched the code. A newer implementation of the *same*
      Run and the *same* approved Contract now supersedes the previous receipt and
      carries the replaced attestations in a `supersedes` chain (receipt schema 1.2),
      so nothing that was attested is lost. A different Run or Contract is still
      refused, and re-recording an identical receipt stays idempotent.


## 0.18.2 - 2026-08-26

### Added

- Publish immutable deterministic `WorkflowPromptEnvelope` projections and the read-only `WorkflowPromptService::startTask()` / `continueTask()` embedding boundary, including current Contract/Run/Recall lineage, owner disagreements, canonical next action, and explicit mutation authority without parsing CLI prose or mutating workflow state.
- Track acceptance-criterion observation coverage as durable Contract-side semantics without creating a second Session/execution evidence authority.

### Changed

- After the exact task Contract has been explicitly approved, ordinary review acknowledgement and Learning disposition are model-owned command-template work by default; Contract changes, accepted risk, destructive/irreversible actions, and genuinely new product intent remain human authority boundaries.
- Keep the HTML review workbench visible through neutral `review_presentation` metadata even when review acknowledgement is delegated post-approval, and retain `WorkflowHumanDecisionService` for stricter/manual hosts.

### Fixed

- Restore margin under the bounded agent-discipline context budget after navigation/tooling guidance expansion.
- Keep workflow prompt-envelope runtime guards fail-closed and PHPStan-valid while preserving immutable deep-snapshot digest provenance.

### Validation

- PR #306 passed PHP 8.3/8.4/8.5 CI, diagnostics, PHPStan/project rules, installed release-set/refactor lifecycles, governed execution-contract dogfood, deterministic slop review, and self-shape before merge.
- PR #309 merged the typed prompt-envelope boundary after exact-head lifecycle/PHPUnit/PHPStan verification; the subsequent context-budget and runtime-guard fixes plus acceptance-observation regressions are included in this release target.


## 0.18.1 - 2026-08-25

### Added

- Add the read-only `WorkflowTransparencyService` / `TaskTransparencyProjection` boundary so hosts can answer what the Contract approved and excluded, which repository paths changed since the Contract baseline and which of those are outside approved scope, what implementation snapshot is current, what context was skipped or omitted, and what the exact current-or-stale review report found. Every section keeps its authority class; nothing in the projection can declare implementation complete or an acceptance criterion satisfied.
- Add `agent-loop workflow transparency <task-id> [--format text|json]` for inspecting that projection without a host.
- Add typed `WorkflowContextCommand::coverage()` and `WorkflowReviewReportReader::detail()`, so context skipped/omitted facts and exact review findings are consumable without parsing rendered context lines or review artifacts.

### Changed

- Contract scope matching now lives in one owner object (`ApprovedScope`) instead of being answered privately inside `WorkflowReportCommand`. The report's `outside_approved_scope` semantics are unchanged.

### Fixed

- Keep the historical public edit replay portable to standard PHP memory limits by
  passing its explicit 512M semantic agent-map budget through the real edit path.

## 0.18.0 - 2026-08-25

### Added

- Publish the hardened external-execution authority contract: changed Git candidates, workspace artifacts, deterministic validation evidence, and human-owned Attention transitions are accepted only through current owner-validated evidence bound to the exact Task, Run, Contract revision, execution plan, stage, attempt, and candidate lineage.
- Add a bounded `ExecutionEnvironmentObservation` / `ExecutionEnvironmentTool` API for optional runners. Host, tool, network, and remote-write facts are projected as explicitly untrusted runtime data; arbitrary environment variables, binary paths, credentials, provider policy, and workflow authority remain outside the boundary.
- Add the typed `WorkflowHumanDecisionService` / projection boundary for non-CLI adapters to record only the currently-authorized contract approval, exact review acknowledgement, or Learning disposition through existing owner stores.

### Changed

- Compiled Recall output superseding is now implemented by `voku/agent-recall-compiler ^0.13.13`; Loop retains orchestration timing and mount-point ownership without carrying a duplicate superseding implementation.
- Dogfood helpers and architecture-validation classes used only by development gates live outside production autoload; `voku/itp-context` is a development-only evidence dependency.
- Advance the `dev-main` Composer branch alias to `0.18.x-dev`.

### Fixed

- Include the 0.17.2 host-work ordering correction: mutation-authorized governed Runs expose implementation work before finish-owned validation and review, so pre-change review evidence cannot block the approved mutation.

### Validation

- The release target contains the merged execution-authority, owner-boundary, bounded-environment, human-decision, and host-work convergence regressions and must independently pass PHP 8.3/8.4/8.5 CI, PHPStan/project rules, diagnostics, installed release-set and refactor lifecycles, governed execution-contract dogfood, deterministic slop review, self-shape, AccessLint, and review checks before tagging.

## 0.17.2 - 2026-08-24

### Fixed

- Mutation-authorized governed runs now return a `host_work` next action before
  finish-owned validation and blind-spot review. This prevents `finish` from
  producing a pre-change review report and requiring its acknowledgement before
  the approved implementation can begin.

## 0.17.1 - 2026-08-23

### Changed

- Require `voku/agent-recall-compiler ^0.13.11`, making the Recall-owned `execute-plan-with-blind-spot-check` L1 recipe part of the supported Loop release set instead of depending on opportunistic Composer resolution.
- Document selection of the Recall-owned blind-spot-first execution recipe without copying its semantics into Loop, and move prompt-primitives installed-consumer dogfood to exact released Recall 0.13.11.

### CI

- New release tags must point at a commit whose own `CHANGELOG.md` already contains that release section; existing historical tags remain idempotent when their marker still names the exact immutable target.

### Validation

- PR #273 must pass the repository's PHP 8.3/8.4/8.5 CI, PHPStan/project rules, installed release-set and prompt-primitives dogfood, execution-contract/self-shape checks, and other required branch protection checks before merge.
- Prompt-primitives dogfood installs exact `agent-recall-compiler 0.13.11`, proves its distributed catalog contains `execute-plan-with-blind-spot-check`, and proves `agent-loop workflow plan` accepts the Recall-owned L1 recipe without a private copy.
- The `dev-main` alias was independently corrected to `0.17.x-dev` on `main` by commit `0905d82171c9334def2ef08beb52285a82fb3ac8` before this release; it is a release precondition, not a change claimed by PR #273.

## 0.17.0 - 2026-08-23

### Added

- Publish the typed governed external-execution protocol for optional process hosts: immutable execution profiles and plans, `ExecutionGateway`, bounded stage bundles, provenance-bound stage results and handoffs, typed Attention, exact-stage projections, and idempotent result acceptance. External runners may execute candidate work, but only agent-loop accepts governed transitions and owns final deterministic verification.
- Add fixed-contract transactional consumers for released agent-map rename/removal plans, including method, property, class-constant, class/function/property/class-constant rename families and dedicated installed-consumer lifecycle dogfood.
- Add the governed host front door, human-review artifacts, review acknowledgements, proportional-governance measurement, recovery/convergence evidence, and repository-owned host policy/runtime projection surfaces.

### Changed

- The governed lifecycle now exposes explicit `manual`, `surgical`, `standard`, and `hardened` execution profiles while preserving `manual` as the default. Profile selection is Contract-bound and frozen once its governed Run exists.
- Execution state uses per-task serialized acceptance and deterministic submission identities so retries are idempotent and concurrent submissions cannot discard already accepted history.
- Repository workflow guidance, quick-start, lifecycle, manifest and host activation surfaces now converge on owner APIs, canonical next actions, bounded evidence, and recovery-safe close semantics.

### Fixed

- Contract revision/supersession clears stale execution-profile selection before replacement Run preparation; persisted candidate revisions survive projections; StageResult normalization no longer breaks idempotent replay; and workflow close can refresh a complete manifest without re-entering stale execution-plan preparation.
- Refactor consumers fail closed on stale provenance, mismatched source hashes/ranges, unsupported plan roles and non-atomic publication; dedicated post-apply verification proves current Map evidence and target absence.

### Validation

- PR #270 passed PHP 8.3/8.4/8.5 CI, PHPStan, project PHPStan rules, deterministic slop review, governed execution-contract dogfood, self-shape, installed release-set and refactor lifecycles, AccessLint and CodeRabbit on exact head `f29be4faf0fccb4fabf4646bb77bea7cc8bfb665` before squash merge to `1f46648d4fb928aa256d5b6be6ac0f80f1a77d0e`.
- The accumulated post-0.16.6 release set includes the released agent-map 0.8.x fixed contracts and the matching transactional agent-loop consumers, each proven through clean installed Composer consumers rather than sibling-checkout assumptions.


## 0.16.6 - 2026-08-17

### Changed

- Requires `voku/agent-session ^0.6.1`, whose owner API can rehydrate pruneable working memory at an exact already-authoritative Session identity.

### Fixed

- `workflow approve` now resumes an existing governed Run after its bound pruneable Session disappears by recreating that exact Run-owned Session ID. It no longer generates a fresh date/random Session and then collides with the Run's durable identity.
- Resume refuses a different active Session for the same task and refuses a surviving non-active bound Session instead of silently rebinding durable Run lineage. New Contract revisions still use the existing supersession path.

### Validation

- The regression binds a Run to historical Session `2001-02-03-abc-123-r1-deadbeef`, removes working memory, reruns `workflow approve`, and proves both Run ID and Session ID stay unchanged. A second regression proves a conflicting active Session cannot steal that Run.
- PHP 8.3/8.4/8.5, PHPStan, project PHPStan rules, diagnostics, acceptance/prompt candidate dogfoods, installed release-set, execution-contract, slop review, self-shape, AccessLint and CodeRabbit were green on the exact merge candidate.


## 0.16.5 - 2026-08-16

### Added

- `learn finding-export` exposes package-targeted validated Learning findings as deterministic JSON while `agent-learning` keeps Finding validation, lifecycle, and filtering authority.

### Changed

- Requires `voku/agent-learning ^0.13.0` and `voku/agent-recall-compiler ^0.13.1`; Recall regression hunting now treats its numeric floor as a bounded probe budget rather than a defect quota.
- Package-owned projected guidance uses the resolved Composer tool root for agent-loop and Recall paths, and the review/close guidance has one owner instead of duplicated close sequences.

### Fixed

- Claude hooks now share one package-owned runtime probe, no-op below PHP 8.3 before Composer loads, and only consider the known root or `tools/agent-loop` autoload locations instead of scanning arbitrary tool projects.
- `init status` trusts persisted v2 first-party projection source evidence, so a clean installed consumer no longer reports freshly installed skills, subagents, or hook helpers as stale.
- Task-start and guidance-maintenance examples now preserve persisted-task preflight and behavior anchors without duplicating per-client projection validation commands.

### Validation

- PHP 8.3/8.4/8.5, diagnostics, acceptance/prompt candidate dogfoods, installed release-set, execution-contract, slop review, and self-shape were green on the merged owner candidates.
- `voku/httpful#34` replayed the exact merged candidate through an isolated PHP 8.3 tool project, regenerated package-owned Claude assets, passed `init validate`, and asserted skills, subagents, and hooks are current with no stale-managed warnings.

## 0.16.4 - 2026-08-16

### Changed

- `init status` now opens with an `Activation:` section and closes with the exact
  commands that finish the setup. It was the entry point the projected router
  sends a fresh agent to, but it only ever reported *source* presence: a
  repository where nothing was projected into any host - so no running agent
  could read a single skill - printed `[OK] skills-root: ... (16 skill(s))`,
  `[INFO] ... no manifest`, and exited 0, which is indistinguishable from a
  healthy setup. It now reports the resolved CLI path, whether skills are
  projected into a host at all, and whether `core.hooksPath`/`commit.template`
  are active. None of those lines claims an agent *consumed* anything: a
  projected skill is readable by the host, which is not the same as a session
  having used it.
- Activation commands are resolved against the repository they are printed in,
  by the new `RepositoryActivation`. Every one of them used to be written for a
  hypothetical consumer project. In agent-loop's own checkout `vendor/bin/agent-loop`
  does not exist - Composer does not link the root package's own binaries - so the
  first step of the projected router failed with "No such file or directory", and
  the `init sync-githooks` that `init doctor` recommended would have installed a
  second, un…317 tokens truncated…sitory whose own root package is agent-loop
  every commit aborted with "vendor/bin/agent-loop: No such file or directory" the
  moment the hooks were activated.
- `githooks/agent-map-refresh.sh` is shipped executable. `post-checkout` and
  `post-merge` `exec` it directly, so every checkout in a repository that adopts
  the package's own hook sources ran into "Permission denied".
- `init status` no longer reports the Recall consumer skills that
  `init install-assets` re-exports from `agent-recall-compiler` as stale managed
  entries. The projected set was compared against this repository's skills root
  alone, so a successful install immediately produced a warning about itself.

### Fixed

- `commit-msg` now judges the message Git will store instead of the file the
  hook is handed. At hook time that file still carries Git's comment block, the
  `commit.template` `init sync-githooks` installs, and the editor's leading blank
  lines. Matching forbidden patterns against it meant the template's own
  `WHY: [FILL]` guide line tripped the rule it exists to explain - blocking every
  commit with text the committer could not remove - and a message starting one
  blank line low was reported as having an empty header.
- What Git will store is now read from `commit.cleanup` and
  `core.commentString`/`core.commentChar` rather than assumed. New
  `GitCommitCleanup` owns the question. Assuming `strip` and `#` was wrong in both
  directions: under `commit.cleanup=whitespace` Git stores the commentary a
  stripping rule would have skipped, and under `core.commentChar=;` a `#` line is
  content Git keeps while the `;` line is the one it drops. `verbatim` and
  `scissors` are modelled too. The configured comment string is used verbatim,
  trailing space included: `core.commentString = "; "` makes `; comment` a comment
  and leaves `;not-a-comment` as content Git stores.
- Which of `core.commentChar` and `core.commentString` applies is now decided by
  the running Git rather than by a fixed preference, from a single
  `git config --list -z` read in Git's effective order. Before Git 2.45,
  `core.commentString` is reported by `git config` and then ignored by Git, so
  reading it predicted a cleanup that never happens. From 2.45 the two are aliases
  of one setting, so neither name outranks the other and whichever comes last
  wins. Values are taken byte for byte, trailing space included.
- `core.commentChar`/`core.commentString` set to `auto` is refused with the
  configuration to fix, rather than guessed. Git resolves `auto` while preparing
  the buffer and then writes its own help lines with the character it chose, so
  the file the hook receives always contains that character at the start of a
  line and cannot be scanned to recover the decision - a replay concludes the
  opposite of the truth. Modes that keep commentary never consult it and are
  unaffected.
- `default` resolves to `strip`, because the hook cannot observe whether an editor
  ran; that boundary is documented and pinned by a test, and an explicit
  `commit.cleanup` is honoured exactly.
- Pre-commit checks no longer silently skip staged files whose names Git munges.
  Line-oriented `--name-only` C-quotes any pathname containing a non-ASCII byte,
  a tab, a double quote, a backslash or a newline - and `core.quotePath=false`
  suppresses only the non-ASCII half of that. Such a name matched no `*.php`
  pattern, named no file on disk, and dropped out of the batch while the hook
  still exited 0. The path list is now read with `-z`, the form Git provides for
  machine consumption.
- A `phpstan` check declared with `"level": "max"` no longer becomes `--level=0`.
  The level was read with `(int)`, so the strictest setting silently produced the
  weakest analysis; a level the factory cannot read is now a configuration error.
- `memory validate` accepts Markdown rows whose first or last cell is empty, and
  treats an escaped `\|` as cell content. The row splitter trimmed *runs* of
  pipes, so such a row lost a column and the whole MEMORY file was rejected as
  malformed.- Checklist evidence must now resolve to a file inside the bundle or the project.
  A trailing `is_file($reference)` accepted any readable path on the machine, so
  `/etc/hostname` counted as evidence and a required `human_review` item passed
  on an artifact belonging to no task.
- Probe answers keep numeric evidence ids as strings; PHP's integer-like array
  key coercion had been emitting them into the graded report as JSON numbers.

### Validation

- 86 new tests, each confirmed red before its fix and green after. The
  commit-message and pre-commit tests drive a real repository and a real
  `git diff --cached` rather than a stub.
- The cleanup modes are verified by committing for real under each setting and
  asserting the prediction equals what Git stored, so the assumption underneath
  the validator is checked against Git rather than asserted in a comment.
- The comment-string selector is covered deterministically across Git generations
  without needing several Git binaries; only the tests that assert Git's own
  handling of `core.commentString` are gated on Git 2.45.

## 0.16.3 - 2026-08-14

### Added

- Added top-level `agent-loop prompt guidance-gaps`, delegating to released
  `agent-recall-compiler 0.12.2`. The opt-in L2 technique creates a
  project-specific implementation prompt that maintains task-local
  `implementation-notes.html` and distinguishes ordinary decisions from
  actual missing, stale, or conflicting spec, docs, skill, workflow, tool
  contract, code, or test authority.
- The generic Recall-owned `prompt` namespace also exposes context-light
  `prompt future-work`; governed Runs should continue to use `workflow reflect`.

### Changed

- Requires `voku/agent-recall-compiler ^0.12.2`.
- Agent-facing prompt primitive docs now explain the guidance-gap journal,
  `HUMAN_DECISION_REQUIRED` boundary, non-commit default, and the raw-versus-
  governed future-work reflection boundary.

### Validation

- Clean-consumer prompt dogfood executed the installed
  `agent-loop prompt guidance-gaps` command and asserted journal, authority,
  opt-in, blocking, and non-commit semantics against Recall `0.12.2`.
- Dogfooding the technique found the missing Loop prompt-primitives
  documentation surface and the raw-versus-governed future-work ambiguity
  before release.
- PHP 8.3/8.4/8.5, PHPStan and project rules, acceptance/prompt candidate
  dogfoods, installed release-set, execution-contract, self-shape,
  deterministic slop review, AccessLint and CodeRabbit were green on the
  exact feature candidate before merge.

## 0.16.2 - 2026-08-14

### Changed

- Requires `voku/agent-learning ^0.11.1` and `voku/agent-recall-compiler ^0.12.1`. The default Dream report now exposes selected-versus-judged guidance completeness, and the installed Recall consumer skill teaches the released outcome-honesty contract instead of treating compiler placeholders as feedback.
- Candidate clean-consumer dogfood resolves the declared minimum Recall release from the package contract rather than relying on a synthetic path-repository version.

### Fixed

- Self-shape no longer logs Recall's pre-filled `unknown` rows as though the runner had judged guidance it never read. A caller without evidence can explicitly withhold the judgement with a bounded reason; silent absence still blocks close.
- `workflow close` accepts withholding only from a current `selected=true` selection event, canonicalizes the current selected set, and does not warn by reading a missing `outcomes.jsonl` in a legitimate all-withheld run. An existing unreadable outcome history fails explicitly.
- Self-shape resolves the current Contract revision instead of assuming revision 1, so evidence remains bound after a Contract revision.

### Validation

- PHP 8.3/8.4/8.5, diagnostics and project PHPStan rules, acceptance/prompt-primitives clean-consumer dogfood, installed release-set dogfood, governed execution-contract dogfood, deterministic slop review, self-shape, AccessLint and CodeRabbit were green on the exact current-base candidate before merge; the exact merge commit also passed main-branch CI.


## 0.16.1 - 2026-08-14

### Changed

- Requires `voku/agent-recall-compiler ^0.11.6`, whose canonical `agent-recall-consumer` skill now matches the live Recall CLI and compact `.agent-loop` defaults.
- `agent-loop init install-assets` now installs both Loop-owned workflow skills and the installed Recall package's canonical skill tree, including `operating-prompts.json`, without requiring callers to know or pass the dependency's skill root.
- Agent-facing task-start, L2-context, investigation, learning-closeout, and review-close guidance now follows the current PLAN -> APPROVE workflow, `ProjectLayout` path ownership, Run learning decision, and accepted-risk boundaries.

### Validation

- Agent-facing regressions reject retired or configurable hard-coded paths, normalize wrapped command examples, and verify documented `workflow` / `init` subcommands against the live CLI help.
- Candidate dogfood derives the minimum Recall release from `composer.json`; clean-consumer tests inspect the installed Recall skill contents rather than only checking that a file exists.
- PHP 8.3/8.4/8.5, PHPStan and project rules, acceptance/prompt-primitives candidate dogfood, installed release-set dogfood, governed execution-contract dogfood, deterministic slop review, and self-shape were green on the current combined tree before merge.
## 0.16.0 - 2026-08-14

### Changed

- Requires `voku/agent-learning ^0.11.0`, which allocates record IDs instead of
  deriving the next number from locally visible files. `agent-loop learn
  finding-id` now hands out a collision-resistant finding ID, so parallel
  branches stop allocating the same one.
- `agent-loop map search-index` and `agent-loop map search` now default to the
  database path `ProjectLayout` owns (`.agent-loop/map/search.sqlite`). They
  previously fell through to agent-map's retired `.agent-map/` default, which is
  read by nothing in the governed workflow. Pass `--database` explicitly to keep
  a custom location.
- `workflow approve` reports when no search index exists, because Recall still
  compiles without ranked map evidence and a quietly narrower context is
  indistinguishable from a correct one.

### Fixed

- `init doctor` and `init sync-githooks` recognise a linked Git worktree. Both
  inferred repository state from `is_dir(<root>/.git)`, but `git worktree add`
  stores `.git` as a file, so a valid checkout was reported as "no repository"
  and `sync-githooks` installed six hook files while silently skipping
  `core.hooksPath` - leaving the hook integration inert in the layout agents
  work in most.
- The self-shape runner detects recorded findings by identity across every
  findings state directory. It watched `findings/validated/` only, so
  consolidating a finding - the normal end of its lifecycle - made a change
  whose subject was recording learning look as though it had recorded none.

### Added

- Two project PHPStan rules with failing fixtures and exact expected
  diagnostics: `NoGitDirectoryShapeAssumptionRule` rejects inferring repository
  state from the shape of `.git`, and `NoInProcessPhpstanRuleTestCaseRule` gives
  the reviewed tooling-isolation rule a detector instead of a shell convention.
- A frozen real-task replay suite recording where decisive evidence was lost
  along map discovery, Recall selection and context projection. Its assertions
  fail if a future change "fixes" a replay by widening search, changing ranking
  or raising the context budget.
- `composer review:slop-baseline` refreshes the line-shifted slop baseline next
  to the check it serves.

### Learning

- The Learning pipeline had never been run in this repository: 23 validated
  findings and no proposals, so `finding -> proposal -> reviewed decision ->
  durable guidance` had never been walked once. 28 findings are now
  consolidated into 15 proposals; 6 candidates await a named human approver,
  and 9 were acknowledged as `NO_DURABLE_LEARNING` with recorded reasons.
- Validated `finding.2026-08-14.008`: a derived state path needs one owner for
  reading and writing. The search index was read by `workflow approve` and
  written by nothing, so ranked evidence silently never reached the governed
  context. Same task, same ranking, same budget: 17 context lines with the
  decisive API absent, 55 with it present.
- Validated `finding.2026-08-14.015`: read a diff for what it removed. An
  invariant that held by construction needs an explicit assertion once its
  construction changes, a random source is injected rather than sampled by a
  test, and a process call is not a drop-in for a filesystem check.

### Validation

- PHP 8.3/8.4/8.5 tests and gates, project PHPStan rule fixtures out of
  process, deterministic slop review, governed execution-contract dogfood,
  installed release-set dogfood, prompt-primitives clean-consumer dogfood, and
  agent-loop self-shape, all green before merge.
- Evidence conservation was measured on real consumer replays in
  `voku/simple-php-code-parser` and `voku/anti-xss` rather than on synthetic
  prompts.

## 0.15.2 - 2026-08-14

### Changed

- Requires `voku/agent-recall-compiler ^0.11.5`. Recall now owns and ships the
  first-party operating-prompt catalog beside its consumer skill, so Loop uses
  `vendor/voku/agent-recall-compiler/skills/agent-recall-consumer/operating-prompts.json`
  instead of synchronizing Recall behavior through a separately pinned
  `agent-skills` commit.
- `agent-loop-l2-context` now owns only Loop orchestration around Recall and
  defers Recall prompt schema, recipe semantics, and review primitives to the
  Recall-owned skill. This removes a second Markdown implementation that had
  already drifted from Recall's current L2 construction contract.

### Learning

- Validated `finding.2026-08-14.005`: skills and machine-readable instruction
  assets whose correctness depends on a tool's CLI, schema, generated files,
  output contract, or runtime behavior belong in that tool's repository and
  ship/test with the implementation. Generic skill collections keep only
  tool-neutral principles or references to the canonical owner.

### Validation

- The ownership handoff passed PHP 8.3/8.4/8.5 CI and diagnostics, project
  PHPStan rules, acceptance and prompt-primitives clean-consumer dogfood,
  governed execution-contract dogfood, installed release-set dogfood,
  deterministic slop review, and agent-loop self-shape before merge.


## 0.15.1 - 2026-08-14

### Added

- `workflow status <task-id> --expect <state>` turns the read-only Run
  projection into an exact, CI-assertable lifecycle check without changing the
  existing status exit semantics when no expectation is supplied.
- Prompt review now has an installable falsification path end to end: the Loop
  review namespace exposes Recall's context-light `review first-draft`, governed
  `review code <task-id>` includes the same first-draft lens with task artifacts,
  and installed `agent-skills` can supply project-grounded L2 recipes such as
  `adversarial-review` through their copied `operating-prompts.json` manifest.

- `voku/itp-context` is a runtime dependency, and `src/Context/ArchitectureRules.php`
  declares four rules with the `Rule` attribute on the symbols they constrain:
  `ProjectLayout` owns every state path, Workflow calls typed package APIs,
  generated evidence is never approval, and external evidence tools stay
  optional. Each names the check that catches the next violation, each was
  violated at least once by a change that passed review, and `composer ci` runs
  `context:validate`.
- A `slop-scan` CI job reviews the candidate against `slop-baseline.json` using
  `slop-scan.config.json`, so the gate fails on findings a change adds rather
  than on the repository's existing history. `composer review:slop` runs the
  same check locally. It installs from `tools/slop-scan` because 0.1.4 cannot
  co-resolve with `agent-map` and 0.1.5 is untagged.

### Changed

- Requires `voku/agent-recall-compiler ^0.11.4`, whose released prompt surface
  preserves acceptance/scope/evidence boundaries and provides the first-draft
  review primitive. Prompt, acceptance, execution-contract, release-set, and
  installed-asset dogfood now use the same released Recall floor and the same
  pinned first-party `agent-skills` catalog instead of testing stale prompt
  combinations.
- `voku\AgentLoop\Cli\OptionTokens` owns argv option parsing. Twelve commands
  carried a private copy of the same loop, ten byte for byte — including one
  added in this release. `slop-scan` reported the cluster; the extraction
  removed 13 duplicated methods across 12 files. `value()` now resolves to the
  first non-empty occurrence, which differs from the old single-value copies
  only for a repeated option whose first value is empty — an input none of
  those commands accept.

### Fixed

- Task-scoped `verify` now requires the exact task Markdown or durable Contract
  when task files exist, and filters
  `agent-kanban` failures to that task while retaining board-wide failures, so a
  missing task cannot pass and unrelated task-local drift cannot block it.
- Run projection now resolves board context through `agent-kanban`'s canonical
  config/metadata/inference rules. The metadata-only board created by `init
  scaffold` is therefore linked instead of reported as unconfigured, and the
  scaffold no longer writes stale derived `Source` or `Done count` metadata.
- Agent-facing guidance, hook guards, edit help, and dogfood fixtures use the
  canonical `.agent-loop/map` paths and current Contract/Learning commands.

- The isolated tool projects pin `config.platform.php` to this package's lowest
  supported PHP. Their lock files had been resolved on 8.4 and pulled
  `symfony/string` 8.1, which requires PHP >= 8.4.1, so CI on 8.3 could not
  install the tooling at all. A test now fails when a tool project stops
  pinning, or pins a PHP this package does not support.
- `RuntimeException` raised for invalid dogfood JSON now carries the
  `JsonException` as `previous`, and three `@param mixed $value` annotations
  that only repeated the native signature are gone. Both were `slop-scan`
  findings.

### Added

- The real-issue acceptance model in `docs/agents/dogfood/real-issue-acceptance.md`:
  candidate pre-screen, freeze, three separate evidence planes (`agent-map`
  structure, `voku/itp-context` architecture intent, `voku/slop-scan` candidate
  delta), regression before implementation, project-native gates as the
  correctness authority, and a per-tool usefulness ledger in `LEARN`. It maps
  onto the existing governed phases and adds no lifecycle state.
- `init tools` probes the external evidence tools `itp-context` and `slop-scan`
  beside `rg`, `git`, `php`, `composer` and `docker` — none of which this
  package installs either. A project-local installation (`vendor/bin` or an
  isolated `tools/` project) is preferred over an ambient PATH build, the
  reported path is the one to invoke, and an absent tool is information rather
  than a warning. `agent-loop-l2-context` and `agent-loop-code-review` route to
  the planes when the inventory reports them.
- `RealIssueEvidenceToolBoundaryTest` keeps the installation boundary
  executable: `voku/itp-context` and `voku/slop-scan` are invoked from isolated
  tool projects, not declared as dependencies of this package. The
  Simple-PHP-Code-Parser conflict that used to force this (`^0.22` against
  `^0.21`) is resolved by `slop-scan` 0.1.5; the boundary now rests on the PHP
  8.3+ floor, on keeping agent tooling out of consumers' dependency trees, and
  on neither tool having earned a place inside a gate yet.

- `init sync-tools` installs the isolated evidence tool projects from
  package-owned templates in `docs/agents/tools/`, following the existing
  `sync-*` contract: managed entries in a target manifest, `--dry-run`,
  `--force` and `--adopt-existing`, stale managed entries removed, unmanaged
  targets refused. It writes project files and never runs Composer — that
  reaches the network and picks versions, so the command names it instead.
- Isolated tool projects `tools/itp-context/` and `tools/slop-scan/`, pinned by
  their committed lock files, so the documented installation boundary is
  executed rather than described. `tools/slop-scan/slop-scan.php` works around
  `voku/slop-scan` 0.1.4 resolving its autoloader at a path that exists only in
  a standalone checkout.

### Fixed

- `init tools` reported the `agent-map` index from the pre-consolidation
  `.agent-map/php-symbols.json` while `ProjectLayout` had moved it to
  `.agent-loop/map/php-symbols.json`, so a built index was reported as never
  built and a configured `state_root` was ignored. The probe now asks the
  layout owner for both the location and how to display it.

## 0.15.0 - 2026-08-12

The pre-1.0 semantic reset (#19). Ownership moves to the packages that can
actually keep each promise, and every breaking change here deletes a
demonstrated contradiction rather than expressing a preference.

Requires agent-session ^0.5.0, agent-learning ^0.10.0 and
agent-recall-compiler ^0.11.0. There is no compatibility shim anywhere in this
release: a wrong path or a stale artifact fails loudly instead of being guessed
at.

### Changed

- **Breaking:** PLAN is durable before a Session exists. `workflow plan` writes
  a Contract and creates no Session and no Run. APPROVE binds that exact
  approved revision to a governed Run with its own `run_id`, so Run identity is
  never derived from Session identity.
- **Breaking:** a governed Run records the durable Learning repository it is
  governed against. `close`, `learn`, `report` and the Run projection read that
  binding, and a `--learning-root` that disagrees is refused rather than
  silently reading a different repository. Previously close gated on the
  caller's flag while the projection it then wrote re-derived the location from
  the layout default — close reported success while the durable manifest it
  produced in the same command said the Learning decision was missing, and that
  contradiction outlived Session pruning.
- **Breaking:** repository-local workflow state lives under `.agent-loop/`, and
  `ProjectLayout` is the only thing that resolves a state path. `state_root`
  moves the whole tree; `sessions_root`, `learning_root` and `recall_root`
  override one branch each, via `.agent-loop/init.json`.
- **Breaking:** `workflow status`, `context` and `report` render from the
  durable Contract and owner artifacts instead of Session-held state; the
  pre-Contract workflow shortcuts and `workflow start` are removed.
- **Breaking:** the CLI exposes only pruneable Session commands. Durable
  approval and Learning close-out are owned by `agent-loop` and
  `agent-learning`.
- `close` reports which gate failed. Gate details were collected and then
  discarded, so a caller saw `gates failed` with every gate printed `[OK]`, and
  the Contract-binding refusal reached only STDERR.

### Added

- `agent-loop init paths [--format=text|json]` reports where this project keeps
  its workflow state, so an agent can ask instead of assuming `.agent-loop/`.
- L2 execution contracts are governed end to end, and the gate proving it now
  requires anchors only the current Contract could supply rather than the
  recipe template's own scaffolding.
- Consumes agent-map 0.5 discovery, 0.6 architecture discovery and 0.7 temporal
  evidence.

### Upgrading

See `UPGRADING.md`. Run artifacts written before this release are rejected by
name; re-run `workflow approve` to re-prepare the Run against the same approved
Contract revision. Durable Contracts, verification receipts and Learning
decisions are untouched.

Note: 0.14.0 was prepared but never released; its content is superseded by this
release.

## 0.13.0 - 2026-08-07

- Pre-commit checks are declared by type instead of by command line:
  `php-lint`, `phpcs`, `phpcbf`, `php-cs-fixer`, and `phpstan` render the standard
  tool invocation from the package, so a repository configures its rule set
  (`standard`, `config`, `level`, `memory_limit`) rather than another wrapper
  script. `php-lint` runs per file because `php -l` takes exactly one path.
- `init sync-subagents --agent=claude` renders repo-managed subagent roles into
  `.claude/agents/*.md` (override with `CLAUDE_AGENTS_DIR`), and `--agent=all`
  now includes Claude. `install-assets --agent=claude` therefore installs the
  bundled investigator, surgical-builder, and code-reviewer roles as well;
  repository hooks remain Codex-only.

- `init sync-hooks --agent=claude` installs a host-owned hook bundle for Claude
  Code. Claude registers hooks inside `settings.json` rather than in a hooks
  file, so the sync owns exactly one key: it merges `hooks`, writes every other
  setting back unchanged, and records `settings.json#hooks` in the target
  manifest. That manifest entry is what makes the unmanaged-target refusal,
  `--force`, `--adopt-existing`, and a later stale-removal behave the same way
  they do for file-based targets. `CLAUDE_CONFIG_DIR` overrides the target
  directory; the source root defaults to `docs/agents/claude-hooks` and is
  configurable through `claude_hooks_root` or `--hooks-root`.
- `init validate --kind=hooks --agent=claude` validates such a bundle. Claude has
  no required event - a bundle may register only `PreToolUse` guardrails - but a
  hook command must still call a script inside `.claude/hooks/`, so a bundle
  cannot point at an unmanaged path.
- Hook reading and validation moved into a client-agnostic `HooksDefinition`.
  `CodexHooksDefinition` keeps its public API and now delegates, which is why the
  Codex contract (required `SessionStart`, `SubagentStart`, `PreToolUse`, commands
  under `.codex/hooks/`) is unchanged.
- `agent-loop githooks pre-commit` and `agent-loop githooks commit-msg` implement
  the hook logic every PHP repository was re-writing: skip merge commits, list the
  staged files, drop the excluded ones, batch them, stop at the first failing
  check - and for the message: header pattern, leftover template placeholders, a
  required section that must contain something, and a nudge when that section is
  short and vague. The project-specific half (check commands, commit convention)
  is data in `.agent-loop/githooks.json`; without that file both hooks are a
  no-op, so installing them cannot break a repository that has not configured
  them yet.
- `init sync-githooks` installs the package-owned Git hooks into a host
  repository and points `core.hooksPath` (and optionally `commit.template`) at
  them. The hooks themselves are generic - `post-merge` and `post-checkout` keep
  the agent-map index in step with the working tree - while the project-specific
  part (container service, image, workdir, user, index paths) is rendered next to
  them as `lib/agent-loop-hooks.env` instead of being copied into a new shell
  script per repository. Hooks the host owns, such as `pre-commit` and
  `commit-msg` in the same directory, are never read, rewritten, or removed: only
  the installed entries enter the target manifest.
- The container lookup those hooks need (inside the container, through compose,
  through a matching image, or plain host execution) now lives once in  `githooks/lib/agent-loop-hooks.sh`, together with a path mapper so a hook can
  forward Git's temporary index for `git commit --only`.
- Shipped `make/agent-loop.mk`. A host repository includes it instead of
  maintaining one Make wrapper per client, and overrides `AGENT_LOOP_BIN`,
  `AGENT_LOOP_CONFIG`, or `AGENT_LOOP_SYNC_FLAGS` when it needs its own
  entrypoint. The asset content stays in the host repository; only the commands
  live in the package. A contract test fails if the include calls an `init`
  subcommand this package does not implement.

## 0.12.0 - 2026-08-07

- `workflow manifest <task-id>` projects the run manifest v1 contract: the one
  place that names the kanban card, session, work brief revision and approval,
  map and search-index state, recall compilation and output hashes, edit bundle,
  verification, review, and learning decision as a single related run. It is
  read-only by default; `--write` persists the projection atomically, and
  `--format=json` is the stable machine surface. Consumers previously had to
  reconstruct that relationship from directory names and per-package
  conventions. The manifest describes the owning artifacts, it does not replace
  any of them. See `docs/architecture/run-manifest-v1.md`.
- `workflow plan`, `workflow approve`, and `workflow close` refresh the manifest
  at their transitions, so the projection is current without a separate command.
  A refresh failure is reported as its own `[FAIL]` with the state that did
  change and the `workflow manifest <task-id> --write` recovery step,
  rather than being folded into the command's normal exit code.
- `workflow status` is now rendered from that same projection and accepts
  `--format text|json`. The joined view and the manifest can no longer disagree,
  because there is only one projection left to disagree with.
- `workflow approve` is safe to rerun. It detects that the current brief
  revision is already approved and resumes at recall compilation instead of
  approving twice, which previously turned a failed compile into a state that
  could only be fixed by hand. Before a newly approved revision is compiled, the
  superseded recall output is archived rather than overwritten, so a failed
  recompile leaves the previous revision's evidence intact instead of a half-
  written canonical directory.
- The package now ships its own reviewed agent behavior and no longer points
  agents at RTK. Installed skills: `agent-loop-discipline` (concise human-facing
  communication, smallest correct change, bounded context, and the rule that raw
  evidence is never compressed or rewritten), `agent-loop-investigate`,
  `agent-loop-surgical-edit`, `agent-loop-code-review`,
  `agent-loop-simplify-review`, `agent-loop-simplify-audit`, and
  `agent-loop-dogfood`, plus three bounded roles - investigator, surgical
  builder, code reviewer - for clients that expose a repository-local role
  format. The mechanisms adapted from the MIT-licensed Caveman and Ponytail
  projects, reviewed at fixed commits, are credited and mapped one by one in
  `docs/agents/THIRD_PARTY_NOTICES.md`; the reasoning and the rejected
  alternatives are in `docs/agents/dogfood/2026-08-07-first-party-discipline.md`.
- `agent-loop init install-assets --agent=<agent|all>` installs those assets
  from the Composer package with `--dry-run`, `--force`, and `--adopt-existing`.
  Nothing is downloaded and nothing is configurable: the assets are immutable
  and package-owned, which is what makes "the agent read the guidance we
  shipped" a checkable claim. `init install-plan` is correspondingly now an
  offline plan for those assets instead of a set of third-party installer
  commands, and `init tools` no longer probes for `rtk`.
- Codex gets native support rather than a translated approximation: roles are
  rendered as Codex role TOML with the `name`, `description`, and
  `developer_instructions` its config layer requires, and the bundled PHP hooks
  supply discipline context on `SessionStart` and `SubagentStart` and a
  `PreToolUse` policy on `Bash`. `init status`, `init validate`, and `init
  sync-subagents` report and check those manifests.
- Codex hook command validation rejected nothing after the hook path. A command
  that matched `php .codex/hooks/context.php` was accepted with arbitrary
  trailing shell content still attached. Only the exact
  `--event=SessionStart|SubagentStart` suffix is accepted now.
- Added the installed release-set gate (`tools/release-set-dogfood.php`), which
  installs the `agent-*` packages as a clean Composer consumer and runs the
  lifecycle against that installation - catching an installed package that loads
  a sibling checkout or a nested `vendor/` tree, which package-local tests
  structurally cannot see. `composer ci` also runs the new
  `composer dogfood:discipline` behavioral gate. Documented in
  `docs/testing/installed-release-set-gate.md` and
  `docs/architecture/supported-release-set.md`.
- Dependency constraints are unchanged.

## 0.11.0 - 2026-08-06

- `workflow status` is now one joined lifecycle view instead of six independent
  green lights. It names every stage - session, work brief, recall, edit bundle,
  review, learning - and ends with the single next command for wherever the task
  actually stands. Six packages each reporting their own status left the reader
  to join six state machines by hand, which is where the surprises lived.
- `workflow plan --ephemeral` (and `session start --ephemeral`, from
  `voku/agent-session` 0.3.0) declares a session an experiment. `agent-loop
  verify` skips ephemeral sessions instead of failing the repository-wide gate
  for a throwaway, and `workflow status` shows it as an experiment and asks for
  it to be closed.
- Added `docs/agents/LIFECYCLE.md`: the cross-package contract for DISCOVER →
  PLAN → APPROVE → PREPARE → EXECUTE → VERIFY → REVIEW → LEARN → CLOSE, with the
  owning package, inputs, outputs, failure state and recovery command for each
  transition - written from real runs, including the parts that are still
  uneven.
- The dispatcher raises a too-small `memory_limit` to 512M, because several
  commands read a large map index and die on a default 128M process. It is a
  floor and never a ceiling: `MemoryLimit` interprets PHP's shorthand, so
  `-d memory_limit=4G` stays 4G. A plain `(int)` cast reads `2G` as `2` and would
  have clamped a deliberately raised limit down to 512M - breaking exactly the
  heavy commands the floor exists for. Unlimited (`-1`) and unparseable values
  are left untouched.
- The binary resolved its autoloader by preferring the package's own `vendor/`
  directory. When one is present next to an installed copy - a path repository, a
  mirrored checkout, a stale local install - that autoloader wins and silently
  loads *its* dependencies instead of the project's. Found by a release-set smoke
  test that reported `Undefined property Session::$ephemeral` against an
  installed version that plainly had it. The outer autoloader is now tried first.
- Requires `voku/agent-session` `0.3.*`.

## 0.10.1 - 2026-08-05

- RTK guidance in `agent-loop-workflow` and `docs/agents/INFO_Agents.md` now
  distinguishes clients that carry the `rtk hook claude` PreToolUse hook, which
  rewrite commands on their own, from clients that need an explicit `rtk` prefix.
  Hand-prefixing in a hook-equipped client adds nothing.
- Both documents now state that `rtk discover` / `rtk learn` derive coverage from
  session transcripts, which store the pre-hook command text: a rewritten command
  is counted as "not using RTK", so a low coverage number is not evidence on its
  own. The guidance names the two checks that settle it - a `rtk hook claude`
  probe for the rewrite, `rtk gain` for what actually executed.
- Added the rule that a bind-mounted repository needs no `docker cp`: files a
  container command has to read belong in a git-ignored scratch path
  (`.agent-loop/tmp/`), which is also one of the commands RTK does not filter.

## 0.10.0 - 2026-08-05

- `workflow approve` now passes `--map-search-index .agent-map/search.sqlite` to
  the recall compiler when that file exists, so a brief that names no exact
  target still gets ranked candidates. A repository that never ran
  `agent-map search-index build` produces exactly the same briefing as before -
  the derived index is a cache, and its absence is not an error.
- Requires `voku/agent-recall-compiler` `^0.9.0` for the flag.

## 0.9.2 - 2026-08-05

- Requires `voku/agent-map` `^0.4.0` and `voku/agent-recall-compiler` `^0.8.1`.
  The edit orchestration and map-refresh paths are unchanged; the bump is what
  unblocks the 0.4.x agent-map line for the whole tree, including the derived
  hybrid-search index and the parallel chunk extraction added there.

## 0.9.1 - 2026-08-05

- `workflow help` advertised `--accept-risk <reason>` on its own, which 0.9.0
  refuses. The usage line now shows the required `--accept-risk-by <name>` as
  well; a CLI that documents a flag combination it rejects is worse than one
  that documents nothing.

## 0.9.0 - 2026-08-05

- `workflow close` now gates on edit verification: when
  `.agent-loop/edit/<task-id>/` exists it must contain a
  `verification-result.json` with status `passed`. A task that never ran
  `agent-loop edit` has no bundle and is not asked for one - demanding one would
  only encourage faking it - but a bundle that exists and was never verified
  blocks the close, which is the case the gate is for.
- The accepted-risk override now records who overrode it, why, and every gate
  that was failing at that moment, including which validation evidence was
  missing, in `.agent-loop/risks/<task-id>.accepted-risk.md` and a
  machine-readable `.json` beside it.
- **Breaking:** `--accept-risk` now also requires `--accept-risk-by <name>`. An
  override without a named owner is an anonymous decision, which is exactly what
  the record exists to prevent.
- Gates report why they failed instead of only that they failed, and every gate
  still runs after the first failure: a human deciding whether to override needs
  the whole picture, not the first problem in the list.

## 0.8.0 - 2026-08-05

- Added `agent-loop edit verify --bundle=.agent-loop/edit/<task-id>`, which
  verifies one concrete edit execution and writes `verification-result.json`
  into the bundle. It is not `agent-loop verify`, which checks cross-package
  consistency and drift; those stay separate commands.
- The command loads `verification-plan.json`, `verification-key.json`,
  `agent-result.json` and `execution.json`, and refuses to grade anything whose
  bindings do not line up: the key must be cut from the plan, the answer sheet
  must answer that same plan, and task and target must match across all of
  them. A mismatch exits 2 and writes no result, because a graded number from
  mismatched artifacts looks exactly like evidence.
- Grading: canonical probe answers against the private key (set equality, so
  order and duplication never decide a grade), checklist evidence resolved
  against real artifacts, and the declared objective gates - runner exit, PHP
  lint of the changed files, post-edit map freshness, target resolvability.
- Gates that shell out (`approved_validation_command`, `agent_loop_verify`)
  report `not_run` unless `--run-commands` is passed, and a required gate that
  did not run fails the verification. Refusing to run a command that arrived in
  a JSON file is allowed; recording it as passed is not.
- The post-edit map is refreshed into a bundle-local `post-edit-map.json` copy,
  never the shared index, so verification observes the repository instead of
  mutating it.
- `agent-result.json` now records the canonical symbol id in `target`, with the
  string the caller typed kept as `requested_target`. The plan and key are keyed
  on the canonical id, and the previous mismatch made every bundle unverifiable.
- Exit codes: 0 verified, 1 verification failed, 2 the bundle could not be read.

## 0.7.0 - 2026-08-05

- Requires `voku/agent-recall-compiler` `^0.8.0`, which emits
  `verification-plan.json` and the verifier-owned `verification-key.json`.
- `agent-loop edit` now writes `agent-result.json` into the edit bundle: the
  structured answer sheet a verifier grades against the private key. It records
  the plan the edit is bound to (`verification_plan_sha256`), the
  `changed_files` observed by diffing a working-tree snapshot taken before the
  runner against one taken after, the commands this process actually invoked
  with their exit codes and stdout hashes, and the runner outcome; and it seeds
  one empty slot per knowledge probe and checklist item so an unanswered probe
  is visibly unanswered instead of silently absent.
- The result file carries no expected answers, scores, verdicts or generated
  learnings by design, and `changed_files_source` separates an empty diff from
  an unreadable repository. `execution.json` gained an `artifacts.agent_result`
  pointer.
- A repository without Git, or a Git invocation that fails, yields an
  unavailable snapshot rather than a failed edit.

## 0.6.8 - 2026-08-04

- Requires `voku/agent-map` `^0.3.0` and `voku/agent-recall-compiler` `^0.7.2`.
- Added `agent-loop map refresh`, which re-analyses only changed or new files
  and patches them into the existing index instead of rebuilding the whole
  scope. Like `map build` it defaults `--root` and `--out` to the dispatcher
  root; previously only `build` did, so a `refresh` reached through the
  dispatcher would have resolved both against the current working directory and
  written the refreshed index somewhere other than where it read it from.
- Documented that `--paths` should stay on directories: PHPStan disables its
  result cache as soon as it is handed individual files, which makes every
  rebuild a cold rebuild.

## 0.6.7 - 2026-08-03

- Added `edit --phpstan-memory-limit`, forwarding an explicit positive limit to
  `agent-map` while rebuilding the PHPStan semantic map.
- Added repeatable `edit --focus=TEXT`, recorded in the execution request and
  compiled into bounded primary-source windows for literal, surgical changes;
  this mode omits optional relation slices.
- Added `edit --runner=mechanical` for an exact scoped literal replacement.
  It requires one match inside the resolved method, verifies the map hash,
  lints and reverts on failure, and records zero model tokens/tool calls.
- Added `edit --runner=auto` as the token-safe edit router. Exact replacement
  proof selects the mechanical PHP runner; otherwise it records
  `escalation_required` without launching a model. External model execution
  remains an explicit `--runner=command` decision.
- Requires `agent-map` 0.2.1, `agent-recall-compiler` 0.7.1, and
  `agent-session` 0.2.2 or newer for the focused edit and workflow behavior.
- Added package-owned historical replay coverage for a public one-line PHP fix.
  It compares `edit --runner=auto` against the committed result and a guarded
  Linux file-wide replacement baseline without invoking a coding agent.
- `init tools` now inventories optional RTK availability so agents can use it
  at the outer shell boundary for compact command output.

## 0.6.6 - 2026-08-03

- Added `agent-loop edit CLASS::METHOD -- INSTRUCTION`. The command builds or
  refreshes the PHPStan-backed `agent-map`, rejects missing, ambiguous,
  conflicted, or stale targets, compiles target-aware recall through
  `agent-recall-compiler` 0.7, and writes one auditable execution bundle.
- Added a safe non-executing `stdout` runner and an explicit shell-free
  `command` runner that receives `prompt.md` on stdin and records stdout,
  stderr, exit code, map digest, recall digest, and artifact hashes.
- Requires `voku/agent-map ^0.2` and `voku/agent-recall-compiler ^0.7`.

## 0.6.5 - 2026-08-02

- `workflow plan` accepts repeatable `--behavior-anchor` values and preserves
  them in the approved work brief. Workflow reports expose those anchors so
  the implementation and review evidence can be checked against the intended
  behavior.
- Documented the dream-maintenance command for governed guidance curation.

## 0.6.4 - 2026-07-28

- Docs-only sync pass: fixed the review-report path documented in
  `README.md` and `agent-loop-review-close/SKILL.md`, which still said
  `.agent-recall/reviews/` after 0.5.0 moved blind-spot/code-review output to
  `<recall-root>/<task-id>/reviews/`. Documented the `agent-loop verify
  --task-id=ID` flag (added in 0.5.0), which had no README coverage. Added the
  `workflow` and `init` namespaces to the README's "Exact available commands"
  reference block, which previously listed every other namespace but those
  two despite claiming to be the complete, verified command surface. Listed
  `init validate`, `init sync-subagents`, `init sync-hooks`, and `init
  scaffold` in the README's "Init" section command list, which only showed
  `doctor`/`status`/`tools`/`install-plan`/`sync-skills`.

## 0.6.3 - 2026-07-23

- Documented `--tag` on `workflow plan` and tag-based document-manifest
  matching in this package's own `agent-loop-workflow` and
  `agent-loop-l2-context` skills, so a project syncing these skill files
  (`init sync-skills`) gets the same guidance that was already in the
  README.

## 0.6.2 - 2026-07-23

- `workflow plan` accepts optional, repeatable `--tag LABEL`, forwarded to
  `agent-session brief create`/`revise`. Tags flow through the approved work
  brief into recall compilation unchanged, so a task can be tied to
  cross-cutting learnings/documents (e.g. `identity`, `ldap`) that live under
  a directory unrelated to the changed files. Requires
  `voku/agent-recall-compiler` `^0.6.6` for tag-aware fact selection.

## 0.6.1 - 2026-07-22

### Added

- `workflow approve` now forwards an opt-in, Git-tracked
  `<learning-root>/recall-documents.json` manifest to the recall compiler. The
  manifest is the project policy for scoped Skill/ADR facts; workflow never
  scans all Markdown files.
- When a typed board card exists, approval writes a small revision-pinned
  Kanban context projection beside the approved session brief. `workflow
  context` renders its title, lane/status, and next action from compiled facts
  without reparsing board Markdown.

### Changed

- `workflow plan` creates or revises a candidate work brief only. `workflow
  approve` compiles recall from the approved revision, preventing unapproved
  file lists from becoming a task briefing.
- Existing `.agent-map` indices now pass the host project root into recall, so
  an index built in Docker can be freshness-checked on the host instead of
  treating `/var/www/html` as the host checkout.
- Requires `voku/agent-recall-compiler` `^0.6.5`, which provides canonical
  recall bundles, scoped document facts, board projections, and map-root
  validation.

## 0.6.0 - 2026-07-20

- Added `agent-loop init tools [--refresh] [--max-age=SECONDS] [--cache=PATH]`,
  which probes whether `rg`, `git`, `php`, `composer`, and `docker` are
  reachable in `PATH` and whether an `agent-map` index exists, then caches
  the result (default `.agent-loop/tool-inventory.json`, gitignore this path)
  so agents don't have to re-probe availability at the start of every
  session. Unlike `init doctor`/`init status`, which stay read-only, this
  command's whole purpose is to write that cache file; it re-probes once the
  cache exceeds `--max-age` (default 3600s) or immediately with `--refresh`.
- `docs/agents/skills/agent-loop-l2-context/SKILL.md` (this package's own
  self-hosted skill, used when developing agent-loop itself) now points at
  `init tools` and stops gating `map` behind `workflow plan/approve`:
  querying the map is a plain lookup (like `rg`), useful any time a task
  touches more than one or two files. Note this is not a distribution
  mechanism -- `skills_root` always resolves against the *consuming*
  project's own root (`AgentAssetSourcePaths::fromSources()`), and `init
  scaffold` does not seed skill content, so other projects do not inherit
  this automatically; the README/CHANGELOG entries above are the actual
  discovery path for anyone hand-adapting a skill from this package.

## 0.5.0 - 2026-07-16

- Added `agent-loop verify --task-id=<id>`, scoping the tasks/sessions/recall
  checks to one task so an unrelated task's stale recall draft or broken
  task file no longer fails the run. `workflow close` now passes its own
  task id through automatically, so an unrelated task's drift can no longer
  block a close that is otherwise clean. package delegates, board, and the
  learning root stay repo-wide checks either way.
- `workflow context`'s map-symbol section no longer silently renders an
  empty "Relevant symbols" section for a directory-shaped `--scope` entry
  (the map index only matches exact file paths). A directory entry now
  expands to every indexed file under it; a scope entry that still matches
  nothing gets an explicit `[SKIP]` instead of no signal at all.
- Added `--adopt-existing` to `init sync-skills/sync-subagents/sync-hooks`,
  alongside `--force`. The existing unmanaged-target guard blocks overwrite
  unless one of these is passed; `--force` overwrites unconditionally,
  while `--adopt-existing` records an existing unmanaged target as managed
  *without* touching its content, so a first sync in an environment where
  the manifest file itself doesn't durably persist (e.g. a gitignored
  per-client target directory) doesn't have to keep using `--force`
  indefinitely -- the next sync, now that the target is managed, converges
  it normally.
- Requires `voku/agent-recall-compiler` 0.6.2+. `review blindspots`/`review
  code` now write their report/prompt files under a `reviews/` subfolder of
  the same `--output-dir` they read compiled recall inputs from (see that
  package's 0.6.2 changelog), instead of a hardcoded
  `.agent-recall/reviews/` that ignored a configured recall root entirely.
  `WorkflowReviewReportReader` (used by `workflow status/report/close`) now
  reads the report from `<recall-root>/<task-id>/reviews/<task-id>.blindspots.json`
  to match.

## 0.4.0 - 2026-07-16

- Implemented `init scaffold`, replacing the reserved
  `--profile=wsl2 --agent=<agent>` stub that always exited `1` with `not
  implemented yet`. It now takes only an optional `--dry-run`, creates the
  minimum local workflow structure (`.agent-loop/init.json`, `todo/board.md`,
  `session_plan/`, `infra/doc/agent-learning/findings/`) plus a `DEMO-1`
  example task and board card, never overwrites an existing file, and prints
  the next `board card show` / `workflow plan` commands to run.
- `workflow plan` and `workflow start` no longer require `--learning-root`.
  Added `WorkflowLearningRoot::resolve()`, which uses the explicit flag when
  given, else auto-detects `infra/doc/agent-learning` or the legacy
  `learning-root` directory under the project root, else fails with a message
  pointing at `init scaffold`.
- `Dispatcher`'s review `--output-dir` default now calls
  `RecallOutputRoot::resolve()` instead of a hardcoded `<root>/recall/`
  path, so `review blindspots`/`review code` pick up
  `infra/doc/agent-learning/recall-output` the same way `recall compile`
  does.
- Added `docs/quick-start.md` ("Your first governed task") and a README
  "Quick start" section walking `init scaffold` through plan, approve, and
  context in one path; `docs/agents/INFO_Agents.md` and the package/command
  tables no longer describe `scaffold` as reserved/planned.
- `composer require voku/agent-loop` install instructions now say
  `--dev`, matching how the package is actually consumed.

## 0.3.0 - 2026-07-14
- Added `RecallOutputRoot::resolve()`, a single config-driven source of truth
  for where a task's compiled recall briefing lives, replacing the hardcoded
  `<root>/recall/<taskId>` default and the ad hoc fallback added in 0.2.11.
  Configure `paths.recall_root` in `.agent-loop/init.json`; with no config it
  defaults to `<root>/infra/doc/agent-learning/recall-output` when that
  directory exists, else `<root>/recall`. Wired into `Dispatcher`,
  `AgentLoopVerifier`, and all four `Workflow*Command` classes so `workflow
  plan/context/status/report/close` and `agent-loop verify` always resolve
  the same path.
- Fixed `AgentLoopVerifier::checkRecallCoverage()` and
  `checkRecallStaleness()` resolving two different recall roots in the same
  `verify` run (the documented `--recall-root` flag was silently ignored by
  coverage checking); both now share one resolution.
- Restored the `current/meta.json` task_id-matching fallback in
  `checkRecallCoverage()` that 0.2.11's rework had dropped, fixing a real
  regression against `testRecallRootAutoDetectionAndCurrentFallback`.
- Added `PathResolver`, a shared absolute/relative path helper (extracted
  from `Init\AgentAssetSourcePaths`, which now delegates to it) with correct
  Windows drive-letter and UNC path detection; used by `RecallOutputRoot` and
  by all four `Workflow*Command` classes for their briefing-path display
  logic, replacing four independent, less robust copies of the same
  `str_replace`-based snippet.

## 0.2.11 - 2026-07-13

- Enhance recall logic to prioritize workflow metadata file.

## 0.2.10 - 2026-07-13

- Require `voku/agent-session` 0.2 for revision-bound validation evidence and
  explicit learning decisions.

## 0.2.9 - 2026-07-13

- Require the released `voku/agent-learning` 0.8 and
  `voku/agent-recall-compiler` 0.6 lines. The package no longer opts into
  Composer's global development stability.
- Added `workflow context`, a read-only budgeted view of the work brief,
  session state, recall selections, validation, and optional agent-map symbols.
- `workflow report` now distinguishes passed, failed, stale, and missing
  validation evidence by exact work-brief revision.
- `workflow close` now requires recorded validation, explicit selected-guidance
  outcomes, and a learning decision unless an accepted-risk bypass is recorded.

## 0.2.8 - 2026-07-13

- Migrated onto `voku/agent-kanban` 0.2.0's typed engine: `Dispatcher`'s `board` and `board:verify`
  namespaces now delegate to `voku\AgentKanban\Cli\CliApplication` instead of the removed
  `TodoBoardCli`/`TodoBoardVerifier`, and `AgentLoopVerifier`'s board check now delegates to the
  same `CliApplication::run(['agent-loop', 'verify'])` path. `board ticket`/`context`/`brief`
  became `board card show`; `board jira-sync` became `board external-sync
  --provider-class=<FQCN>`, so `Dispatcher` no longer takes a `JiraIssueProvider`/`projectPrefix`
  constructor argument — a host's `ExternalIssueProvider` implementation is now passed per
  invocation via `--provider-class`. Bumped the `voku/agent-kanban` constraint to `0.2.*@dev`.

## 0.2.7 - 2026-07-06

- `init install-plan` now prompts installing and verifying ripgrep (`rg`) alongside RTK and Caveman.

## 0.2.6 - 2026-07-06

- Updated agent-learning dependency to 0.8.0

## 0.2.5 - 2026-07-06

- Updated Skills files for the workflow of this package

## 0.2.4 - 2026-07-01

- Updated Skills files for the workflow of this package

## 0.2.3 - 2026-06-29

- Added Skills files for the workflow of this package

## 0.2.2 - 2026-06-29

- Added support for at least Windows paths (`init install-plan --profile=windows`)

## 0.2.1 - 2026-06-29

- Added a native Linux `init install-plan --profile=linux` variant alongside the WSL2 profile, reusing the same reviewed tool-install commands but with Linux-specific restart and boundary guidance.
- `init validate` now covers `skills`, `subagents`, `hooks`, and `all`, including canonical subagent frontmatter/path checks and Codex hook manifest validation.
- Added `init sync-skills`, `init sync-subagents`, and `init sync-hooks` with manifest-based stale-entry cleanup, unmanaged-target overwrite protection, dry-run support, and client target defaults for Codex, Copilot, Claude, and Antigravity.
- Added host-repo migration examples and expanded the portable guidance to cover RTK at the shell boundary, nested Make/Docker noise, and the need to audit host docs such as `AGENTS.md` and `README.md` for missing RTK guidance.

## 0.2.0 - 2026-06-29

- Added the `init` namespace for setup diagnostics, repo-managed agent-asset validation, WSL2 install-plan output, and reserved sync/scaffold command slots.
- `init` now validates repo-managed skills from a repo-neutral default source layout under `docs/agents/` (`skills`, `subagents`, `codex-hooks`, `tools`), with CLI/config path overrides for host repositories
- Expanded portable guidance to cover RTK at the shell boundary, nested
  Make/Docker output, and host-repository documentation audits for missing RTK
  usage guidance.
- Added the `agent-loop-workflow` starter skill so repositories adopting `agent-loop` can load the real command sequence and learning boundary for this project's governed workflow without re-reading the full README.
- Added the `workflow` namespace for governed task start/status/close orchestration, including close gates and accepted-risk files.
- Hardened workflow documentation, close-gate structure, task-id tests, and accepted-risk write error handling.

## 0.1.2 - 2026-06-23

- Bumped the `voku/agent-learning` constraint from `0.6.*@dev` to `0.7.*@dev` to
  pick up the new `retired` `ProposalStatus` / `proposal-retire` command
  (`agent-learning` 0.7.0). This repo's own code needed no other change: the
  `learn` dispatch in `Dispatcher.php` already passes every `learn <command>`
  through generically (`proposal-*` in its own help text already covers the new
  command), and `voku/agent-recall-compiler` needed no change either, since it
  never scans `proposals/retired/`.

## 0.1.1 - 2026-06-22

- Added fallback for auto-detecting `recall-root` and enhance `recall` consistency checks in `AgentLoopVerifier`.

## 0.1.0 - 2026-06-22

- README and `examples/basic-loop` now lead with `todo/cards/*.md`, the
  preferred local Markdown card directory added in `voku/agent-kanban`
  0.1.0 (`todo/jira/*.md` still works for boards that already use it).
  Bumped the `voku/agent-kanban` constraint from `0.0.*@dev` to
  `0.1.*@dev` to pick it up — this repo's own code needed no other
  change, since the card directory is entirely owned and resolved by
  `voku/agent-kanban`.
- `verify` is now a cross-package consistency check (`AgentLoopVerifier`):
  tasks, board, session/recall linkage with hash-based staleness
  detection, and the learning root, each skipping itself when its inputs
  are absent. The previous board-only check remains available as
  `board:verify`.
- Reworked the README around the package map, the exact verified
  commands, and an explicit "what agent-loop does not do" section.
- Added `tests/fixtures/basic-loop` and `SmokeLoopTest`, an end-to-end
  proof of session -> recall -> learn -> verify.
- Fixed `bin/agent-loop` missing its executable bit in git, which broke
  running it directly from a checkout (`./bin/agent-loop`); installs via
  Composer as a dependency were unaffected, since Composer force-sets
  `+x` on `vendor/bin/` proxies regardless of the source file's mode.
- Added `examples/basic-loop`, a runnable walkthrough of the full loop
  against a tiny fake task, with real captured output.
- `Dispatcher` now resolves request-time defaults instead of requiring
  the caller to already know upstream conventions, fixing three things
  the README previously only documented as gotchas:
  - `session record`/`checkpoint`/`close`/`claim`/`show` accept the task
    id you started the session with, not just the generated session id
    (e.g. `2025-01-15-abc-123`) — `agent-loop` looks up the matching
    session before delegating. The session id still works directly.
  - `recall compile --task <id>` without `--output-dir` now defaults to
    `<root>/recall/<id>` (matching what `agent-loop verify`'s
    recall-coverage check expects), instead of the dependency's own
    default of the current directory.
  - `agent-loop board` no longer triggers a `PHP Warning:
    file_get_contents(.../todo/board.md)` when that file doesn't exist
    yet, and `agent-loop board --help`/`board help` now exit 0 with
    usage on stdout instead of being treated as an unknown subcommand.

## 0.0.3 - 2026-06-20

- Bumped `voku/agent-recall-compiler` dependency to version 0.5.*

## 0.0.2 - 2026-06-20

- Added `voku/agent-session` library integration

## 0.0.1 - 2026-06-20

- init commit
