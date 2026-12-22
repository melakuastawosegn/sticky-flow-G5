// StickyFlow Global UI Helpers (Light/Dark Mode, Notification Bell, Modals, and Toasts)

var stickyToastTimer = null;

function applyTheme(theme) {
  var isDark = (theme === 'dark');
  var themeValue = 'light';
  var sunDisplay = 'none';
  var moonDisplay = 'block';

  if (isDark) {
    document.body.classList.add('dark-mode');
    themeValue = 'dark';
    sunDisplay = 'block';
    moonDisplay = 'none';
  } else {
    document.body.classList.remove('dark-mode');
  }
  localStorage.setItem('stickyflow-theme', themeValue);

  var buttons = document.querySelectorAll('[data-action="toggle-theme"], #themeToggleBtn');
  for (var i = 0; i < buttons.length; i++) {
    var btn = buttons[i];
    var sun = btn.querySelector('.icon-sun, #sunIcon');
    var moon = btn.querySelector('.icon-moon, #moonIcon');
    if (sun && moon) {
      sun.style.display = sunDisplay;
      moon.style.display = moonDisplay;
    }
  }

  if (typeof updateAnalyticsChartTheme === 'function') {
    updateAnalyticsChartTheme();
  }
}

function toggleTheme() {
  var currentlyDark = document.body.classList.contains('dark-mode');
  if (currentlyDark) {
    applyTheme('light');
  } else {
    applyTheme('dark');
  }
}

function showToast(message, isError) {
  var toast = document.getElementById('appToast');
  if (!toast) {
    return;
  }

  var iconSvg = '';
  if (isError) {
    toast.className = 'toast toast-error';
    iconSvg = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>';
  } else {
    toast.className = 'toast';
    iconSvg = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 4 4L19 6"/></svg>';
  }

  toast.innerHTML = '';
  var badge = document.createElement('span');
  badge.innerHTML = iconSvg;
  toast.appendChild(badge);
  toast.appendChild(document.createTextNode(String(message)));
  toast.style.display = 'flex';

  if (stickyToastTimer) {
    clearTimeout(stickyToastTimer);
  }
  stickyToastTimer = setTimeout(function () {
    toast.style.display = 'none';
  }, 3200);
}

function getNotifDismissKey(dropdown) {
  var userId = '0';
  var unread = '0';
  if (dropdown && dropdown.dataset) {
    if (dropdown.dataset.userId) {
      userId = dropdown.dataset.userId;
    }
    if (dropdown.dataset.unreadCount) {
      unread = dropdown.dataset.unreadCount;
    }
  }
  return 'stickyflow-notif-dismissed-' + userId + '-' + unread;
}

function clearNotifDismissals() {
  try {
    var keysToRemove = [];
    for (var i = 0; i < sessionStorage.length; i++) {
      var k = sessionStorage.key(i);
      if (k && k.indexOf('stickyflow-notif-dismissed-') === 0) {
        keysToRemove.push(k);
      }
    }
    for (var j = 0; j < keysToRemove.length; j++) {
      sessionStorage.removeItem(keysToRemove[j]);
    }
  } catch (err) {
    // Ignore storage access errors in restricted environments
  }
}

function closeNotifDropdown() {
  var dropdown = document.getElementById('bellDropdown');
  if (dropdown) {
    dropdown.style.display = 'none';
    var unread = Number(dropdown.dataset.unreadCount || '0');
    if (unread > 0) {
      try {
        sessionStorage.setItem(getNotifDismissKey(dropdown), '1');
      } catch (err) {
        // Ignore storage error
      }
    }
  }
}

function closeAllModals() {
  var backdrops = document.querySelectorAll('.modal-backdrop');
  for (var i = 0; i < backdrops.length; i++) {
    if (backdrops[i].style.display !== 'none') {
      backdrops[i].style.display = 'none';
    }
  }
}

function togglePasswordVisibility(inputId, btn) {
  var input = document.getElementById(inputId);
  if (!input) {
    return;
  }

  var eye = btn.querySelector('.pwd-eye');
  var eyeOff = btn.querySelector('.pwd-eye-off');
  var isCurrentlyVisible = (input.type === 'text');

  if (isCurrentlyVisible) {
    input.type = 'password';
    btn.setAttribute('aria-label', 'Show password');
    if (eye && eyeOff) {
      eye.style.display = 'block';
      eyeOff.style.display = 'none';
    }
  } else {
    input.type = 'text';
    btn.setAttribute('aria-label', 'Hide password');
    if (eye && eyeOff) {
      eye.style.display = 'none';
      eyeOff.style.display = 'block';
    }
  }
}

function openForgotPasswordModal() {
  var modal = document.getElementById('forgotPasswordModal');
  var emailInput = document.getElementById('authEmail');
  var targetInput = document.getElementById('forgotPwdEmail');

  if (targetInput && emailInput && emailInput.value.trim() !== '') {
    targetInput.value = emailInput.value.trim();
  }
  if (modal) {
    modal.style.display = 'grid';
  }
}

function initStickyTheme() {
  var saved = localStorage.getItem('stickyflow-theme');
  if (!saved) {
    saved = 'light';
  }
  applyTheme(saved);

  var buttons = document.querySelectorAll('.auth-theme, #themeToggleBtn');
  for (var i = 0; i < buttons.length; i++) {
    buttons[i].addEventListener('click', toggleTheme);
  }

  var loginForm = document.getElementById('loginForm');
  if (loginForm) {
    loginForm.addEventListener('submit', clearNotifDismissals);
  }
  var signOutBtn = document.getElementById('signOutBtn');
  if (signOutBtn) {
    signOutBtn.addEventListener('click', clearNotifDismissals);
  }

  var bellBtn = document.getElementById('bellBtn');
  var bellDropdown = document.getElementById('bellDropdown');
  if (bellBtn && bellDropdown) {
    var unreadCount = Number(bellDropdown.dataset.unreadCount || '0');
    var activePage = '';
    if (bellDropdown.dataset && bellDropdown.dataset.activePage) {
      activePage = bellDropdown.dataset.activePage;
    }
    if (unreadCount > 0 && activePage !== 'review') {
      var dismissed = null;
      try {
        dismissed = sessionStorage.getItem(getNotifDismissKey(bellDropdown));
      } catch (err) {
        dismissed = null;
      }
      if (!dismissed) {
        bellDropdown.style.display = 'block';
      }
    }

    bellBtn.addEventListener('click', function (e) {
      e.stopPropagation();
      if (bellDropdown.style.display === 'block') {
        closeNotifDropdown();
      } else {
        try {
          sessionStorage.removeItem(getNotifDismissKey(bellDropdown));
        } catch (err) {
          // Ignore storage error
        }
        bellDropdown.style.display = 'block';
      }
    });

    document.addEventListener('click', function (e) {
      if (bellDropdown.style.display === 'block' && !bellDropdown.contains(e.target) && !bellBtn.contains(e.target)) {
        closeNotifDropdown();
      }
    });
  }

  var existingToast = document.getElementById('appToast');
  if (existingToast && existingToast.style.display !== 'none' && existingToast.innerText.trim() !== '') {
    stickyToastTimer = setTimeout(function () {
      existingToast.style.display = 'none';
    }, 3600);
  }

  window.addEventListener('mousedown', function (e) {
    if (e.target && e.target.classList && e.target.classList.contains('modal-backdrop')) {
      e.target.style.display = 'none';
    }
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
      closeAllModals();
      closeNotifDropdown();
    }
  });
}

window.StickyTheme = {
  applyTheme: applyTheme,
  toggleTheme: toggleTheme,
  showToast: showToast,
  closeNotifDropdown: closeNotifDropdown,
  closeAllModals: closeAllModals,
  togglePassword: togglePasswordVisibility,
  openForgotModal: openForgotPasswordModal
};

window.addEventListener('DOMContentLoaded', initStickyTheme);
