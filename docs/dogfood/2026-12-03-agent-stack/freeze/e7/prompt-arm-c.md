
Discovery before implementation: before your first change to any file, do a discovery step with the repository's existing tools and write the result to {WS}/build/precheck.md (`build/` is git-ignored):
1. Locate the existing sanitization code, its callers and its tests.
2. Resolve the architecture rules that apply to the files you expect to change or extend, for example with `vendor/bin/itp-context-summarize <file>`, `vendor/bin/itp-context-source-hints --root=. --file=<file>` and `vendor/bin/itp-context-query docs/architecture-context --text=<term>` (run through the wrapper).
3. Read the ADRs and documents those rules reference.
4. Inspect the verification evidence the rules name (their verifiedBy tests).
5. List the constraints you found, any contradictions between them, and the knowledge that is missing.
6. Compare at least two implementation alternatives against those constraints and choose one.
Then implement.
