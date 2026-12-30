# client-ui: Contact, 404 and shared header/footer (Member 5)

Static HTML / CSS / vanilla JS. No frameworks, no CDN, no inline scripts or styles, so it
works under the CSP in `bootstrap.php` (`script-src 'self'; style-src 'self'`).

## Run it
From the repo root: `php -S 127.0.0.1:8000 admin-ui/router.php`, then open
- `http://127.0.0.1:8000/client-ui/contact/contact.html`
- `http://127.0.0.1:8000/client-ui/utility/404.html`

(Any static server works. Opening the files directly with `file://` will not load the shared header/footer.)

## Folder map
| Path | Purpose |
|---|---|
| `includes/header.html`, `footer.html` | Shared components: edit navigation and footer links here only |
| `includes/header.php`, `footer.php` | PHP wrappers (same markup, fix up the `@/` links) |
| `css/variables.css` | PSU colour, type and spacing tokens, `@font-face` |
| `css/global.css`, `header.css`, `footer.css` | Shared styles (other modules may reuse these) |
| `css/contact.css`, `utility.css` | Page styles |
| `js/includes.js` | Loads header/footer into `<div data-include="header|footer">` |
| `js/header.js` | Active link, dropdowns, mobile menu, search panel |
| `js/contact.js`, `utility.js` | Page logic |
| `faculty/`, `css/people.css`, `js/faculty-directory.js`, `js/faculty-profile.js` | Faculty & Staff directory and profile pages wired to `/api/public/faculty` |
| `resources/`, `css/resources.css`, `js/documents.js`, `js/staff-login.js` | Document library and staff login wired to `/api/public/documents`, `/api/staff/documents/{id}`, and `/api/auth/login` |

The Faculty & Staff and Documents links in `includes/header.html` and `includes/footer.html` point directly to `client-ui/faculty/directory.html` and `client-ui/resources/documents.html`, backed by the plain-PHP API in `api/`.

## Backend connection
News, Announcements and Events (`client-ui/news|announcements|events`) load published content from `GET /api/public/{news,announcements,events,options}` (implemented in `api/public-site.php`). `js/public-data.js` fetches once, then page scripts run via `PSU.ready.then(init)`. Start the API first from the repo root with `php -S 127.0.0.1:8001 api/index.php`, then start the site with `php -S 127.0.0.1:8000 admin-ui/router.php` at the repo root. Lists are capped at 100 records per type by the admin queries they reuse. Some prototype pages still use static sample data.

## Using the shared header on any page (teammates)
```html
<link rel="stylesheet" href="PATH/client-ui/css/variables.css">
<link rel="stylesheet" href="PATH/client-ui/css/global.css">
<link rel="stylesheet" href="PATH/client-ui/css/header.css">
<link rel="stylesheet" href="PATH/client-ui/css/footer.css">
<script src="PATH/client-ui/js/header.js" defer></script>
<script src="PATH/client-ui/js/includes.js" defer></script>   <!-- after header.js -->

<body data-root="../../" data-nav="news">   <!-- data-root: path from this page to the repo root -->
  <div data-include="header"></div>
  <main id="main"> ... </main>
  <div data-include="footer"></div>
```
`data-nav` values: `home`, `news`, `events`, `academics`, `faculty`, `resources`, `contact`.

**Active state in the dropdown.** `header.js` also highlights the matching item inside the open dropdown, and keeps it
in step with the navbar (the parent button is active too). It picks the item automatically: the dropdown link that
points at the current page, or the only dropdown link in the page's folder (so `news-details.php` highlights News).
Only when several dropdown links share a folder, as on the Academics detail pages, add the item's id:
`<body data-nav="academics" data-nav-item="colleges">`. The navbar button then shows that page's name (on Announcements
it reads "Announcements", with the section "News" kept as its tooltip and screen-reader label). To keep the section name
instead, set `SHOW_CURRENT_ITEM_IN_NAVBAR = false` at the top of that block in `js/header.js`. Ids are the `data-nav-item` values in `includes/header.html`
(`news`, `announcements`, `colleges`, `departments`, `programs`, `documents`, `media`).
In both components every internal link starts with `@/` (= repository root).

## PHP integration
```php
<?php $root = ''; include 'client-ui/includes/header.php'; ?>
<main id="main"> ... </main>
<?php include 'client-ui/includes/footer.php'; ?>
```
`$root` is the path from the current page to the repo root (`''` at root, `'../'` one folder deep).
Keep `<body data-nav="...">` and load `header.js` on the page. Do not use `data-include` in PHP pages.
The existing `site_header()` / `site_footer()` in `bootstrap.php` were left untouched.

## Known limits / TODO
- **Font:** Atkinson Hyperlegible Next is not in the repo. Add the `.woff2` to `assets/fonts/` and uncomment the `url()` in `css/variables.css`. Until then the fallback stack is used.
- **Contact form** posts to the plain-PHP API (`POST /api/contact-submissions`, throttled 5 per 15 min per IP) and loads campuses from `GET /api/contact/options`. Needs the API running on port 8001.
- **"I'm not a robot" is a labelled demo checkbox, not a CAPTCHA.** Replace it with a server-verified service before production.
- Success copy deliberately does not say a confirmation email was sent (the PDF wording does). Restore that wording once mail is connected.
- Search controls submit to the existing `index.php?q=`; campus footer links also run that search because no campus pages exist. Social icons link to `#` until official URLs are provided.
- Contact nav link points to `client-ui/contact/contact.html`; change it in `includes/header.html` if the CMS contact page moves.
- Serving `404.html` via Apache `ErrorDocument` needs root-absolute asset paths (the page uses relative paths).

---

## Academics (Member 3)

Six public pages in `client-ui/academics/`, built on the shared header, footer and styles above.

| Page | File | Opens with |
| --- | --- | --- |
| Colleges | `academics/colleges.html` | |
| College Details | `academics/college-details.html` | `?id=computing` |
| Departments | `academics/departments.html` | |
| Department Details | `academics/department-details.html` | `?id=information-technology` |
| Academic Programs | `academics/academic-programs.html` | |
| Academic Program Details | `academics/program-details.html` | `?id=bs-information-technology` |

**Files**

| File | Purpose |
| --- | --- |
| `css/academics.css` | All Academics styles. Every class starts with `ac-`. Uses the shared tokens in `variables.css`. |
| `js/academics-data.js` | The single data source (`window.PSUAcademics`): colleges, departments, programs, faculty, news. Swap this file for a PHP/JSON call later; the page scripts do not change. |
| `js/academics-common.js` | Shared helpers: safe DOM building, pager, search/filter controller that keeps its state in the URL. |
| `js/colleges.js`, `departments.js`, `programs.js` | The three directory pages (search, filters, pagination). |
| `js/academic-details.js` | Renders the three detail pages from `?id=`. |
| `assets/images/colleges/` | Put official college emblems here (see below). |
| `assets/documents/curriculum/` | Put official curriculum PDFs here (see below). |

**Shared files changed (Member 5, please review):** `includes/header.html` and `includes/footer.html`. Only the links for
Colleges, Departments and Academic Programs now point to the Academics pages instead of `index.php?type=...`.
`header.php` / `footer.php` read those files, so they need no change.

**How the data connects:** College → Departments → Programs by ID (`department.collegeId`, `program.collegeId` + `departmentId`).
Faculty belong to departments (`departmentIds`), news belongs to a department. Card counts ("8 programs · 5 departments")
are calculated from these records, never typed in. Open the browser console and run `PSUAcademics.validate()`; an empty
array means every relationship is valid.

**Sample data.** Values from the UX screens are used as they are. Records marked `sample: true` ("Sample Department 1 (CAS)",
"Sample Program 3 (ENG)", ...) are placeholders added so the counts and page numbers in the screens are produced by data.
Vision, mission and descriptions are the design's placeholder text. None of it is official PSU information.

**Search, filters, pagination.** Filters combine (AND). Changing a filter returns to page 1. The state lives in the URL
(`?q=...&campus=...&page=2`), so refresh, Back and shared links keep the same view.

**To add a real college emblem:** copy the image to `assets/images/colleges/` (e.g. `computing.png`), then set
`logo: 'assets/images/colleges/computing.png'` for that college in `js/academics-data.js`. Until then an initials badge is shown.

**To add a real curriculum PDF:** copy the file to `assets/documents/curriculum/`, then set
`curriculumFile: 'assets/documents/curriculum/bs-information-technology.pdf'` for that program. Until then the Download button
opens `placeholder-curriculum.pdf` and says it is a placeholder.

**Open with a local server** (the header/footer are loaded with `fetch`): `php -S 127.0.0.1:8000 admin-ui/router.php` from the repo root, then
`http://127.0.0.1:8000/client-ui/academics/colleges.html`.

**Not included:** a programs list inside Department Details (it is not in the UX screen), real login/admin editing of this data
(the admin screens use their own sample data and are not connected yet), and the brand font files (see "Known limits / TODO" above; the Academics pages use the shared font stack automatically once it is added).

---

## Images in News and Announcements

News pictures are always shown whole, at their own aspect ratio, never cropped (`object-fit: contain`, not `cover`):
the list cards (`news.css`), the detail-page cover (`.detail-cover` in `page.css`, also used by Events) and the
Featured news block on the home page (`home-screen.css`). A tinted box shows around pictures that do not match the
box's shape. Announcements have no cover picture; pictures inside announcement or news text keep their own
proportions. Use `contain` for any new news or announcement picture; `cover` is only for decorative backgrounds and
profile photos.
