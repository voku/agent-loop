/*
 * agent-loop presentation page script. Draws each validated Mermaid source
 * with the vendored renderer and inserts only a sanitized copy of the SVG.
 *
 * Generated SVG is treated as untrusted even though its source passed the
 * server-side allowlist: only drawing elements and attributes survive, every
 * reference must stay inside the document, and styles may not load anything.
 * The page's Content-Security-Policy is a second line of defence, not the first.
 * Without JavaScript, or when drawing fails, the text outline stays the content.
 */
(function () {
  'use strict';

  var renderer = globalThis.AgentLoopMermaid;
  var ELEMENTS = {
    svg: 1, g: 1, defs: 1, marker: 1, path: 1, rect: 1, circle: 1, ellipse: 1, line: 1,
    polyline: 1, polygon: 1, text: 1, tspan: 1, title: 1, desc: 1, style: 1,
    lineargradient: 1, radialgradient: 1, stop: 1, clippath: 1, pattern: 1
  };
  var URL_ATTRIBUTES = { href: 1, 'xlink:href': 1, src: 1 };
  var UNSAFE_CSS = /@import|expression\s*\(|url\(\s*(?!['"]?#)/i;

  function sanitize(markup) {
    var parsed = new DOMParser().parseFromString(markup, 'image/svg+xml');
    var root = parsed.documentElement;
    if (!root || root.nodeName.toLowerCase() !== 'svg' || parsed.getElementsByTagName('parsererror').length > 0) {
      return null;
    }
    var all = [root].concat(Array.prototype.slice.call(root.getElementsByTagName('*')));
    for (var i = all.length - 1; i >= 0; i--) {
      var element = all[i];
      if (!ELEMENTS[element.nodeName.toLowerCase()]) {
        element.parentNode && element.parentNode.removeChild(element);
        continue;
      }
      if (element.nodeName.toLowerCase() === 'style' && UNSAFE_CSS.test(element.textContent || '')) {
        element.textContent = (element.textContent || '').replace(/@import[^;]*;?/gi, '').replace(/url\(\s*(?!['"]?#)[^)]*\)/gi, 'none');
      }
      for (var j = element.attributes.length - 1; j >= 0; j--) {
        var name = element.attributes[j].name.toLowerCase();
        var value = element.attributes[j].value;
        if (name.indexOf('on') === 0
          || (URL_ATTRIBUTES[name] && value.charAt(0) !== '#')
          || (name === 'style' && UNSAFE_CSS.test(value))
          || /^\s*javascript:/i.test(value)
          || (/url\(/i.test(value) && !/^\s*url\(\s*['"]?#[^)]*\)\s*$/i.test(value) && name !== 'style')) {
          element.removeAttribute(element.attributes[j].name);
        }
      }
    }
    return document.importNode(root, true);
  }

  var figures = document.querySelectorAll('figure[data-diagram]');
  for (var k = 0; k < figures.length; k++) {
    var figure = figures[k];
    var target = figure.querySelector('.diagram');
    var source = document.getElementById(figure.getAttribute('data-diagram'));
    if (!target || !source) {
      continue;
    }
    var started = Date.now();
    try {
      if (!renderer) {
        throw new Error('renderer missing');
      }
      var svg = sanitize(renderer.svg(source.textContent || '', {
        bg: 'var(--surface)', fg: 'var(--ink)', transparent: true, font: 'inherit'
      }));
      if (!svg) {
        throw new Error('unsafe or unreadable drawing');
      }
      target.textContent = '';
      target.appendChild(svg);
      // Shrinking a wide drawing to a phone column makes its labels unreadable:
      // scale down to 80 % at most, then let the box scroll sideways.
      var natural = parseFloat(svg.getAttribute('width') || '0');
      if (natural > 0) {
        svg.style.minWidth = Math.round(natural * 0.8) + 'px';
      }
      figure.setAttribute('data-rendered', 'yes');
      // The drawing now says what the text version says; keep that one a click away.
      var outline = figure.nextElementSibling;
      if (outline && outline.classList.contains('diagram-outline')) {
        outline.open = false;
      }
    } catch (error) {
      target.textContent = target.getAttribute('data-failed') || 'Drawing failed; read the text outline below.';
      figure.setAttribute('data-rendered', 'failed');
    }
    figure.setAttribute('data-render-ms', String(Date.now() - started));
  }
  document.documentElement.setAttribute('data-diagrams', 'done');
}());
