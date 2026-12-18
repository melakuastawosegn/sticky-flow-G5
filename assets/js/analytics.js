/**
 * StickyFlow Lean & Agile Flow Analytics Chart Controller (WP-05 / Member 5)
 * Branch: feat/m5-analytics | Spec: docs/work-packages/Member_5_Lean_Flow_Analytics_And_Reporting.pdf
 *
 * Pure Client-Side Offline Chart.js Rendering using inline PHP window.ANALYTICS_DATA (Zero REST API).
 * TODO (Member 5): Render Burndown, CFD, Aging & Workload Chart.js instances on canvas targets,
 * react cleanly to Light/Dark theme switches in updateTheme(), resolve blocker #SF-104, and export JSON.
 */

const AnalyticsView = {
  tab: 'burndown',
  charts: { burndown: null, cfd: null, aging: null, workload: null },

  init() {
    if (!window.ANALYTICS_DATA) {
      console.info('TODO (Member 5 / feat/m5-analytics): Populate window.ANALYTICS_DATA from analytics.php.');
      return;
    }
    this.renderCurrentChart();
  },

  switchTab(tabName) {
    this.tab = tabName;
    document.querySelectorAll('.tab-btn[data-tab]').forEach((btn) => {
      btn.classList.toggle('active', btn.dataset.tab === tabName);
    });
    document.querySelectorAll('.analytics-tab-pane').forEach((pane) => {
      pane.style.display = pane.id === `tabPane-${tabName}` ? 'block' : 'none';
    });
    this.renderCurrentChart();
  },

  updateTheme() {
    this.renderCurrentChart();
  },

  renderCurrentChart() {
    if (typeof Chart === 'undefined' || !window.ANALYTICS_DATA) return;
    // TODO (Member 5): Instantiate Chart.js v4 for this.tab (burndown | cfd | aging | workload)
  },

  exportReport() {
    if (!window.ANALYTICS_DATA) {
      window.StickyTheme?.showToast('TODO (Member 5): Wire analytics.php metrics before exporting.', true);
      return;
    }
    const blob = new Blob([JSON.stringify(window.ANALYTICS_DATA, null, 2)], { type: 'application/json' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = 'stickyflow-flow-report.json';
    a.click();
    URL.revokeObjectURL(a.href);
  }
};

window.AnalyticsView = AnalyticsView;
window.addEventListener('DOMContentLoaded', () => AnalyticsView.init());
