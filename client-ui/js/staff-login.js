(function () {
  function showAlert(message, isInfo) {
    var box = document.getElementById('staff-login-alert');
    if (!box) return;
    box.textContent = message;
    box.className = 'resource-login-alert' + (isInfo ? ' is-info' : '');
    box.hidden = false;
  }

  function clearAlert() {
    var box = document.getElementById('staff-login-alert');
    if (!box) return;
    box.textContent = '';
    box.hidden = true;
  }

  function safeRedirectTarget() {
    var params = new URLSearchParams(window.location.search);
    var target = params.get('redirect') || 'documents.html';
    if (/^[a-zA-Z0-9._/-]+(\?[a-zA-Z0-9=&._%-]*)?$/.test(target) && target.indexOf('..') === -1 && target.charAt(0) !== '/') {
      return target;
    }
    return 'documents.html';
  }

  function init() {
    var form = document.getElementById('staff-login-form');
    var emailInput = document.getElementById('staff-email');
    var passwordInput = document.getElementById('staff-password');
    var submitBtn = document.getElementById('staff-login-submit');
    var forgotLink = document.getElementById('forgot-password-link');
    if (!form || !emailInput || !passwordInput || !submitBtn) return;

    if (window.CMS && CMS.api) {
      CMS.api.get('/auth/me').then(function (res) {
        if (res && res.user) {
          window.location.href = safeRedirectTarget();
        }
      }).catch(function () {});
    }

    if (forgotLink) {
      forgotLink.addEventListener('click', function (e) {
        e.preventDefault();
        showAlert('Contact your PSU CMS administrator to reset your staff account password.', true);
      });
    }

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      clearAlert();

      var email = (emailInput.value || '').trim();
      var password = passwordInput.value || '';
      if (!email || !password) {
        showAlert('Please enter your PSU email address and password.', false);
        return;
      }

      submitBtn.disabled = true;
      submitBtn.textContent = 'Logging in...';

      CMS.api.post('/auth/login', { email: email, password: password })
        .then(function () {
          window.location.href = safeRedirectTarget();
        })
        .catch(function (err) {
          showAlert(err && err.message ? err.message : 'Unable to log in. Please verify your credentials.', false);
          submitBtn.disabled = false;
          submitBtn.textContent = 'Log in';
        });
    });
  }

  document.addEventListener('DOMContentLoaded', init);
})();
