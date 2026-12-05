// Entry for the vendored renderer. It exposes exactly two pure functions and
// no DOM access: callers (the HTML page script or the Node ASCII bridge) own
// validation, sanitizing and bounds.
import { renderMermaidASCII, renderMermaidSVG } from 'beautiful-mermaid';

const FONT_IMPORT = /@import\s+url\([^)]*\)\s*;?/g;

globalThis.AgentLoopMermaid = Object.freeze({
  svg(source, options) {
    // The upstream SVG asks the network for web fonts; a local page must not.
    return renderMermaidSVG(source, options).replace(FONT_IMPORT, '');
  },
  ascii(source, options) {
    return renderMermaidASCII(source, options);
  },
});
