/* academics-details.js — live renderer for the three Academic detail pages:
     college-details.html?id=...   (or ?slug=...)
     department-details.html?id=... (or ?slug=...)
     program-details.html?id=...    (or ?slug=...)
   <body data-page="college|department|program"> selects the renderer. */
(function () {
  'use strict';
  var D = window.PSUAcademics, U = window.PSUAcademicsUI, el = U.el;
  var page = document.body.getAttribute('data-page');
  var hero = document.getElementById('detailHero');
  var body = document.getElementById('detailBody');
  if (!hero || !body) return;

  var HOME = '../../index.php';
  var SITE = ' | Pangasinan State University';

  /* ------------------------------------------------------------ shared bits */
  function note(text) { return el('p', { class: 'ac-note', text: text }); }
  function paragraphs(raw) {
    var list = U.plainParagraphs(raw);
    if (!list.length) return null;
    return el('div', { class: 'ac-prose' }, list.map(function (t) { return el('p', { text: t }); }));
  }
  function bullets(list) { return el('ul', { class: 'ac-bullets' }, list.map(function (t) { return el('li', { text: t }); })); }
  function panel(children, cls) { return el('div', { class: 'ac-panel' + (cls ? ' ' + cls : '') }, children); }
  function infoList(rows) {
    return el('dl', { class: 'ac-info' }, rows.reduce(function (acc, r) {
      if (!r) return acc;
      acc.push(el('dt', { text: r[0] }));
      acc.push(el('dd', {}, [
        r[1] ? r[1] : el('span', { class: 'ac-muted', text: 'Not yet provided' })
      ]));
      return acc;
    }, []));
  }
  function mail(address) {
    var safe = U.safeEmail(address);
    return safe ? el('a', { href: 'mailto:' + safe, text: safe }) : null;
  }
  function statusLabel(status) {
    var s = String(status || '').toLowerCase();
    if (s === 'active') return 'Active';
    if (s === 'inactive') return 'Inactive';
    return '';
  }
  function setHero(nodes) {
    var inner = hero.querySelector('.container');
    U.clear(inner);
    nodes.forEach(function (n) { if (n) inner.appendChild(n); });
  }
  function layout(main, aside) {
    U.clear(body);
    body.appendChild(el('div', { class: 'ac-detail__main' }, main));
    body.appendChild(el('aside', { class: 'ac-detail__aside' }, aside));
  }
  function showLoading(listLabel, listHref) {
    setHero([
      U.breadcrumb([{ label: 'Home', href: HOME }, { label: 'Academics' }, { label: listLabel, href: listHref }, { label: 'Loading…' }]),
      el('h1', { class: 'page-title', text: 'Loading…' }),
      el('p', { class: 'page-lead', text: 'Fetching the latest record from the university CMS.' })
    ]);
    U.clear(body);
  }
  function showError(what, listLabel, listHref, message) {
    document.title = 'Unable to load ' + what.toLowerCase() + SITE;
    setHero([
      U.breadcrumb([{ label: 'Home', href: HOME }, { label: 'Academics' }, { label: listLabel, href: listHref }, { label: 'Unavailable' }]),
      el('h1', { class: 'page-title', text: 'Unable to load ' + what.toLowerCase() }),
      el('p', { class: 'page-lead', text: message })
    ]);
    U.clear(body);
    body.appendChild(el('div', { class: 'ac-empty ac-empty--wide' }, [
      el('p', { class: 'ac-empty__title', text: 'Please try again later' }),
      el('p', { class: 'ac-empty__text', text: message }),
      el('a', { class: 'btn btn--primary', href: listHref, text: 'Back to ' + listLabel })
    ]));
  }
  function notFound(what, listLabel, listHref) {
    document.title = what + ' not found' + SITE;
    setHero([
      U.breadcrumb([{ label: 'Home', href: HOME }, { label: 'Academics' }, { label: listLabel, href: listHref }, { label: 'Not found' }]),
      el('h1', { class: 'page-title', text: what + ' not found' }),
      el('p', { class: 'page-lead', text: 'The record you are looking for does not exist or has been removed.' })
    ]);
    U.clear(body);
    body.appendChild(el('div', { class: 'ac-empty ac-empty--wide' }, [
      el('p', { class: 'ac-empty__title', text: 'Nothing to show here' }),
      el('p', { class: 'ac-empty__text', text: 'Check the link or browse the directory to find an active record.' }),
      el('a', { class: 'btn btn--primary', href: listHref, text: 'Back to ' + listLabel })
    ]));
  }
  function requestedKey() {
    return U.param('id') || U.param('slug');
  }

  /* ---------------------------------------------------------------- College */
  function renderCollege() {
    var key = requestedKey();
    showLoading('Colleges', 'colleges.html');
    if (!key) return notFound('College', 'Colleges', 'colleges.html');

    D.fetchDetail('college', key).then(function (c) {
      var err = D.error('colleges');
      if (err) return showError('College', 'Colleges', 'colleges.html', D.formatApiError('colleges', err));
      if (!c) return notFound('College', 'Colleges', 'colleges.html');

      document.title = c.name + SITE;

      var metaParts = [];
      if (c.code) metaParts.push('Code: ' + c.code);
      if (c.campuses && c.campuses.length) metaParts.push('Offered at: ' + c.campuses.join(', '));

      setHero([
        el('div', { class: 'ac-hero__row' }, [
          U.collegeLogo(c, 'lg'),
          el('div', {}, [
            U.breadcrumb([{ label: 'Home', href: HOME }, { label: 'Academics' }, { label: 'Colleges', href: 'colleges.html' }, { label: c.name }]),
            el('h1', { class: 'page-title page-title--detail', text: c.name }),
            metaParts.length ? el('p', { class: 'ac-hero__meta', text: metaParts.join(' · ') }) : null
          ])
        ])
      ]);

      var depts = !D.error('departments') ? D.departmentsOfCollege(c.id) : (c.rawDepartments || []);
      var progs = !D.error('programs') ? D.programsOfCollege(c.id) : (c.rawPrograms || []);
      var descNode = paragraphs(c.description);
      var main = [];

      if (c.vision || c.mission) {
        var vm = [];
        if (c.vision) {
          vm.push(panel([
            el('h2', { class: 'ac-panel__title ac-panel__title--accent', text: 'Vision' }),
            el('p', { class: 'ac-panel__text', text: c.vision })
          ]));
        }
        if (c.mission) {
          vm.push(panel([
            el('h2', { class: 'ac-panel__title ac-panel__title--accent', text: 'Mission' }),
            el('p', { class: 'ac-panel__text', text: c.mission })
          ]));
        }
        main.push(el('div', { class: vm.length === 2 ? 'ac-twocol' : '' }, vm));
      }

      if (descNode) {
        main.push(el('section', { class: main.length ? 'ac-section' : 'ac-section ac-section--first', 'aria-labelledby': 'aboutCollegeHeading' }, [
          el('h2', { class: 'ac-h2', id: 'aboutCollegeHeading', text: 'About the College' }),
          descNode
        ]));
      } else if (!main.length) {
        main.push(el('section', { class: 'ac-section ac-section--first', 'aria-labelledby': 'aboutCollegeHeading' }, [
          el('h2', { class: 'ac-h2', id: 'aboutCollegeHeading', text: 'About the College' }),
          note('No college overview has been provided yet.')
        ]));
      }

      main.push(el('section', { class: 'ac-section', 'aria-labelledby': 'deptHeading' }, [
        el('h2', { class: 'ac-h2', id: 'deptHeading', text: 'Departments' }),
        D.error('departments') && !depts.length
          ? note('Departments could not be loaded right now.')
          : (depts.length ? el('ul', { class: 'ac-linklist' }, depts.map(function (d) {
              return el('li', {}, [
                el('a', { class: 'ac-linklist__item', href: 'department-details.html?id=' + encodeURIComponent(d.id) }, [
                  el('span', { class: 'ac-linklist__name', text: d.name }),
                  U.icon('arrow-right')
                ])
              ]);
            })) : note('No departments are listed for this college yet.'))
      ]));

      main.push(el('section', { class: 'ac-section', 'aria-labelledby': 'progHeading' }, [
        el('h2', { class: 'ac-h2', id: 'progHeading', text: 'Academic Programs' }),
        D.error('programs') && !progs.length
          ? note('Academic programs could not be loaded right now.')
          : (progs.length ? el('ul', { class: 'ac-linklist' }, progs.map(function (p) {
              return el('li', {}, [
                el('a', { class: 'ac-linklist__item', href: 'program-details.html?id=' + encodeURIComponent(p.id) }, [
                  el('span', { class: 'ac-linklist__name', text: p.name }),
                  p.degreeLevel ? el('span', { class: 'ac-pill', text: p.degreeLevel }) : U.icon('arrow-right')
                ])
              ]);
            })) : note('No academic programs are listed for this college yet.'))
      ]));

      var deanStatus = statusLabel(c.status);
      var dean = panel([
        el('div', { class: 'ac-avatar ac-avatar--lg', 'aria-hidden': 'true', text: c.deanName ? U.initials(c.deanName) : '—' }),
        el('p', { class: 'ac-profile__name', text: c.deanName || 'To be announced' }),
        el('p', { class: 'ac-profile__role', text: 'Dean' }),
        el('p', { class: 'ac-profile__college', text: c.name }),
        c.deanEmail ? el('p', { class: 'ac-profile__email' }, [mail(c.deanEmail)]) : null,
        deanStatus ? el('span', { class: 'ac-pill', text: deanStatus }) : null
      ], 'ac-profile');

      var contact = panel([
        el('h2', { class: 'ac-panel__title', text: 'Contact' }),
        infoList([
          ['Email', mail(c.contactEmail)],
          c.contactNumber ? ['Phone', c.contactNumber] : null,
          c.officeLocation ? ['Office', c.officeLocation] : null
        ])
      ]);

      layout(main, [el('h2', { class: 'ac-h2 ac-h2--side', text: 'College Dean' }), dean, contact]);
    });
  }

  /* ------------------------------------------------------------- Department */
  function renderDepartment() {
    var key = requestedKey();
    showLoading('Departments', 'departments.html');
    if (!key) return notFound('Department', 'Departments', 'departments.html');

    D.fetchDetail('department', key).then(function (d) {
      var err = D.error('departments');
      if (err) return showError('Department', 'Departments', 'departments.html', D.formatApiError('departments', err));
      if (!d) return notFound('Department', 'Departments', 'departments.html');

      var c = D.college(d.collegeId);
      var collegeName = c ? c.name : d.collegeName;
      var collegeHref = d.collegeId ? 'college-details.html?id=' + encodeURIComponent(d.collegeId) : '';
      document.title = d.name + SITE;

      var crumbs = [{ label: 'Home', href: HOME }, { label: 'Colleges', href: 'colleges.html' }];
      if (collegeName && collegeHref) crumbs.push({ label: collegeName, href: collegeHref });
      else crumbs.push({ label: 'Departments', href: 'departments.html' });
      crumbs.push({ label: d.name });

      setHero([
        U.breadcrumb(crumbs),
        el('h1', { class: 'page-title page-title--detail', text: d.name }),
        collegeName ? el('p', { class: 'ac-hero__meta' }, [
          'Part of the ',
          collegeHref ? el('a', { href: collegeHref, text: collegeName }) : collegeName,
          d.code ? ' · Code: ' + d.code : '.'
        ]) : (d.code ? el('p', { class: 'ac-hero__meta', text: 'Code: ' + d.code }) : null)
      ]);

      var descNode = paragraphs(d.description);
      var people = D.facultyOfDepartment(d.id);
      var progs = D.programsOfDepartment(d.id);
      var news = D.newsOfDepartment(d);

      var main = [
        el('section', { class: 'ac-section ac-section--first', 'aria-labelledby': 'aboutHeading' }, [
          el('h2', { class: 'ac-h2', id: 'aboutHeading', text: 'About the Department' }),
          descNode || note('No department description has been provided yet.')
        ])
      ];

      if (!D.error('programs') && progs.length) {
        main.push(el('section', { class: 'ac-section', 'aria-labelledby': 'deptProgHeading' }, [
          el('h2', { class: 'ac-h2', id: 'deptProgHeading', text: 'Academic Programs' }),
          el('ul', { class: 'ac-linklist' }, progs.map(function (p) {
            return el('li', {}, [
              el('a', { class: 'ac-linklist__item', href: 'program-details.html?id=' + encodeURIComponent(p.id) }, [
                el('span', { class: 'ac-linklist__name', text: p.name }),
                p.degreeLevel ? el('span', { class: 'ac-pill', text: p.degreeLevel }) : U.icon('arrow-right')
              ])
            ]);
          }))
        ]));
      }

      main.push(el('section', { class: 'ac-section', 'aria-labelledby': 'facultyHeading' }, [
        el('h2', { class: 'ac-h2', id: 'facultyHeading', text: 'Faculty & Staff' }),
        el('p', { class: 'ac-sub', text: 'Showing personnel in this department' }),
        D.error('faculty')
          ? note('Faculty and staff records could not be loaded right now.')
          : (people.length ? el('ul', { class: 'ac-people' }, people.map(function (f) {
              var fc = D.college(f.collegeId);
              var fcName = fc ? fc.name : f.collegeName;
              var fcHref = f.collegeId ? 'college-details.html?id=' + encodeURIComponent(f.collegeId) : '';
              var profileHref = '../faculty/profile.html?id=' + encodeURIComponent(f.id);
              var st = statusLabel(f.status);
              return el('li', { class: 'ac-person' }, [
                U.personAvatar(f),
                el('h3', { class: 'ac-person__name' }, [
                  el('a', { href: profileHref, text: f.fullName })
                ]),
                f.position ? el('p', { class: 'ac-person__role', text: f.position }) : null,
                fcName ? (fcHref
                  ? el('a', { class: 'ac-person__college', href: fcHref, text: fcName })
                  : el('p', { class: 'ac-person__college', text: fcName })) : null,
                f.email ? el('p', { class: 'ac-person__email', text: f.email }) : null,
                st ? el('span', { class: 'ac-pill', text: st }) : null
              ]);
            })) : note('No faculty or staff are listed for this department yet.'))
      ]));

      main.push(el('section', { class: 'ac-section', 'aria-labelledby': 'newsHeading' }, [
        el('h2', { class: 'ac-h2', id: 'newsHeading', text: 'Department News & Announcements' }),
        news.length ? el('ul', { class: 'ac-news' }, news.map(function (n) {
          var safeLink = U.safeUrl(n.link);
          var title = safeLink ? el('a', { href: safeLink, text: n.title }) : el('span', { text: n.title });
          return el('li', { class: 'ac-news__item' }, [
            n.date ? el('time', { class: 'ac-news__date', datetime: n.date, text: U.formatDate(n.date) }) : null,
            el('p', { class: 'ac-news__title' }, [title])
          ]);
        })) : note('No news or announcements for this department yet.')
      ]));

      var chairValue = d.chairperson
        ? (d.headId ? el('a', { href: '../faculty/profile.html?id=' + encodeURIComponent(d.headId), text: d.chairperson }) : d.chairperson)
        : null;
      var info = panel([
        el('h2', { class: 'ac-panel__title', text: 'Department Information' }),
        infoList([
          ['Chairperson', chairValue],
          d.code ? ['Department code', d.code] : null,
          ['Contact email', mail(d.contactEmail)],
          ['Office location', d.officeLocation],
          ['Operational hours', d.operationalHours]
        ])
      ]);

      layout(main, [info]);
    });
  }

  /* ---------------------------------------------------------------- Program */
  function accordion(curriculum) {
    var root = el('div', { class: 'ac-accordion' }), buttons = [];
    curriculum.forEach(function (sem, i) {
      var id = 'sem' + i, open = i === 0;
      var headingText = [sem.year, sem.semester].filter(Boolean).join(', ') || ('Term ' + (i + 1));
      var btn = el('button', {
        type: 'button',
        class: 'ac-accordion__btn',
        id: id + 'Btn',
        'aria-expanded': String(open),
        'aria-controls': id + 'Panel'
      }, [
        el('span', { text: headingText }),
        U.icon('chevron-down', 'ac-accordion__chev')
      ]);
      var content = sem.subjects.length
        ? el('ul', { class: 'ac-subjects' }, sem.subjects.map(function (s) {
            return el('li', { class: 'ac-subject' }, [
              el('span', { class: 'ac-subject__code', text: s.code }),
              el('span', { class: 'ac-subject__name', text: s.name }),
              el('span', { class: 'ac-subject__units', text: s.units !== '' && !isNaN(s.units) ? U.plural(s.units, 'unit') : '' })
            ]);
          }))
        : el('p', { class: 'ac-note ac-note--pad', text: 'Subjects for this semester will be listed once the curriculum is published.' });
      var panelEl = el('div', {
        class: 'ac-accordion__panel',
        id: id + 'Panel',
        role: 'region',
        'aria-labelledby': id + 'Btn',
        hidden: !open
      }, [content]);
      btn.addEventListener('click', function () {
        var expand = btn.getAttribute('aria-expanded') !== 'true';
        btn.setAttribute('aria-expanded', String(expand));
        panelEl.hidden = !expand;
      });
      buttons.push(btn);
      root.appendChild(el('div', { class: 'ac-accordion__item' }, [
        el('h3', { class: 'ac-accordion__head' }, [btn]),
        panelEl
      ]));
    });
    root.addEventListener('keydown', function (e) {
      var i = buttons.indexOf(document.activeElement);
      if (i === -1) return;
      var next = e.key === 'ArrowDown' ? (i + 1) % buttons.length
        : e.key === 'ArrowUp' ? (i - 1 + buttons.length) % buttons.length
        : e.key === 'Home' ? 0
        : e.key === 'End' ? buttons.length - 1
        : -1;
      if (next !== -1) { e.preventDefault(); buttons[next].focus(); }
    });
    return root;
  }

  function renderProgram() {
    var key = requestedKey();
    showLoading('Academic Programs', 'academic-programs.html');
    if (!key) return notFound('Program', 'Academic Programs', 'academic-programs.html');

    D.fetchDetail('program', key).then(function (p) {
      var err = D.error('programs');
      if (err) return showError('Program', 'Academic Programs', 'academic-programs.html', D.formatApiError('programs', err));
      if (!p) return notFound('Program', 'Academic Programs', 'academic-programs.html');

      var c = D.college(p.collegeId);
      var d = D.department(p.departmentId);
      var collegeName = c ? c.name : p.collegeName;
      var deptName = d ? d.name : p.departmentName;
      var collegeHref = p.collegeId ? 'college-details.html?id=' + encodeURIComponent(p.collegeId) : '';
      var deptHref = p.departmentId ? 'department-details.html?id=' + encodeURIComponent(p.departmentId) : '';
      document.title = p.name + SITE;

      var badges = [];
      if (p.degreeLevel) badges.push(el('span', { class: 'ac-badge', text: p.degreeLevel }));
      if (p.code) badges.push(el('span', { class: 'ac-badge', text: p.code }));
      if (p.accreditation) badges.push(el('span', { class: 'ac-badge ac-badge--accent', text: p.accreditation }));

      var metaKids = [];
      if (collegeName) metaKids.push(collegeHref ? el('a', { href: collegeHref, text: collegeName }) : collegeName);
      if (collegeName && deptName) metaKids.push(' · ');
      if (deptName) metaKids.push(deptHref ? el('a', { href: deptHref, text: deptName }) : deptName);

      setHero([
        U.breadcrumb([{ label: 'Home', href: HOME }, { label: 'Academics' }, { label: 'Programs', href: 'academic-programs.html' }, { label: p.name }]),
        badges.length ? el('div', { class: 'ac-badges' }, badges) : null,
        el('h1', { class: 'page-title page-title--detail', text: p.name }),
        metaKids.length ? el('p', { class: 'ac-hero__meta' }, metaKids) : null
      ]);

      var descNode = paragraphs(p.description);
      var main = [
        el('section', { class: 'ac-section ac-section--first', 'aria-labelledby': 'descHeading' }, [
          el('h2', { class: 'ac-h2', id: 'descHeading', text: 'Program Description' }),
          descNode || note('No program description has been provided yet.')
        ]),
        el('section', { class: 'ac-section', 'aria-labelledby': 'careerHeading' }, [
          el('h2', { class: 'ac-h2', id: 'careerHeading', text: 'Career Prospects' }),
          p.careerProspects.length ? bullets(p.careerProspects) : note('Career prospects have not been published yet.')
        ]),
        el('section', { class: 'ac-section', 'aria-labelledby': 'admissionHeading' }, [
          el('h2', { class: 'ac-h2', id: 'admissionHeading', text: 'Admission Criteria' }),
          p.admissionCriteria.length ? bullets(p.admissionCriteria) : note('Admission criteria have not been published yet.')
        ]),
        el('section', { class: 'ac-section', 'aria-labelledby': 'curriculumHeading' }, [
          el('h2', { class: 'ac-h2', id: 'curriculumHeading', text: 'Curriculum' }),
          p.curriculum.length ? accordion(p.curriculum) : note('The curriculum for this program has not been published yet.')
        ])
      ];

      var safeCurriculumUrl = U.resolveAssetUrl(p.curriculumFile);
      var downloadKids = [el('h2', { class: 'ac-panel__title', text: 'Curriculum' })];
      if (safeCurriculumUrl) {
        downloadKids.push(el('p', { class: 'ac-panel__text', text: 'Download the full curriculum of this program.' }));
        downloadKids.push(el('a', {
          class: 'btn btn--primary btn--block',
          id: 'curriculumDownload',
          href: safeCurriculumUrl,
          download: p.curriculumFileName || (p.slug || p.id) + '-curriculum.pdf',
          text: 'Download curriculum (PDF)'
        }));
      } else {
        downloadKids.push(el('p', { class: 'ac-panel__text', text: 'No curriculum PDF has been published for this program yet.' }));
      }
      var download = panel(downloadKids);

      var info = panel([
        el('h2', { class: 'ac-panel__title', text: 'Program Information' }),
        infoList([
          p.code ? ['Program code', p.code] : null,
          ['College', collegeName ? (collegeHref ? el('a', { href: collegeHref, text: collegeName }) : collegeName) : null],
          ['Department', deptName ? (deptHref ? el('a', { href: deptHref, text: deptName }) : deptName) : null],
          ['Level', p.degreeLevel],
          p.campuses.length ? ['Offered at', p.campuses.join(', ')] : null
        ])
      ]);

      layout(main, [download, info]);
    });
  }

  var renderers = {
    college: renderCollege,
    department: renderDepartment,
    program: renderProgram
  };
  if (renderers[page]) renderers[page]();
})();
