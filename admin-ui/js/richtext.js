/* ==========================================================================
   richtext.js — rich-text editor, powered by CKEditor 5 (self-hosted).
   Needs on the page, BEFORE this file:
     <link rel="stylesheet" href="../vendor/ckeditor/ckeditor5.css">
     <script src="../vendor/ckeditor/ckeditor5.umd.js"></script>
   Markup it expects (see add-news.html):
     <div class="cms-richtext" id="..." data-label="Main content">
       <div class="cms-richtext-area" data-placeholder="..."></div>
     </div>
   CMS.richtext.init(root, { toolbar: 'full' | 'basic' }) returns
     { area, getHtml, setHtml, isEmpty, focus }.
   `area` stays the (hidden) source element: it still receives a bubbling
   'input' event whenever the content changes, so existing form code keeps
   working. Saved HTML always goes through CMS.sanitize.clean() before it is
   stored or shown.
   HTML code: the toolbar has a "Source" button that switches the editor to
   raw HTML. What is typed there is kept by CKEditor's General HTML Support
   and then cleaned by CMS.sanitize (script, iframe, on*="" attributes etc.
   are always removed). If CKEditor cannot load, a plain editable box is used
   instead so the form never becomes unusable.
   ========================================================================== */
window.CMS = window.CMS || {};

CMS.richtext = (function () {
  var ui = CMS.ui;

  /* 'full' = news / announcements. 'basic' = no images, tables or headings
     in the toolbar (the homepage "About PSU" text). Both end with "Source",
     which lets the user type or paste HTML code. HTML typed there is kept
     as long as CMS.sanitize (and the server) allow it. */
  var TOOLBARS = {
    full: ['heading', '|', 'bold', 'italic', 'underline', 'strikethrough', '|', 'bulletedList', 'numberedList', 'blockQuote', '|', 'link', 'uploadImage', 'insertTable', '|', 'undo', 'redo', '|', 'sourceEditing'],
    basic: ['bold', 'italic', 'underline', '|', 'bulletedList', '|', 'link', '|', 'undo', 'redo', '|', 'sourceEditing']
  };

  /* General HTML Support: keep the tags, classes and styles typed in Source mode
     instead of letting CKEditor drop what its toolbar cannot make. Dangerous tags and
     every on*="" attribute are refused here too (CMS.sanitize removes them again on save). */
  var HTML_SUPPORT = {
    allow: [{ name: /^.*$/, attributes: true, classes: true, styles: true }],
    disallow: [
      { name: /^(script|style|iframe|object|embed|form|input|button|textarea|select|link|meta|svg|math|template|noscript|base)$/ },
      { name: /^.*$/, attributes: [{ key: /^on/i, value: true }] }
    ]
  };

  /* Accepts http(s) and mailto links; anything else (javascript:, data:...) is refused. */
  function normalizeUrl(value) {
    var v = String(value || '').trim();
    if (!v) return '';
    if (/^[a-z][a-z0-9+.\-]*:/i.test(v) && !/^(https?:\/\/|mailto:)/i.test(v)) return '';
    if (!/^(https?:\/\/|mailto:)/i.test(v)) v = 'https://' + v;
    if (/^https?:/i.test(v)) {
      try { var u = new URL(v); if (u.hostname.indexOf('.') === -1) return ''; } catch (e) { return ''; }
    }
    return v;
  }

  /* Image upload: reuses CMS.ui.readImage (type + size checks, resized,
     returned as a data: URL) so pictures behave as before. */
  function makeImageUploadPlugin(C) {
    return class CmsImageUpload extends C.Plugin {
      static get pluginName() { return 'CmsImageUpload'; }
      static get requires() { return [C.FileRepository]; }
      init() {
        this.editor.plugins.get(C.FileRepository).createUploadAdapter = function (loader) {
          return {
            upload: function () {
              return loader.file.then(function (file) {
                return ui.readImage(file).then(function (dataUrl) {
                  return { default: dataUrl };
                });
              }).catch(function (err) {
                ui.toast(err && err.message ? err.message : 'The image could not be added.', 'error');
                throw err;
              });
            },
            abort: function () { /* nothing to cancel: the file is read locally */ }
          };
        };
      }
    };
  }

  function init(root, options) {
    options = options || {};
    var area = root.querySelector('.cms-richtext-area');
    var items = TOOLBARS[options.toolbar] || TOOLBARS.full;
    var withImages = items.indexOf('uploadImage') !== -1;
    var editor = null;          // CKEditor instance once it is ready
    var fallback = false;       // true when CKEditor could not start
    var silent = false;         // true while we set content ourselves
    var latest = '';            // cleaned HTML held until the editor is ready

    function emit() {
      if (!silent) area.dispatchEvent(new Event('input', { bubbles: true }));
    }

    /* the source element is hidden once CKEditor starts, so send focus to the editor */
    var nativeFocus = area.focus;
    area.focus = function () {
      if (editor) editor.editing.view.focus();
      else nativeFocus.call(area);
    };

    function useFallback(error) {
      fallback = true;
      editor = null;
      if (window.console) console.error('CKEditor could not start:', error);
      area.style.display = '';
      area.setAttribute('contenteditable', 'true');
      area.setAttribute('role', 'textbox');
      area.setAttribute('aria-multiline', 'true');
      area.classList.add('is-plain');
      CMS.sanitize.render(area, latest);
      area.addEventListener('paste', function (e) {
        e.preventDefault();
        var text = (e.clipboardData || window.clipboardData).getData('text/plain');
        document.execCommand('insertText', false, text);
      });
      area.addEventListener('input', function () {
        if (!area.textContent.trim() && !area.querySelector('img,li')) area.replaceChildren();
      });
      ui.toast('The rich-text editor could not be loaded, so a basic text box is shown instead.', 'error');
    }

    var C = window.CKEDITOR;
    if (!C || !C.ClassicEditor) {
      useFallback(new Error('vendor/ckeditor/ckeditor5.umd.js is missing or did not load.'));
    } else {
      var plugins = [C.Essentials, C.Paragraph, C.Bold, C.Italic, C.Underline, C.Strikethrough, C.List, C.Link, C.AutoLink, C.PasteFromOffice,
        C.Heading, C.BlockQuote, C.Table, C.TableToolbar, C.SourceEditing, C.GeneralHtmlSupport];
      if (withImages) plugins.push(C.Image, C.ImageUpload, makeImageUploadPlugin(C));
      C.ClassicEditor.create({
        attachTo: area,
        licenseKey: 'GPL',
        plugins: plugins.filter(Boolean),
        toolbar: { items: items, shouldNotGroupWhenFull: true },
        placeholder: area.getAttribute('data-placeholder') || '',
        label: root.getAttribute('data-label') || undefined,
        link: { defaultProtocol: 'https://' },
        table: { contentToolbar: ['tableColumn', 'tableRow', 'mergeTableCells'] },
        htmlSupport: HTML_SUPPORT
      }).then(function (instance) {
        editor = instance;
        instance.model.document.on('change:data', emit);
        /* typing in "Source" mode does not change the editor data until the user switches back,
           so forward those keystrokes as the same 'input' event the form already listens to */
        root.addEventListener('input', function (e) {
          if (e.target && e.target.closest && e.target.closest('.ck-source-editing-area')) emit();
        });
        if (latest) {              // content arrived while the editor was starting
          silent = true;
          try { instance.setData(latest); } finally { silent = false; }
        }
      }, useFallback);
    }

    /* If the user is still in "Source" mode, copy the code they typed into the editor first,
       otherwise saving straight from Source mode would store the old content. */
    function syncSource() {
      if (!editor || !editor.plugins.has('SourceEditing')) return;
      var source = editor.plugins.get('SourceEditing');
      if (!source.isSourceEditingMode) return;
      silent = true;               // this is not a new edit, so no 'input' event
      try { source.updateEditorData(); } finally { silent = false; }
    }

    function getHtml() {
      if (editor) { syncSource(); return CMS.sanitize.clean(editor.getData()); }
      if (fallback) return CMS.sanitize.clean(area.innerHTML);
      return latest;
    }

    return {
      area: area,
      getHtml: getHtml,
      setHtml: function (html) {
        latest = CMS.sanitize.clean(html);
        if (editor) {
          silent = true;           // loading saved content is not an edit
          try { editor.setData(latest); } finally { silent = false; }
        } else if (fallback) {
          CMS.sanitize.render(area, latest);
        }
      },
      isEmpty: function () {
        var html = getHtml();
        return !CMS.sanitize.text(html) && !/<img\b/i.test(html);
      },
      focus: function () { area.focus(); }
    };
  }

  return { init: init, normalizeUrl: normalizeUrl };
})();
