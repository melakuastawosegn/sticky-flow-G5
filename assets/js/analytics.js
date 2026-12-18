/**
 * StickyFlow Lean & Agile Flow Analytics Chart Controller (WP-05 / Member 5)
 * Pure Client-Side Chart.js Rendering using inline PHP-injected window.ANALYTICS_DATA (Zero REST API).
 * Supports <200ms tab & timeframe switching (NFR-002), live Light/Dark re-skinning (NFR-006),
 * real MySQL data visualization, PM Note editing, and JSON report download (FR-020).
 */

const AnalyticsView = {
  tab: 'burndown',
  timeframe: 14,
  charts: { burndown: null, cfd: null, aging: null, workload: null },

  init() {
    if (!window.ANALYTICS_DATA) return;
    this.timeframe = Number(window.ANALYTICS_DATA.timeframe || 14);
    if (window.ANALYTICS_DATA.initial_tab) {
      this.switchTab(window.ANALYTICS_DATA.initial_tab);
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

  switchTimeframe(days) {
    const data = window.ANALYTICS_DATA;
    const key = String(days);
    if (!data || !data.timeframes || !data.timeframes[key]) return;

    const tfPayload = data.timeframes[key];
    this.timeframe = Number(days);
    data.timeframe = Number(days);
    data.burndown = tfPayload.burndown;
    data.cfd = tfPayload.cfd;

    document.querySelectorAll('.time-btn[data-timeframe]').forEach((btn) => {
      btn.classList.toggle('active', Number(btn.dataset.timeframe) === Number(days));
    });

    const sub = document.getElementById('burndownSubtitle');
    if (sub) {
      sub.innerText = `Ideal task burn line vs actual remaining sticky notes across ${days} sprint days`;
    }
    const paceBadge = document.getElementById('burndownPaceBadge');
    if (paceBadge && tfPayload.burndown.pace_label) {
      paceBadge.innerText = tfPayload.burndown.pace_label;
    }
    const projRelease = document.getElementById('burndownProjectedRelease');
    if (projRelease) {
      projRelease.innerText = tfPayload.burndown.projected_release;
    }
    const velEl = document.getElementById('burndownVelocity');
    if (velEl) {
      velEl.innerText = tfPayload.burndown.velocity;
    }
    const boardSel = document.getElementById('analyticsBoardSelect');
    if (boardSel) {
      boardSel.dataset.timeframe = String(days);
    }

    if (window.history && window.history.replaceState) {
      const url = new URL(window.location.href);
      url.searchParams.set('timeframe', String(days));
      window.history.replaceState({}, '', url.toString());
    }

    this.renderCurrentChart();
  },

  togglePmNoteEdit() {
    const display = document.getElementById('pmNoteDisplay');
    const form = document.getElementById('pmNoteEditForm');
    if (!display || !form) return;
    const editing = form.style.display === 'block';
    form.style.display = editing ? 'none' : 'block';
    display.style.display = editing ? 'block' : 'none';
    if (!editing) {
      document.getElementById('pmNoteInput')?.focus();
    }
  },

  updateTheme() {
    this.renderCurrentChart();
  },

  getChartTheme() {
    const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
    return {
      textColor: isDark ? '#9ca69f' : '#777b75',
      gridColor: isDark ? 'rgba(255, 255, 255, 0.08)' : 'rgba(0, 0, 0, 0.05)',
      tooltipBg: isDark ? '#222925' : '#1c1e1c',
      tooltipText: isDark ? '#f2f4ef' : '#ffffff',
      primaryLine: isDark ? '#74b99d' : '#235c47',
      primaryFill: isDark ? 'rgba(116, 185, 157, 0.12)' : 'rgba(35, 92, 71, 0.08)',
      idealLine: isDark ? '#6b7280' : '#9ca3af',
    };
  },

  renderCurrentChart() {
    if (typeof Chart === 'undefined' || !window.ANALYTICS_DATA) return;
    const data = window.ANALYTICS_DATA;
    const t = this.getChartTheme();

    Object.keys(this.charts).forEach((k) => {
      if (this.charts[k]) {
        this.charts[k].destroy();
        this.charts[k] = null;
      }
    });

    if (this.tab === 'burndown') {
      const canvas = document.getElementById('burndownChartCanvas');
      if (!canvas) return;
      this.charts.burndown = new Chart(canvas, {
        type: 'line',
        data: {
          labels: data.burndown.labels,
          datasets: [
            { label: 'Ideal Pace', data: data.burndown.ideal, borderColor: t.idealLine, borderDash: [5, 5], borderWidth: 2, pointRadius: 0, fill: false, tension: 0 },
            { label: 'Actual Remaining Sticky Notes', data: data.burndown.actual, borderColor: t.primaryLine, backgroundColor: t.primaryFill, borderWidth: 3, pointBackgroundColor: t.primaryLine, pointRadius: 4, fill: true, tension: 0.25 }
          ]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: { legend: { display: false }, tooltip: { backgroundColor: t.tooltipBg, titleColor: t.tooltipText, bodyColor: t.tooltipText } },
          scales: {
            y: { beginAtZero: true, ticks: { precision: 0, color: t.textColor, font: { family: 'DM Sans' } }, grid: { color: t.gridColor } },
            x: { ticks: { color: t.textColor, font: { family: 'DM Sans' } }, grid: { display: false } }
          }
        }
      });
    } else if (this.tab === 'cfd') {
      const canvas = document.getElementById('cfdChartCanvas');
      if (!canvas) return;
      const maxScope = Math.max(1, ...(data.cfd.backlog || [0]));
      this.charts.cfd = new Chart(canvas, {
        type: 'line',
        data: {
          labels: data.cfd.labels,
          datasets: [
            { label: 'Done', data: data.cfd.done, backgroundColor: 'rgba(92, 169, 128, 0.82)', borderColor: '#5ca980', fill: true, pointRadius: 0 },
            { label: 'Code Review', data: data.cfd.review, backgroundColor: 'rgba(165, 117, 202, 0.75)', borderColor: '#a575ca', fill: true, pointRadius: 0 },
            { label: 'In Progress', data: data.cfd.progress, backgroundColor: 'rgba(87, 149, 214, 0.75)', borderColor: '#5795d6', fill: true, pointRadius: 0 },
            { label: 'Backlog', data: data.cfd.backlog, backgroundColor: 'rgba(238, 175, 72, 0.65)', borderColor: '#eeaf48', fill: true, pointRadius: 0 }
          ]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: { legend: { display: false }, tooltip: { mode: 'index', intersect: false } },
          scales: {
            y: { beginAtZero: true, suggestedMax: maxScope + 1, ticks: { stepSize: 1, color: t.textColor, font: { family: 'DM Sans' } }, grid: { color: t.gridColor } },
            x: { ticks: { color: t.textColor, font: { family: 'DM Sans' } }, grid: { display: false } }
          }
        }
      });
    } else if (this.tab === 'aging') {
      const canvas = document.getElementById('agingChartCanvas');
      if (!canvas) return;
      this.charts.aging = new Chart(canvas, {
        type: 'bar',
        data: {
          labels: data.aging.labels,
          datasets: [{
            label: 'Active WIP Notes',
            data: data.aging.data,
            backgroundColor: ['#5ca980', '#5795d6', '#eeaf48', '#d9534f'],
            borderRadius: 8
          }]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: { legend: { display: false } },
          scales: {
            y: { beginAtZero: true, ticks: { stepSize: 1, color: t.textColor, font: { family: 'DM Sans' } }, grid: { color: t.gridColor } },
            x: { ticks: { color: t.textColor, font: { family: 'DM Sans' } }, grid: { display: false } }
          }
        }
      });
    } else if (this.tab === 'workload') {
      const canvas = document.getElementById('workloadChartCanvas');
      if (!canvas) return;
      this.charts.workload = new Chart(canvas, {
        type: 'bar',
        data: {
          labels: data.workload.labels,
          datasets: [
            { label: 'Active WIP Cards', data: data.workload.active, backgroundColor: '#5795d6', borderRadius: 6 },
            { label: 'Completed Throughput', data: data.workload.completed, backgroundColor: t.primaryLine, borderRadius: 6 }
          ]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: { legend: { position: 'top', labels: { color: t.textColor, font: { family: 'DM Sans', weight: 'bold' } } } },
          scales: {
            y: { beginAtZero: true, ticks: { stepSize: 1, color: t.textColor, font: { family: 'DM Sans' } }, grid: { color: t.gridColor } },
            x: { ticks: { color: t.textColor, font: { family: 'DM Sans' } }, grid: { display: false } }
          }
        }
      });
    }
  },

  exportReport() {
    const data = window.ANALYTICS_DATA;
    if (!data) return;
    const reportData = {
      project: data.project_title,
      manager: data.manager_name,
      timeframeDays: this.timeframe,
      exportedAt: new Date().toISOString(),
      kpis: data.kpis,
      distribution: data.distribution,
      burndown: data.burndown,
      aging: data.aging,
      workload: data.workload,
      pmNote: data.pm_note || ''
    };
    const blob = new Blob([JSON.stringify(reportData, null, 2)], { type: 'application/json' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `stickyflow-flow-report-${data.project_id || 'board'}.json`;
    a.click();
    URL.revokeObjectURL(url);
    window.StickyTheme?.showToast('Flow Analytics report exported successfully!');
  }
};

window.AnalyticsView = AnalyticsView;
window.addEventListener('DOMContentLoaded', () => AnalyticsView.init());
