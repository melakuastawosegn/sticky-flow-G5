/**
 * StickyFlow Core Application Shell & Coordinator (Step-0 Scaffold)
 * Cross-Member Coordination:
 *   - Member 1 (feat/m1-auth): Auth check/login/register/logout, applyTheme(), showToast(), showView(), updateHeaderUI()
 *   - Member 2 (feat/m2-projects): loadDashboard(), renderProjects(), openProject(), handleCreateProject(), deleteProject()
 *   - Member 4 (feat/m4-team-alerts): loadNotifications(), ringBell(), renderNotifDropdown(), openInvitationReview(), respondInvitation()
 */

const App = {
  state: {
    user: null,
    view: 'auth', // 'auth' | 'dashboard' | 'board' | 'team-invite' | 'invitation-review' | 'analytics'
    theme: localStorage.getItem('stickyflow-theme') || 'light',
    activeProjectId: null,
    activeProject: null,
    projects: [],
    invitation: null,
    unreadNotifs: 0,
    bellRinging: false,
    notifOpen: false,
  },

  async init() {
    this.applyTheme(this.state.theme);
    this.setupGlobalEvents();
    await this.checkAuth();
  },

  // --- [MEMBER 1: Theme, Toast & Core Router Starter Helpers] ---
  applyTheme(theme) {
    this.state.theme = theme;
    document.documentElement.setAttribute('data-theme', theme);
    localStorage.setItem('stickyflow-theme', theme);

    const sunIcon = document.getElementById('sunIcon');
    const moonIcon = document.getElementById('moonIcon');
    if (sunIcon && moonIcon) {
      sunIcon.style.display = theme === 'dark' ? 'block' : 'none';
      moonIcon.style.display = theme === 'dark' ? 'none' : 'block';
    }

    if (this.state.view === 'analytics' && window.AnalyticsView) {
      window.AnalyticsView.updateTheme?.(theme === 'dark');
    }
  },

  toggleTheme() {
    this.applyTheme(this.state.theme === 'dark' ? 'light' : 'dark');
  },

  showToast(message, isError = false) {
    let toast = document.getElementById('appToast');
    if (!toast) {
      toast = document.createElement('div');
      toast.id = 'appToast';
      toast.className = 'toast';
      document.body.appendChild(toast);
    }
    toast.innerText = message;
    toast.style.display = 'flex';
    toast.style.background = isError ? '#d9534f' : '#1c1e1c';

    clearTimeout(this._toastTimer);
    this._toastTimer = setTimeout(() => {
      toast.style.display = 'none';
    }, 3500);
  },

  showView(viewName) {
    this.state.view = viewName;
    const views = ['auth', 'dashboard', 'board', 'team-invite', 'invitation-review', 'analytics'];
    views.forEach((v) => {
      const el = document.getElementById(`view-${v}`);
      if (el) el.style.display = v === viewName ? 'block' : 'none';
    });

    this.updateHeaderUI();

    if (viewName !== 'board') window.BoardView?.stopMonitor?.();
    if (viewName === 'dashboard') this.loadDashboard();
    if (viewName === 'board' && this.state.activeProjectId) window.BoardView?.load?.(this.state.activeProjectId);
    if (viewName === 'team-invite' && this.state.activeProjectId) window.InvitesView?.load?.(this.state.activeProjectId);
    if (viewName === 'analytics') window.AnalyticsView?.load?.(this.state.activeProjectId);
    if (viewName === 'invitation-review') this.renderInvitationReview();
  },

  updateHeaderUI() {
    const authHeader = document.getElementById('appHeader');
    if (!authHeader) return;

    if (this.state.view === 'auth') {
      authHeader.style.display = 'none';
      return;
    }

    authHeader.style.display = 'flex';
    const userBadge = document.getElementById('userAvatarInitial');
    const userName = document.getElementById('userDisplayName');
    if (userBadge && this.state.user?.name) {
      userBadge.innerText = this.state.user.name.charAt(0).toUpperCase();
      if (userName) userName.innerText = this.state.user.name;
    }

    const backToDashBtn = document.getElementById('backToDashBtn');
    const backToBoardBtn = document.getElementById('backToBoardBtn');
    const boardToolbar = document.getElementById('boardToolbarActions');
    const dashAnalyticsBtn = document.getElementById('dashAnalyticsBtn');

    if (backToDashBtn) {
      backToDashBtn.style.display = ['board', 'analytics', 'team-invite', 'invitation-review'].includes(this.state.view) ? 'inline-flex' : 'none';
    }
    if (backToBoardBtn) {
      backToBoardBtn.style.display = ['team-invite', 'invitation-review', 'analytics'].includes(this.state.view) ? 'inline-flex' : 'none';
    }
    if (boardToolbar) boardToolbar.style.display = this.state.view === 'board' ? 'flex' : 'none';
    if (dashAnalyticsBtn) dashAnalyticsBtn.style.display = this.state.view === 'dashboard' ? 'inline-flex' : 'none';
  },

  setupGlobalEvents() {
    document.getElementById('themeToggleBtn')?.addEventListener('click', () => this.toggleTheme());
    document.getElementById('bellBtn')?.addEventListener('click', (e) => {
      e.stopPropagation();
      this.ringBell();
    });
    document.getElementById('signOutBtn')?.addEventListener('click', () => this.logout());

    document.addEventListener('click', (e) => {
      const dd = document.getElementById('bellDropdown');
      const bell = document.getElementById('bellBtn');
      if (this.state.notifOpen && dd && !dd.contains(e.target) && bell && !bell.contains(e.target)) {
        this.closeNotifDropdown();
      }
    });
  },

  async checkAuth() {
    try {
      const res = await fetch('api/auth.php?action=check');
      const data = await res.json();
      if (data.authenticated && data.user) {
        this.state.user = data.user;
        this.showView('dashboard');
        await this.loadNotifications();
      } else {
        this.showView('auth');
      }
    } catch (err) {
      console.warn('checkAuth starter notice:', err);
      this.showView('auth');
    }
  },

  // TODO (Member 1 / feat/m1-auth): Implement POST api/auth.php?action=logout + ?join= deep-link redirect
  async logout() {
    this.showToast('TODO (Member 1): Wire logout in api/auth.php & app.js (feat/m1-auth)', true);
  },

  // --- [MEMBER 2: Dashboard & Project Portfolio (feat/m2-projects)] ---
  // TODO (Member 2): Implement loadDashboard(), renderProjects(), openProject(id), openNewProjectModal(),
  // closeNewProjectModal(), handleCreateProject(e), and deleteProject(id) against api/projects.php.
  async loadDashboard() {
    const grid = document.getElementById('dashboardProjectsGrid');
    if (grid && !grid.dataset.implemented) {
      console.info('TODO (Member 2 / feat/m2-projects): Load projects from api/projects.php.');
    }
  },

  openProject(projectId) {
    this.state.activeProjectId = projectId;
    this.showView('board');
  },

  openNewProjectModal() {
    const modal = document.getElementById('newProjectModal');
    if (modal) modal.style.display = 'grid';
  },

  closeNewProjectModal() {
    const modal = document.getElementById('newProjectModal');
    if (modal) modal.style.display = 'none';
  },

  async handleCreateProject(e) {
    e.preventDefault();
    this.showToast('TODO (Member 2): Wire POST api/projects.php on feat/m2-projects', true);
  },

  // --- [MEMBER 4: Notification Bell & Invitation Review (feat/m4-team-alerts)] ---
  // TODO (Member 4): Implement loadNotifications(), renderNotifDropdown(), triggerDemoInvitation(),
  // openInvitationReview(), renderInvitationReview(), and respondInvitation(action) against notifications.php & invites.php.
  async loadNotifications() {
    console.info('TODO (Member 4 / feat/m4-team-alerts): Load notifications from api/notifications.php.');
  },

  ringBell() {
    const dd = document.getElementById('bellDropdown');
    if (dd) {
      this.state.notifOpen = !this.state.notifOpen;
      dd.style.display = this.state.notifOpen ? 'block' : 'none';
    }
  },

  closeNotifDropdown() {
    this.state.notifOpen = false;
    const dd = document.getElementById('bellDropdown');
    if (dd) dd.style.display = 'none';
  },

  renderInvitationReview() {
    console.info('TODO (Member 4 / feat/m4-team-alerts): Render invitation review screen.');
  },
};

window.App = App;
window.addEventListener('DOMContentLoaded', () => App.init());
