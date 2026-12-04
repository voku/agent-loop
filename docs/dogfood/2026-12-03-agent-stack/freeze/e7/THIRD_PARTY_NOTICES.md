# Third-party material in this E7 freeze

The files below are third-party material. The E7 experiment used them as inputs (see [`e7.md`](e7.md) and [`e7.sha256`](e7.sha256)), and they are kept as frozen evidence. Their bytes are **unmodified**; this notice was added afterwards and changes none of the hashed files.

They are **not** covered by agent-loop's own MIT licence (`LICENSE` at the repository root). Each keeps its upstream licence, listed here.

## Symfony documentation: `html_sanitizer.rst`

- **Work:** "HTML Sanitizer", Symfony documentation (`html_sanitizer.rst` in the `symfony/symfony-docs` repository).
- **Authors:** Symfony documentation contributors. See <https://symfony.com/contributors>.
- **Licence:** Creative Commons Attribution-ShareAlike 3.0 Unported (CC BY-SA 3.0), <https://creativecommons.org/licenses/by-sa/3.0/>, as stated in the Symfony documentation's own licence notice: <https://symfony.com/doc/current/contributing/code/license.html#documentation-license>.
- **Changes:** none. The copies are byte-identical to the fetched upstream file.
- **ShareAlike:** these files stay under CC BY-SA 3.0 here. No agent-loop text is mixed into them.

| File | Upstream branch | SHA-256 | Git blob |
|---|---|---|---|
| `upstream/html_sanitizer-7.4.rst` | `7.4` | `98a94e1a97a5fae81f593be4037272fde9f66a0d0e0a73c96ff80b1036e76058` | `6d4ab96573b383b86391243e068fc0d69f2383db` |
| `upstream/html_sanitizer-8.0.rst` | `8.0` | `bd8b9c8462acb21a31a942fee3823abb3ecd1939af0b9d51c62d52b10471015b` | `2c4d101124467d6ada57e9929f3a3e51fa89b56e` |
| `upstream/html_sanitizer-8.1.rst` | `8.1` | `a7c37815506b43a51e7469e4324038fe65c4caea81683f959403ecdbf62f8a2a` | `305a760ebb85928772f2306c69a029a352698bc7` |
| `upstream/html_sanitizer-8.2.rst` | `8.2` | `a7c37815506b43a51e7469e4324038fe65c4caea81683f959403ecdbf62f8a2a` | `305a760ebb85928772f2306c69a029a352698bc7` |
| `upstream/html_sanitizer-8.3.rst` | `8.3` | `a7c37815506b43a51e7469e4324038fe65c4caea81683f959403ecdbf62f8a2a` | `305a760ebb85928772f2306c69a029a352698bc7` |
| `docs-snapshot/html_sanitizer.rst` (what the arms saw) | `8.2` ("current" on 2026-12-03) | `a7c37815506b43a51e7469e4324038fe65c4caea81683f959403ecdbf62f8a2a` | `305a760ebb85928772f2306c69a029a352698bc7` |

The 8.1, 8.2 and 8.3 files are identical.

**Upstream commit:** not recorded at freeze time (2026-12-03). The Git blob id above names the exact file content. To find the commit, run `git log --find-object=<blob>` in a `symfony/symfony-docs` checkout.

## Symfony component README: `html-sanitizer-README.md`

The component's own licence covers this file separately. It is **not** part of the documentation licence above.

- **Work:** `README.md` of the `symfony/html-sanitizer` component, version `v7.4.25` (source reference `5335f0740415cac9a0d4c2bd1ae81c83b18ee4a2`).
- **Copyright:** (c) 2021-present Fabien Potencier.
- **Licence:** MIT. Checked against the package's `LICENSE` file and the `license` field of its `composer.json`, in a workspace where E7 installed `v7.4.25`.
- **Changes:** none. Its SHA-256 equals that of the `README.md` shipped in the installed `v7.4.25` package.

| File | SHA-256 | Git blob |
|---|---|---|
| `upstream/html-sanitizer-README-7.4.md` | `02f9fff641d7186594edadeebafce0a571cd6c89820fede188a58340553b48dc` | `f528da047d62e7839c71d975aee63c069ba0cd0c` |
| `docs-snapshot/html-sanitizer-README.md` (what the arms saw) | `02f9fff641d7186594edadeebafce0a571cd6c89820fede188a58340553b48dc` | `f528da047d62e7839c71d975aee63c069ba0cd0c` |

MIT licence text of `symfony/html-sanitizer`:

```
Copyright (c) 2021-present Fabien Potencier

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is furnished
to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN
THE SOFTWARE.
```

## Package metadata: `baseline-composer.lock`

`baseline-composer.lock` is the unmodified Composer lock file of the E7 baseline workspace. It holds public package metadata, including author names and e-mail addresses, exactly as Packagist publishes it. No package code is included.
