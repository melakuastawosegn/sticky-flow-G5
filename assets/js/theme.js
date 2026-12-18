/**
 * StickyFlow Global UI Helpers (No REST API / No fetch() — Pure DOM UI Chrome)
 * Handles Light/Dark theme persistence (NFR-006), bell dropdown toggle, modal backdrop close, and toast timer.
 */

const StickyTheme = {
  applyTheme(theme) {
    document.documentElement.setAttribute('data-theme', theme);
    localStorage.setItem('stickyflow-theme', theme);

    const sunIcon = document.getElementById('sunIcon');
    const moonIcon = document.getElementById('moonIcon');
    if (sunIcon && moonIcon) {
      sunIcon.style.display = theme === 'dark' ? 'block' : 'none';
      moonIcon.style.display = theme === 'dark' ? 'none' : 'block';
    }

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
    toast.innerText = message;
    toast.style.display = 'flex';
    toast.style.background = isError ? '#d9534f' : '#1c1e1c';
    clearTimeout(this._toastTimer);
    this._toastTimer = setTimeout(() => {
      toast.style.display = 'none';
    }, 3800);
  },

  closeNotifDropdown() {
    const dd = document.getElementById('bellDropdown');
    if (dd) dd.style.display = 'none';
  },

  init() {
    this.applyTheme(localStorage.getItem('stickyflow-theme') || 'light');

    const themeBtn = document.getElementById('themeToggleBtn');
    if (themeBtn) themeBtn.addEventListener('click', () => this.toggleTheme());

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
      }, 4200);
    }

    window.addEventListener('click', (e) => {
      if (e.target && e.target.classList && e.target.classList.contains('modal-backdrop')) {
        e.target.style.display = 'none';
      }
    });
  }
};

window.StickyTheme = StickyTheme;
window.addEventListener('DOMContentLoaded', () => StickyTheme.init());
