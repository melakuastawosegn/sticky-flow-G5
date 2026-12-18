/**
 * StickyFlow Global UI Helpers (No REST API / No fetch() — Pure DOM UI Chrome)
 * Handles Light/Dark theme persistence (NFR-006), bell dropdown toggle, modal backdrop & Escape close, and toast timer.
 */

const StickyTheme = {
  applyTheme(theme) {
    document.documentElement.setAttribute('data-theme', theme);
    localStorage.setItem('stickyflow-theme', theme);

    document.querySelectorAll('[data-action="toggle-theme"], #themeToggleBtn').forEach((btn) => {
      const sun = btn.querySelector('.icon-sun, #sunIcon');
      const moon = btn.querySelector('.icon-moon, #moonIcon');
      if (sun && moon) {
        sun.style.display = theme === 'dark' ? 'block' : 'none';
        moon.style.display = theme === 'dark' ? 'none' : 'block';
      }
    });

    if (window.AnalyticsView && typeof window.AnalyticsView.updateTheme === 'function') {
      window.AnalyticsView.updateTheme(theme === 'dark');
    }
  },

  toggleTheme() {
    const current = document.documentElement.getAttribute('data-theme') || 'light';
    this.applyTheme(current === 'dark' ? 'light' : 'dark');
  },

  showToast(message, isError = false) {
    const toast = document.getElementById('appToast');
    if (!toast) return;
    toast.className = isError ? 'toast toast-error' : 'toast';
    const iconSvg = isError
      ? '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>'
      : '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 4 4L19 6"/></svg>';
    toast.innerHTML = '';
    const badge = document.createElement('span');
    badge.innerHTML = iconSvg;
    toast.appendChild(badge);
    toast.appendChild(document.createTextNode(String(message)));
    toast.style.display = 'flex';
    clearTimeout(this._toastTimer);
    this._toastTimer = setTimeout(() => {
      toast.style.display = 'none';
    }, 3200);
  },

  closeNotifDropdown() {
    const dd = document.getElementById('bellDropdown');
    if (dd) dd.style.display = 'none';
  },

  closeAllModals() {
    document.querySelectorAll('.modal-backdrop').forEach((backdrop) => {
      if (backdrop.style.display !== 'none') {
        backdrop.style.display = 'none';
      }
    });
  },

  init() {
    this.applyTheme(localStorage.getItem('stickyflow-theme') || 'light');

    document.querySelectorAll('[data-action="toggle-theme"], #themeToggleBtn').forEach((btn) => {
      btn.addEventListener('click', () => this.toggleTheme());
    });

    const bellBtn = document.getElementById('bellBtn');
    const bellDropdown = document.getElementById('bellDropdown');
    if (bellBtn && bellDropdown) {
      bellBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        const isOpen = bellDropdown.style.display === 'block';
        bellDropdown.style.display = isOpen ? 'none' : 'block';
      });
      document.addEventListener('click', (e) => {
        if (!bellDropdown.contains(e.target) && !bellBtn.contains(e.target)) {
          bellDropdown.style.display = 'none';
        }
      });
    }

    const existingToast = document.getElementById('appToast');
    if (existingToast && existingToast.style.display !== 'none' && existingToast.innerText.trim() !== '') {
      clearTimeout(this._toastTimer);
      this._toastTimer = setTimeout(() => {
        existingToast.style.display = 'none';
      }, 3600);
    }

    window.addEventListener('mousedown', (e) => {
      if (e.target && e.target.classList && e.target.classList.contains('modal-backdrop')) {
        e.target.style.display = 'none';
      }
    });

    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') {
        this.closeAllModals();
        this.closeNotifDropdown();
      }
    });
  }
};

window.StickyTheme = StickyTheme;
window.addEventListener('DOMContentLoaded', () => StickyTheme.init());
