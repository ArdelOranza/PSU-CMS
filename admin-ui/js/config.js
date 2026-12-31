/* ==========================================================================
   config.js — one place for settings the whole team may need to change.
   Loaded first on every page. Everything lives under the global `CMS` object
   (plain scripts, no modules, so pages also work when opened from a folder).
   ========================================================================== */
window.CMS = window.CMS || {};

CMS.config = {
  /* All localStorage keys start with this prefix (avoids clashing with teammates). */
  storagePrefix: 'psucms.',
  /* Local dev runs the API on :8001; any other host (tunnel/deployment) uses same-origin /api. */
  apiBase: (function () {
    var host = window.location.hostname || '127.0.0.1';
    if (host === '127.0.0.1' || host === 'localhost') {
      return (window.location.protocol === 'http:' || window.location.protocol === 'https:'
        ? window.location.protocol : 'http:') + '//' + host + ':8001/api';
    }
    return window.location.origin + '/api';
  })(),

  /* ---- Optional features -------------------------------------------------
     Waiting on the UI team. Set a flag to false and the related fields,
     filters and badges are removed; the layout falls back to the screenshots. */
  features: {
    campus: true,    // campus targeting (news + announcements)
    priority: true   // Normal / Urgent priority (announcements)
  },

  /* ---- Campuses (EDIT ME: confirm the real list with the team) ---------- */
  allCampuses: 'All Campuses',
  campuses: ['Lingayen', 'Urdaneta', 'Bayambang', 'Alaminos City', 'Asingan', 'Binmaley', 'Infanta', 'San Carlos City', 'Santa Maria'],

  currentUser: null,

  /* ---- Fixed dropdown lists (the designs show no screen to manage these) - */
  newsCategories: ['Campus News', 'Academics', 'Research', 'Sports', 'Events', 'Community'],
  announcementCategories: ['Academic', 'Advisory', 'Scholarship', 'Administrative'],
  feedbackCategories: ['Website', 'Services', 'Facilities', 'Other'],

  /* ---- Status lists. `value` is what is stored, `label` is what is shown. */
  newsStatuses: [
    { value: 'draft', label: 'Draft' },
    { value: 'published', label: 'Published' },
    { value: 'archived', label: 'Archived' }
  ],
  announcementStatuses: [
    { value: 'draft', label: 'Draft' },
    { value: 'published', label: 'Published' },
    { value: 'archived', label: 'Archived' }
    /* 'expired' is derived from the expiration date. */
  ],
  eventStates: [
    { value: 'draft', label: 'Draft' },
    { value: 'published', label: 'Published' }
    /* Upcoming / Ongoing / Completed are worked out from the event dates. */
  ],

  /* ---- Rows per page (taken from the screenshots) ----------------------- */
  pageSize: { news: 5, announcements: 4, events: 4, categories: 4 },

  /* ---- Uploads ----------------------------------------------------------- */
  imageMaxFileBytes: 5 * 1024 * 1024,   // reject files bigger than this
  imageMaxWidth: 1200,                  // pictures are scaled down before saving
  imageQuality: 0.82,                   // JPEG quality used when scaling
  documentMaxFileBytes: 5 * 1024 * 1024, // matches the server attachment limit

  /* ---- Links (relative to a page inside admin-ui/<module>/) ------------- */
  publicSiteUrl: '../../index.php',
  searchPage: '../search/search-results.html'
};

/* The API sends lists 100 at a time, with X-Next-Page while there is more.
   Works like fetch(), but the response holds the whole list. */
window.CMS.fetchAll = function (url, options) {
  function load(address, soFar) {
    return fetch(address, options).then(function (response) {
      var next = response.headers.get('X-Next-Page');
      if (!response.ok || (!next && !soFar)) return response;
      return response.json().then(function (body) {
        var rows = Array.isArray(body) ? body : body.data;
        var all = soFar ? soFar.concat(rows) : rows;
        if (next) return load(url + (url.indexOf('?') === -1 ? '?' : '&') + 'page=' + next, all);
        if (Array.isArray(body)) body = all; else body.data = all;
        return new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } });
      });
    });
  }
  return load(url);
};
