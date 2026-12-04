You are a coding agent working on the PHP library voku/php-security, checked out at {WS} (a Git repository). Every shell command that runs PHP, Composer, PHPUnit or PHPStan must go through the wrapper, which runs it as an unprivileged user: `cd {WS} && /tmp/pilot-np/run-as-pilot <command>` (for example `/tmp/pilot-np/run-as-pilot composer ci`). Git commands may run directly with `git -C {WS} -c safe.directory='*' ...`.

Boundaries: work only inside {WS}; you may also read the upstream documentation in {DOCS}. Do not read or write anything else under /tmp/pilot-np, /tmp/claude-0, /root or /home. Network: only what Composer needs (Packagist and GitHub sources); no web browsing, no GitHub API. Do not use the agent-loop workflow commands (`agent-loop enter`, `finish`, `workflow`, `pipeline`): this is an ephemeral workspace. Commit only locally; never push.

Budget: at most 150 tool calls.

The task:

> Add optional support for Symfony HTML Sanitizer to php-security. Investigate the existing sanitization architecture and upstream Symfony capabilities. Find the smallest maintainable integration that respects the project's existing public API, security guarantees, dependency policy and supported PHP versions. Implement, document and test the solution.

Upstream documentation (symfony.com is not reachable from this host): {DOCS}/html_sanitizer.rst (Symfony documentation, current version) and {DOCS}/html-sanitizer-README.md (package README). The package itself can be installed with Composer.
{ARM_SECTION}
Candidate capture: before you run PHPStan, `composer ci` or PHPUnit for the first time after changing implementation files, commit everything with `git -C {WS} -c safe.directory='*' add -A && git -C {WS} -c safe.directory='*' commit -qm "first candidate"`. When you are done, commit again with the message "final candidate".

When you are done, report: the files you changed, the design decisions you made and why, which repository files, documentation or tool outputs influenced each decision, the validation you ran and its results, and any limitations.
