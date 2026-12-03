(function () {
  var apiBase = (window.CMS && CMS.config && CMS.config.apiBase) ? CMS.config.apiBase : 'http://127.0.0.1:8001/api';

  function initials(person) {
    var first = String(person.firstName || '').replace(/^(Dr\.|Prof\.|Engr\.|Mr\.|Ms\.|Mrs\.|Atty\.)\s+/i, '').trim();
    var last = String(person.lastName || '').trim();
    if (first && last) return (first.charAt(0) + last.charAt(0)).toUpperCase();
    var parts = String(person.name || '').replace(/^(Dr\.|Prof\.|Engr\.|Mr\.|Ms\.|Mrs\.|Atty\.)\s+/i, '').trim().split(/\s+/).filter(Boolean);
    if (parts.length >= 2) return (parts[0].charAt(0) + parts[parts.length - 1].charAt(0)).toUpperCase();
    return (parts[0] || 'PS').slice(0, 2).toUpperCase();
  }

  function addMetaRow(dl, label, value, href) {
    if (!value) return;
    var dt = document.createElement('dt');
    dt.textContent = label;
    var dd = document.createElement('dd');
    if (href) {
      var a = document.createElement('a');
      a.href = href;
      a.textContent = value;
      dd.appendChild(a);
    } else {
      dd.textContent = value;
    }
    dl.appendChild(dt);
    dl.appendChild(dd);
  }

  function showError(title, text) {
    document.getElementById('profile-layout').hidden = true;
    var err = document.getElementById('profile-error');
    err.hidden = false;
    document.getElementById('profile-error-title').textContent = title;
    document.getElementById('profile-error-text').textContent = text;
  }

  function init() {
    var params = new URLSearchParams(window.location.search);
    var id = params.get('id');
    if (!id || !/^\d+$/.test(id)) {
      showError('Profile not specified', 'Select a faculty or staff member from the directory to view their profile.');
      return;
    }

    fetch(apiBase + '/public/faculty/' + encodeURIComponent(id), { headers: { Accept: 'application/json' } })
      .then(function (r) {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.json();
      })
      .then(function (person) {
        var name = person.name || 'Faculty & Staff Profile';
        document.title = name + ' | Pangasinan State University';
        document.getElementById('profile-breadcrumb').textContent = name;
        document.getElementById('profile-page-title').textContent = name;
        document.getElementById('profile-page-lead').textContent = [person.position, person.college || person.department].filter(Boolean).join(' · ') || 'Pangasinan State University personnel record.';

        var avatar = document.getElementById('profile-avatar');
        avatar.textContent = '';
        if (person.photoUrl) {
          var img = document.createElement('img');
          img.className = 'person-avatar__img';
          img.src = person.photoUrl;
          img.alt = '';
          img.addEventListener('error', function () { avatar.textContent = initials(person); });
          avatar.appendChild(img);
        } else {
          avatar.textContent = initials(person);
        }

        document.getElementById('profile-name').textContent = name;
        document.getElementById('profile-role').textContent = person.position || '';
        document.getElementById('profile-unit').textContent = person.college || person.department || '';
        document.getElementById('profile-campus').textContent = person.campus || '';

        var statusEl = document.getElementById('profile-status');
        var isActive = String(person.status || 'active').toLowerCase() === 'active';
        statusEl.hidden = false;
        statusEl.className = 'person-status ' + (isActive ? 'person-status--active' : 'person-status--inactive');
        statusEl.textContent = isActive ? 'Active' : 'Inactive';

        document.getElementById('profile-bio').textContent = person.biography || 'No biography provided yet.';
        document.getElementById('profile-education').textContent = person.education || 'No educational background listed yet.';

        var dl = document.getElementById('profile-contact');
        while (dl.firstChild) dl.removeChild(dl.firstChild);
        addMetaRow(dl, 'Email', person.email, person.email ? 'mailto:' + person.email : '');
        addMetaRow(dl, 'Contact Number', person.contactNumber);
        addMetaRow(dl, 'Department', person.department);
        addMetaRow(dl, 'College', person.college);
        addMetaRow(dl, 'Campus', person.campus);
        if (!dl.children.length) {
          addMetaRow(dl, 'Contact', 'No contact details listed.');
        }
      })
      .catch(function () {
        showError('Profile not found', 'This faculty or staff profile could not be loaded from the API.');
      });
  }

  document.addEventListener('DOMContentLoaded', init);
})();
