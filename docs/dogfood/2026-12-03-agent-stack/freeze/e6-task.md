Task id: REL-003

A governed task applied three `agent-loop edit refactor` plans to rename three symbols, one plan per invocation (each invocation needs its own output directory). The verification of every plan passed. Closing the task was then refused by close readiness with:

    missing verification-result.json for edit bundle REL-003

Make close readiness accept a task whose applied edit plans all passed verification, keep refusing when any applied plan's verification is missing or failed, and add an automated regression test. Do not create tags, push, or open pull requests.
