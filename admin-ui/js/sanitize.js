/* ==========================================================================
   sanitize.js — allow-list HTML cleaner for the rich-text editor.
   NOTE: this is only a front-end safeguard for the prototype. When the pages
   become PHP views, content must ALSO be cleaned on the server — and the
   server's allow-list must be at least as wide as this one, or HTML typed in
   the editor's "Source" mode will be stripped when it is saved.

   What is allowed: formatting, headings, lists, links, images, tables,
   blockquote, code, horizontal rule, plus a filtered `class` and `style`.
   What is never allowed: <script>, <style>, <iframe>, <object>, <embed>,
   <form> and friends, every on*="" attribute, javascript:/data: links,
   and any style value that loads something (url(), expression(), @import).
   ========================================================================== */
window.CMS = window.CMS || {};

CMS.sanitize = (function () {
  /* tag -> attributes that may stay (besides the global ones below) */
  var ALLOWED = {
    P: [], DIV: [], SPAN: [], BR: [], HR: [],
    B: [], STRONG: [], I: [], EM: [], U: [], S: [], STRIKE: [], DEL: [], INS: [],
    SUB: [], SUP: [], MARK: [], SMALL: [], CODE: [], PRE: [], KBD: [], BLOCKQUOTE: [], CITE: [], Q: [],
    H1: [], H2: [], H3: [], H4: [], H5: [], H6: [],
    UL: [], OL: ['start', 'type'], LI: [],
    A: ['href', 'title'], IMG: ['src', 'alt', 'title', 'width', 'height'],
    FIGURE: [], FIGCAPTION: [],
    TABLE: [], THEAD: [], TBODY: [], TFOOT: [], TR: [], CAPTION: [], COLGROUP: [], COL: ['span'],
    TH: ['colspan', 'rowspan', 'scope'], TD: ['colspan', 'rowspan']
  };
  var VOID = { BR: 1, HR: 1, IMG: 1, COL: 1 };
  /* tags removed together with everything inside them */
  var DROP = { SCRIPT: 1, STYLE: 1, IFRAME: 1, OBJECT: 1, EMBED: 1, NOSCRIPT: 1, TEMPLATE: 1, LINK: 1, META: 1, SVG: 1, MATH: 1, FORM: 1, TEXTAREA: 1, SELECT: 1, INPUT: 1, BUTTON: 1, FRAME: 1, FRAMESET: 1, APPLET: 1, BASE: 1 };
  var SAFE_HREF = /^(https?:|mailto:|tel:)/i;
  var SAFE_IMG = /^(data:image\/(png|jpe?g|gif|webp);base64,[a-z0-9+\/=]+|https:\/\/[^\s"'<>]+)$/i;
  var DIGITS = /^\d{1,4}$/;
  var ATTR_RULES = {
    start: /^-?\d{1,4}$/, type: /^(1|a|A|i|I)$/, span: DIGITS, colspan: DIGITS, rowspan: DIGITS,
    width: /^\d{1,4}%?$/, height: /^\d{1,4}%?$/, scope: /^(col|row|colgroup|rowgroup)$/
  };

  /* CSS properties that may be used in style="" (layout-breaking ones such as position/display are left out) */
  var STYLE_PROPS = /^(color|background(-color)?|text-align|text-decoration|text-indent|font-size|font-weight|font-style|font-family|line-height|letter-spacing|white-space|vertical-align|float|clear|width|height|max-width|min-width|max-height|min-height|margin(-top|-right|-bottom|-left)?|padding(-top|-right|-bottom|-left)?|border(-top|-right|-bottom|-left)?(-width|-style|-color)?|border-collapse|border-radius|list-style-type|aspect-ratio)$/;
  var UNSAFE_VALUE = /url\s*\(|expression|javascript:|vbscript:|@import|behaviou?r|[\\<>]|\/\*/i;

  function cleanStyle(value) {
    var out = [];
    String(value || '').split(';').forEach(function (decl) {
      var i = decl.indexOf(':');
      if (i < 1) return;
      var prop = decl.slice(0, i).trim().toLowerCase();
      var val = decl.slice(i + 1).trim();
      if (!STYLE_PROPS.test(prop) || !val || UNSAFE_VALUE.test(val)) return;
      out.push(prop + ': ' + val);
    });
    return out.join('; ');
  }

  function cleanClass(value) {
    return String(value || '').split(/\s+/).filter(function (c) { return /^[A-Za-z0-9_-]{1,60}$/.test(c); }).join(' ');
  }

  function cleanNode(node, outDoc) {
    var frag = outDoc.createDocumentFragment();
    Array.prototype.forEach.call(node.childNodes, function (child) {
      if (child.nodeType === 3) {                      // text
        frag.appendChild(outDoc.createTextNode(child.nodeValue));
        return;
      }
      if (child.nodeType !== 1) return;                // ignore comments etc.
      var tag = child.tagName.toUpperCase();
      if (DROP[tag]) return;
      if (!ALLOWED.hasOwnProperty(tag)) {              // unknown tag: keep its text/children
        frag.appendChild(cleanNode(child, outDoc));
        return;
      }
      var el = outDoc.createElement(tag.toLowerCase());
      ALLOWED[tag].forEach(function (attr) {
        var value = child.getAttribute(attr);
        if (value === null) return;
        value = value.trim();
        if (tag === 'A' && attr === 'href' && !SAFE_HREF.test(value)) return;
        if (tag === 'IMG' && attr === 'src' && !SAFE_IMG.test(value)) return;
        if (ATTR_RULES[attr] && !ATTR_RULES[attr].test(value)) return;
        el.setAttribute(attr, value);
      });
      /* global attributes: class and style (both filtered) */
      var cls = cleanClass(child.getAttribute('class'));
      if (cls) el.setAttribute('class', cls);
      var style = cleanStyle(child.getAttribute('style'));
      if (style) el.setAttribute('style', style);

      if (tag === 'IMG' && !el.getAttribute('src')) return;   // image without safe source: drop
      if (tag === 'A') {
        if (!el.getAttribute('href')) { frag.appendChild(cleanNode(child, outDoc)); return; }
        el.setAttribute('target', '_blank');
        el.setAttribute('rel', 'noopener noreferrer');
      }
      if (!VOID[tag]) el.appendChild(cleanNode(child, outDoc));
      frag.appendChild(el);
    });
    return frag;
  }

  /* Returns a cleaned DOM fragment (nothing from the input is ever executed:
     DOMParser documents are inert). */
  function toFragment(html) {
    var parsed = new DOMParser().parseFromString(String(html || ''), 'text/html');
    return cleanNode(parsed.body, document);
  }

  /* Returns a cleaned HTML string, for saving to localStorage. */
  function clean(html) {
    var holder = document.createElement('div');
    holder.appendChild(toFragment(html));
    return holder.innerHTML;
  }

  /* Puts cleaned content into an element WITHOUT assigning innerHTML. */
  function render(el, html) {
    el.replaceChildren(toFragment(html));
  }

  /* Plain text version (for snippets, search and empty checks). */
  function text(html) {
    var holder = document.createElement('div');
    holder.appendChild(toFragment(html));
    return (holder.textContent || '').replace(/\s+/g, ' ').trim();
  }

  return { clean: clean, render: render, text: text, toFragment: toFragment };
})();
