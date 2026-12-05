'use strict';
// Optional terminal renderer bridge for agent-loop. Usage (agent-loop runs it):
//   node --permission --allow-fs-read=<this dir> render-ascii.cjs
// stdin: one already-validated Mermaid source (agent-loop's allowlist rejects
// anything else before this process starts). stdout: the Unicode diagram.
// The process reads nothing but stdin and the bundle next to this file; the
// caller enforces the time and output limits and falls back to its own text
// outline on any failure.
const path = require('node:path');
const fs = require('node:fs');

require(path.join(__dirname, 'mermaid-renderer.js'));
const source = fs.readFileSync(0, 'utf8');
if (source.length > 4096) {
  process.stderr.write('source too large\n');
  process.exit(2);
}
process.stdout.write(globalThis.AgentLoopMermaid.ascii(source, { colorMode: 'none' }));
