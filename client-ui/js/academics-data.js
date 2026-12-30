/* ==========================================================================
   academics-data.js — live-API data layer for the public Academics pages
   (Colleges, Departments, Academic Programs, and their detail pages).

   Fetches exclusively from the plain-PHP public API (no hardcoded placeholder
   records):
     GET /api/public/colleges       (and /api/public/colleges/{id})
     GET /api/public/departments    (and /api/public/departments/{id})
     GET /api/public/programs       (and /api/public/programs/{id})
     GET /api/public/faculty        (live faculty list for department pages)
     GET /api/public/options        (live campuses list for filters)

   Every page awaits window.PSUAcademics.load(...) and then reads normalized
   records synchronously. Missing/null fields stay empty so the UI renders clean
   empty/omitted states instead of fake placeholder text.
   ========================================================================== */
(function (global) {
  'use strict';

  function getApiBase() {
    if (global.CMS && global.CMS.config && global.CMS.config.apiBase) {
      return String(global.CMS.config.apiBase).replace(/\/+$/, '');
    }
    var host = global.location.hostname || '127.0.0.1';
    if (host === '127.0.0.1' || host === 'localhost') {
      var proto = (global.location.protocol === 'http:' || global.location.protocol === 'https:')
        ? global.location.protocol : 'http:';
      return proto + '//' + host + ':8001/api';
    }
    return global.location.origin + '/api';
  }

  function fetchJson(path) {
    var url = getApiBase() + path;
    return fetch(url, { headers: { Accept: 'application/json' } }).then(function (res) {
      if (!res.ok) {
        var err = new Error('HTTP ' + res.status);
        err.status = res.status;
        err.path = path;
        throw err;
      }
      return res.json();
    });
  }

  function settle(promise) {
    return promise.then(
      function (value) { return { ok: true, value: value }; },
      function (error) { return { ok: false, error: error }; }
    );
  }

  function str(v) {
    return v === null || v === undefined ? '' : String(v).trim();
  }

  function toArray(raw) {
    if (Array.isArray(raw)) return raw;
    if (raw && Array.isArray(raw.data)) return raw.data;
    if (raw && Array.isArray(raw.items)) return raw.items;
    return [];
  }

  function toStringList(raw) {
    if (Array.isArray(raw)) {
      return raw.map(function (item) {
        if (typeof item === 'string') return item.trim();
        if (item && typeof item === 'object') return str(item.name || item.label || item.title);
        return '';
      }).filter(Boolean);
    }
    var s = str(raw);
    if (!s) return [];
    return [s];
  }

  function uniqueStrings(list) {
    var seen = {}, out = [];
    list.forEach(function (item) {
      var v = str(item);
      if (!v) return;
      var key = v.toLowerCase();
      if (!seen[key]) { seen[key] = true; out.push(v); }
    });
    return out;
  }

  function isActiveStatus(raw) {
    var s = str(raw).toLowerCase();
    return !s || s === 'active' || s === 'published';
  }

  function mediaUrl(directUrl, mediaId) {
    var direct = str(directUrl);
    if (direct) return direct;
    var id = str(mediaId);
    if (id && /^\d+$/.test(id)) return getApiBase() + '/public/media/' + id;
    return '';
  }

  function deriveLevelGroup(degreeLevel) {
    var d = str(degreeLevel).toLowerCase();
    if (!d) return '';
    if (/^(graduate|post-?graduate|master|masters|master's|ma\b|ms\b|mba\b|mpa\b|mit\b|med\b|phd\b|ph\.d|doctor|doctoral|doctorate|edd\b)/.test(d)) {
      return 'Graduate';
    }
    if (/^(undergraduate|bachelor|bachelor's|bs\b|ba\b|ab\b|beed\b|bsed\b|bshm\b|bsoa\b|associate|certificate|diploma)/.test(d)) {
      return 'Undergraduate';
    }
    return '';
  }

  function formatAccreditation(raw) {
    if (typeof raw === 'string') return raw.trim();
    if (!Array.isArray(raw)) return '';
    return raw.map(function (a) {
      if (typeof a === 'string') return a.trim();
      if (!a || typeof a !== 'object') return '';
      var body = str(a.accreditingBody || a.accrediting_body || a.body || a.name);
      var level = str(a.level);
      return [body, level].filter(Boolean).join(' ');
    }).filter(Boolean).join(', ');
  }

  function normalizeCurriculum(raw) {
    if (!Array.isArray(raw)) return [];
    return raw.map(function (group) {
      if (!group || typeof group !== 'object') return null;
      var subjects = Array.isArray(group.subjects || group.courses) ? (group.subjects || group.courses) : [];
      return {
        year: str(group.year || group.yearLevel || group.year_level),
        semester: str(group.semester || group.term),
        subjects: subjects.map(function (s) {
          if (!s || typeof s !== 'object') return null;
          return {
            code: str(s.code || s.courseCode || s.course_code),
            name: str(s.name || s.title || s.courseName || s.course_name),
            units: s.units === null || s.units === undefined ? '' : Number(s.units)
          };
        }).filter(function (s) { return s && (s.code || s.name); })
      };
    }).filter(function (g) { return g && (g.year || g.semester || g.subjects.length); });
  }

  function normalizeNews(raw) {
    if (!Array.isArray(raw)) return [];
    return raw.map(function (n) {
      if (!n || typeof n !== 'object') return null;
      return {
        id: str(n.id),
        title: str(n.title),
        date: str(n.date || n.publishedAt || n.published_at),
        type: str(n.type || n.category),
        link: str(n.link || n.url)
      };
    }).filter(function (n) { return n && n.title; });
  }

  /* ------------------------------------------------------------ State store */
  var state = {
    campuses: [],
    campusById: {},
    colleges: [],
    departments: [],
    programs: [],
    faculty: [],
    errors: {
      colleges: null,
      departments: null,
      programs: null,
      faculty: null,
      options: null
    },
    loaded: false,
    loadingPromise: null
  };

  function campusNamesFrom(record) {
    var list = toStringList(record.campuses);
    var single = str(record.campusName || record.campus_name || record.campus);
    if (single) list.push(single);
    var cid = str(record.campusId || record.campus_id);
    if (cid && state.campusById[cid]) list.push(state.campusById[cid]);
    return uniqueStrings(list);
  }

  function normalizeCollege(r) {
    if (!r || typeof r !== 'object') return null;
    var id = str(r.id !== undefined ? r.id : r.college_id);
    var name = str(r.name);
    if (!id || !name) return null;
    var code = str(r.code || r.abbreviation);
    var apiDepts = r.departmentCount !== undefined ? Number(r.departmentCount)
      : (r.department_count !== undefined ? Number(r.department_count) : null);
    var apiProgs = r.programCount !== undefined ? Number(r.programCount)
      : (r.program_count !== undefined ? Number(r.program_count) : null);
    return {
      id: id,
      slug: str(r.slug),
      code: code,
      abbreviation: code,
      name: name,
      logo: mediaUrl(r.image || r.logoUrl || r.logo_url || r.logo, r.logoMediaId || r.logo_media_id),
      headerImage: mediaUrl(r.headerImage || r.headerUrl || r.header_url, r.headerMediaId || r.header_media_id),
      deanName: str(r.deanName || r.dean_name),
      deanEmail: str(r.deanEmail || r.dean_email),
      description: r.description || '',
      vision: str(r.vision),
      mission: str(r.mission),
      contactEmail: str(r.contactEmail || r.contact_email || r.email),
      contactNumber: str(r.contactNumber || r.contact_number || r.phone),
      officeLocation: str(r.officeLocation || r.office_location || r.office),
      campusId: str(r.campusId || r.campus_id),
      campuses: campusNamesFrom(r),
      status: str(r.status).toLowerCase() || 'active',
      apiDepartmentCount: apiDepts,
      apiProgramCount: apiProgs,
      rawDepartments: Array.isArray(r.departments) ? r.departments.map(normalizeDepartment).filter(Boolean) : null,
      rawPrograms: Array.isArray(r.programs) ? r.programs.map(normalizeProgram).filter(Boolean) : null
    };
  }

  function normalizeDepartment(r) {
    if (!r || typeof r !== 'object') return null;
    var id = str(r.id !== undefined ? r.id : r.department_id);
    var name = str(r.name);
    if (!id || !name) return null;
    var apiProgs = r.programCount !== undefined ? Number(r.programCount)
      : (r.program_count !== undefined ? Number(r.program_count) : null);
    var apiFac = r.facultyCount !== undefined ? Number(r.facultyCount)
      : (r.faculty_count !== undefined ? Number(r.faculty_count) : null);
    return {
      id: id,
      slug: str(r.slug),
      code: str(r.code),
      name: name,
      collegeId: str(r.collegeId !== undefined ? r.collegeId : r.college_id),
      collegeName: str(r.collegeName || r.college_name),
      collegeCode: str(r.collegeCode || r.college_code),
      headId: str(r.headId !== undefined ? r.headId : r.head_faculty_id),
      chairperson: str(r.headName || r.head_name || r.chairperson),
      description: r.description || '',
      contactEmail: str(r.contactEmail || r.contact_email || r.email),
      officeLocation: str(r.officeLocation || r.office_location || r.office),
      operationalHours: str(r.operationalHours || r.operational_hours),
      campusId: str(r.campusId || r.campus_id),
      campuses: campusNamesFrom(r),
      status: str(r.status).toLowerCase() || 'active',
      apiProgramCount: apiProgs,
      apiFacultyCount: apiFac,
      news: normalizeNews(r.news)
    };
  }

  function normalizeProgram(r) {
    if (!r || typeof r !== 'object') return null;
    var id = str(r.id !== undefined ? r.id : r.program_id);
    var name = str(r.name);
    if (!id || !name) return null;
    var degreeLevel = str(r.degreeLevel || r.degree_level);
    var curriculumDocUrl = str(r.curriculumUrl || r.curriculum_url || r.curriculumDocumentUrl || r.curriculum_document_url || r.curriculumFile || r.curriculum_file);
    var docId = str(r.curriculumDocumentId || r.curriculum_document_id);
    if (!curriculumDocUrl && docId && /^\d+$/.test(docId)) {
      curriculumDocUrl = getApiBase() + '/public/documents/' + docId;
    }
    return {
      id: id,
      slug: str(r.slug),
      code: str(r.code),
      name: name,
      degreeLevel: degreeLevel,
      levelGroup: deriveLevelGroup(degreeLevel),
      collegeId: str(r.collegeId !== undefined ? r.collegeId : r.college_id),
      collegeName: str(r.collegeName || r.college_name),
      collegeCode: str(r.collegeCode || r.college_code),
      departmentId: str(r.departmentId !== undefined ? r.departmentId : r.department_id),
      departmentName: str(r.departmentName || r.department_name),
      description: r.description || '',
      campuses: campusNamesFrom(r),
      accreditation: formatAccreditation(r.accreditations || r.accreditation),
      careerProspects: toStringList(r.careerProspects || r.career_prospects),
      admissionCriteria: toStringList(r.admissionCriteria || r.admission_criteria),
      curriculumFile: curriculumDocUrl,
      curriculumFileName: str(r.curriculumFileName || r.curriculum_file_name),
      curriculum: normalizeCurriculum(r.curriculum || r.courses),
      status: str(r.status).toLowerCase() || 'active'
    };
  }

  function normalizeFaculty(r) {
    if (!r || typeof r !== 'object') return null;
    var id = str(r.id !== undefined ? r.id : r.faculty_id);
    var fullName = str(r.name || r.fullName || [r.firstName || r.first_name, r.middleName || r.middle_name, r.lastName || r.last_name].filter(Boolean).join(' '));
    if (!id || !fullName) return null;
    return {
      id: id,
      fullName: fullName,
      position: str(r.position),
      collegeId: str(r.collegeId !== undefined ? r.collegeId : r.college_id),
      collegeName: str(r.college || r.collegeName || r.college_name),
      departmentId: str(r.departmentId !== undefined ? r.departmentId : r.department_id),
      departmentName: str(r.department || r.departmentName || r.department_name),
      campusName: str(r.campus || r.campusName || r.campus_name),
      email: str(r.email),
      status: str(r.status) || 'active',
      profileImage: mediaUrl(r.photoUrl || r.photo_url || r.profileImage, r.photoMediaId || r.photo_media_id)
    };
  }

  function matchByIdOrSlug(list, idOrSlug) {
    var needle = str(idOrSlug);
    if (!needle) return null;
    var lower = needle.toLowerCase();
    for (var i = 0; i < list.length; i++) {
      if (list[i].id === needle) return list[i];
    }
    for (var j = 0; j < list.length; j++) {
      if (list[j].slug && list[j].slug.toLowerCase() === lower) return list[j];
    }
    return null;
  }

  function levelOrder(list) {
    return list.map(function (p, i) { return { p: p, i: i }; })
      .sort(function (a, b) {
        var ga = a.p.levelGroup === 'Undergraduate' ? 0 : (a.p.levelGroup === 'Graduate' ? 1 : 2);
        var gb = b.p.levelGroup === 'Undergraduate' ? 0 : (b.p.levelGroup === 'Graduate' ? 1 : 2);
        return (ga - gb) || a.i - b.i;
      })
      .map(function (x) { return x.p; });
  }

  function load() {
    if (state.loadingPromise) return state.loadingPromise;

    state.loadingPromise = Promise.all([
      settle(fetchJson('/public/options')),
      settle(fetchJson('/public/colleges')),
      settle(fetchJson('/public/departments')),
      settle(fetchJson('/public/programs')),
      settle(fetchJson('/public/faculty'))
    ]).then(function (results) {
      var optsRes = results[0];
      var colRes = results[1];
      var deptRes = results[2];
      var progRes = results[3];
      var facRes = results[4];

      state.campusById = {};
      if (optsRes.ok && optsRes.value) {
        state.errors.options = null;
        var optCampuses = toArray(optsRes.value.campuses);
        optCampuses.forEach(function (c) {
          var cid = str(c.id !== undefined ? c.id : c.campus_id);
          var cname = str(c.name);
          if (cid && cname) state.campusById[cid] = cname;
        });
        state.campuses = uniqueStrings(optCampuses.map(function (c) { return c.name; }));
      } else {
        state.errors.options = optsRes.error || new Error('Unable to load options');
        state.campuses = [];
      }

      if (colRes.ok) {
        state.errors.colleges = null;
        state.colleges = toArray(colRes.value).map(normalizeCollege).filter(function (c) {
          return c && isActiveStatus(c.status);
        });
      } else {
        state.errors.colleges = colRes.error || new Error('Unable to load colleges');
        state.colleges = [];
      }

      if (deptRes.ok) {
        state.errors.departments = null;
        state.departments = toArray(deptRes.value).map(normalizeDepartment).filter(function (d) {
          return d && isActiveStatus(d.status);
        });
      } else {
        state.errors.departments = deptRes.error || new Error('Unable to load departments');
        state.departments = [];
      }

      if (progRes.ok) {
        state.errors.programs = null;
        state.programs = toArray(progRes.value).map(normalizeProgram).filter(function (p) {
          return p && isActiveStatus(p.status);
        });
      } else {
        state.errors.programs = progRes.error || new Error('Unable to load programs');
        state.programs = [];
      }

      if (facRes.ok) {
        state.errors.faculty = null;
        state.faculty = toArray(facRes.value).map(normalizeFaculty).filter(function (f) {
          return f && isActiveStatus(f.status);
        });
      } else {
        state.errors.faculty = facRes.error || new Error('Unable to load faculty');
        state.faculty = [];
      }

      // Collect any campus names returned directly on colleges/departments/programs
      var extraCampuses = state.campuses.slice();
      state.colleges.forEach(function (c) { extraCampuses = extraCampuses.concat(c.campuses); });
      state.departments.forEach(function (d) { extraCampuses = extraCampuses.concat(d.campuses); });
      state.programs.forEach(function (p) { extraCampuses = extraCampuses.concat(p.campuses); });
      state.campuses = uniqueStrings(extraCampuses).sort(function (a, b) { return a.localeCompare(b); });

      state.loaded = true;
      return state;
    });

    return state.loadingPromise;
  }

  /* Optionally enrich a single detail record via GET /api/public/{resource}/{id} */
  function fetchDetail(resource, idOrSlug) {
    var pathMap = {
      college: '/public/colleges/',
      department: '/public/departments/',
      program: '/public/programs/'
    };
    var normalizeMap = {
      college: normalizeCollege,
      department: normalizeDepartment,
      program: normalizeProgram
    };
    var getterMap = {
      college: API.college,
      department: API.department,
      program: API.program
    };
    var prefix = pathMap[resource];
    if (!prefix) return Promise.resolve(null);

    return load().then(function () {
      var fromList = getterMap[resource](idOrSlug);
      var targetId = fromList ? fromList.id : str(idOrSlug);
      if (!targetId || !/^\d+$/.test(targetId)) {
        return fromList;
      }
      return fetchJson(prefix + encodeURIComponent(targetId)).then(function (raw) {
        var detail = normalizeMap[resource](raw);
        if (!detail || !isActiveStatus(detail.status)) return fromList;
        return detail;
      }).catch(function () {
        return fromList;
      });
    });
  }

  var API = {
    apiBase: getApiBase,
    levels: ['Undergraduate', 'Graduate'],
    load: load,
    fetchDetail: fetchDetail,
    isLoaded: function () { return state.loaded; },
    error: function (key) { return state.errors[key] || null; },
    campuses: function () { return state.campuses.slice(); },
    colleges: function () { return state.colleges.slice(); },
    college: function (idOrSlug) { return matchByIdOrSlug(state.colleges, idOrSlug); },
    departments: function () { return state.departments.slice(); },
    department: function (idOrSlug) { return matchByIdOrSlug(state.departments, idOrSlug); },
    programs: function () { return state.programs.slice(); },
    program: function (idOrSlug) { return matchByIdOrSlug(state.programs, idOrSlug); },
    faculty: function () { return state.faculty.slice(); },
    departmentsOfCollege: function (collegeId) {
      var cid = str(collegeId);
      return state.departments.filter(function (d) { return d.collegeId === cid; });
    },
    programsOfCollege: function (collegeId) {
      var cid = str(collegeId);
      return levelOrder(state.programs.filter(function (p) { return p.collegeId === cid; }));
    },
    programsOfDepartment: function (deptId) {
      var did = str(deptId);
      return state.programs.filter(function (p) { return p.departmentId === did; });
    },
    facultyOfDepartment: function (deptId) {
      var did = str(deptId);
      return state.faculty.filter(function (f) { return f.departmentId === did; });
    },
    newsOfDepartment: function (dept) {
      if (!dept || !Array.isArray(dept.news)) return [];
      return dept.news.slice().sort(function (a, b) {
        return String(b.date || '').localeCompare(String(a.date || ''));
      });
    },
    departmentCampuses: function (dept) {
      if (!dept) return [];
      if (dept.campuses && dept.campuses.length) return dept.campuses.slice();
      var c = API.college(dept.collegeId);
      return c ? c.campuses.slice() : [];
    },
    collegeCampuses: function (college) {
      if (!college) return [];
      return college.campuses ? college.campuses.slice() : [];
    },
    collegeStats: function (collegeOrId) {
      var c = typeof collegeOrId === 'object' && collegeOrId ? collegeOrId : API.college(collegeOrId);
      var cid = c ? c.id : str(collegeOrId);
      var deptCount = !state.errors.departments
        ? API.departmentsOfCollege(cid).length
        : (c && c.apiDepartmentCount !== null ? c.apiDepartmentCount : null);
      var progCount = !state.errors.programs
        ? API.programsOfCollege(cid).length
        : (c && c.apiProgramCount !== null ? c.apiProgramCount : null);
      return { departments: deptCount, programs: progCount };
    },
    departmentStats: function (deptOrId) {
      var d = typeof deptOrId === 'object' && deptOrId ? deptOrId : API.department(deptOrId);
      var did = d ? d.id : str(deptOrId);
      var facCount = !state.errors.faculty
        ? API.facultyOfDepartment(did).length
        : (d && d.apiFacultyCount !== null ? d.apiFacultyCount : null);
      var progCount = !state.errors.programs
        ? API.programsOfDepartment(did).length
        : (d && d.apiProgramCount !== null ? d.apiProgramCount : null);
      return { faculty: facCount, programs: progCount };
    },
    formatApiError: function (resourceLabel, err) {
      if (err && err.status === 404) {
        return 'The public ' + resourceLabel + ' API endpoint is not available yet. Please check back later.';
      }
      return 'Unable to reach the server to load ' + resourceLabel + '. Please try refreshing the page.';
    }
  };

  global.PSUAcademics = API;
})(window);
