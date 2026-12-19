// StickyFlow Lean & Agile Analytics Chart Controller (Vanilla JS + Chart.js)

var analyticsTab = 'burndown';
var analyticsTimeframe = 14;
var analyticsCharts = {
  burndown: null,
  cfd: null,
  aging: null,
  workload: null
};

function getAnalyticsChartTheme() {
  var isDark = document.body.classList.contains('dark-mode');
  if (isDark) {
    return {
      textColor: '#9ca69f',
      gridColor: 'rgba(255, 255, 255, 0.08)',
      tooltipBg: '#222925',
      tooltipText: '#f2f4ef',
      primaryLine: '#74b99d',
      primaryFill: 'rgba(116, 185, 157, 0.12)',
      idealLine: '#6b7280'
    };
  }
  return {
    textColor: '#777b75',
    gridColor: 'rgba(0, 0, 0, 0.05)',
    tooltipBg: '#1c1e1c',
    tooltipText: '#ffffff',
    primaryLine: '#235c47',
    primaryFill: 'rgba(35, 92, 71, 0.08)',
    idealLine: '#9ca3af'
  };
}

function destroyExistingCharts() {
  var keys = ['burndown', 'cfd', 'aging', 'workload'];
  for (var i = 0; i < keys.length; i++) {
    var k = keys[i];
    if (analyticsCharts[k]) {
      analyticsCharts[k].destroy();
      analyticsCharts[k] = null;
    }
  }
}

function renderCurrentAnalyticsChart() {
  if (typeof Chart === 'undefined' || !window.ANALYTICS_DATA) {
    return;
  }
  var data = window.ANALYTICS_DATA;
  var t = getAnalyticsChartTheme();
  destroyExistingCharts();

  if (analyticsTab === 'burndown') {
    var burndownCanvas = document.getElementById('burndownChartCanvas');
    if (!burndownCanvas) {
      return;
    }
    analyticsCharts.burndown = new Chart(burndownCanvas, {
      type: 'line',
      data: {
        labels: data.burndown.labels,
        datasets: [
          {
            label: 'Ideal Pace',
            data: data.burndown.ideal,
            borderColor: t.idealLine,
            borderDash: [5, 5],
            borderWidth: 2,
            pointRadius: 0,
            fill: false,
            tension: 0
          },
          {
            label: 'Actual Remaining Sticky Notes',
            data: data.burndown.actual,
            borderColor: t.primaryLine,
            backgroundColor: t.primaryFill,
            borderWidth: 3,
            pointBackgroundColor: t.primaryLine,
            pointRadius: 4,
            fill: true,
            tension: 0.25
          }
        ]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
          legend: { display: false },
          tooltip: { backgroundColor: t.tooltipBg, titleColor: t.tooltipText, bodyColor: t.tooltipText }
        },
        scales: {
          y: { beginAtZero: true, ticks: { precision: 0, color: t.textColor }, grid: { color: t.gridColor } },
          x: { ticks: { color: t.textColor }, grid: { display: false } }
        }
      }
    });
  } else if (analyticsTab === 'cfd') {
    var cfdCanvas = document.getElementById('cfdChartCanvas');
    if (!cfdCanvas) {
      return;
    }
    var backlogList = data.cfd.backlog || [0];
    var maxScope = 1;
    for (var i = 0; i < backlogList.length; i++) {
      if (backlogList[i] > maxScope) {
        maxScope = backlogList[i];
      }
    }
    analyticsCharts.cfd = new Chart(cfdCanvas, {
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
          y: { beginAtZero: true, suggestedMax: maxScope + 1, ticks: { stepSize: 1, color: t.textColor }, grid: { color: t.gridColor } },
          x: { ticks: { color: t.textColor }, grid: { display: false } }
        }
      }
    });
  } else if (analyticsTab === 'aging') {
    var agingCanvas = document.getElementById('agingChartCanvas');
    if (!agingCanvas) {
      return;
    }
    analyticsCharts.aging = new Chart(agingCanvas, {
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
          y: { beginAtZero: true, ticks: { stepSize: 1, color: t.textColor }, grid: { color: t.gridColor } },
          x: { ticks: { color: t.textColor }, grid: { display: false } }
        }
      }
    });
  } else if (analyticsTab === 'workload') {
    var workloadCanvas = document.getElementById('workloadChartCanvas');
    if (!workloadCanvas) {
      return;
    }
    analyticsCharts.workload = new Chart(workloadCanvas, {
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
        plugins: { legend: { position: 'top', labels: { color: t.textColor } } },
        scales: {
          y: { beginAtZero: true, ticks: { stepSize: 1, color: t.textColor }, grid: { color: t.gridColor } },
          x: { ticks: { color: t.textColor }, grid: { display: false } }
        }
      }
    });
  }
}

function switchAnalyticsTab(tabName) {
  analyticsTab = tabName;
  var tabBtns = document.querySelectorAll('.tab-btn');
  for (var i = 0; i < tabBtns.length; i++) {
    if (tabBtns[i].dataset.tab === tabName) {
      tabBtns[i].classList.add('active');
    } else {
      tabBtns[i].classList.remove('active');
    }
  }
  var panes = document.querySelectorAll('.analytics-tab-pane');
  for (var j = 0; j < panes.length; j++) {
    if (panes[j].id === 'tabPane-' + tabName) {
      panes[j].style.display = 'block';
    } else {
      panes[j].style.display = 'none';
    }
  }
  renderCurrentAnalyticsChart();
}

function switchAnalyticsTimeframe(days) {
  var data = window.ANALYTICS_DATA;
  var key = String(days);
  if (!data || !data.timeframes || !data.timeframes[key]) {
    return;
  }

  var tfPayload = data.timeframes[key];
  analyticsTimeframe = Number(days);
  data.timeframe = Number(days);
  data.burndown = tfPayload.burndown;
  data.cfd = tfPayload.cfd;

  var timeBtns = document.querySelectorAll('.time-btn');
  for (var i = 0; i < timeBtns.length; i++) {
    if (Number(timeBtns[i].dataset.timeframe) === Number(days)) {
      timeBtns[i].classList.add('active');
    } else {
      timeBtns[i].classList.remove('active');
    }
  }

  var sub = document.getElementById('burndownSubtitle');
  if (sub) {
    sub.innerText = 'Ideal task burn line vs actual remaining sticky notes across ' + days + ' sprint days';
  }
  var paceBadge = document.getElementById('burndownPaceBadge');
  if (paceBadge && tfPayload.burndown.pace_label) {
    paceBadge.innerText = tfPayload.burndown.pace_label;
  }
  var projRelease = document.getElementById('burndownProjectedRelease');
  if (projRelease) {
    projRelease.innerText = tfPayload.burndown.projected_release;
  }
  var velEl = document.getElementById('burndownVelocity');
  if (velEl) {
    velEl.innerText = tfPayload.burndown.velocity;
  }
  var boardSel = document.getElementById('analyticsBoardSelect');
  if (boardSel) {
    boardSel.dataset.timeframe = String(days);
  }

  if (window.history && window.history.replaceState) {
    var url = new URL(window.location.href);
    url.searchParams.set('timeframe', String(days));
    window.history.replaceState({}, '', url.toString());
  }

  renderCurrentAnalyticsChart();
}

function changeAnalyticsFilters() {
  var boardSel = document.getElementById('analyticsBoardSelect');
  var subSel = document.getElementById('analyticsSubTeamSelect');
  var projectId = '';
  var subTeam = 'all';
  var tf = String(analyticsTimeframe || 14);

  if (boardSel) {
    projectId = boardSel.value;
    if (boardSel.dataset.timeframe) {
      tf = boardSel.dataset.timeframe;
    }
  }
  if (subSel) {
    subTeam = subSel.value;
  }

  window.location.href = 'analytics.php?project_id=' + encodeURIComponent(projectId)
    + '&timeframe=' + encodeURIComponent(tf)
    + '&sub_team=' + encodeURIComponent(subTeam);
}

function togglePmNoteEdit() {
  var display = document.getElementById('pmNoteDisplay');
  var form = document.getElementById('pmNoteEditForm');
  if (!display || !form) {
    return;
  }
  if (form.style.display === 'block') {
    form.style.display = 'none';
    display.style.display = 'block';
  } else {
    form.style.display = 'block';
    display.style.display = 'none';
    var input = document.getElementById('pmNoteInput');
    if (input) {
      input.focus();
    }
  }
}

function updateAnalyticsChartTheme() {
  renderCurrentAnalyticsChart();
}

function exportAnalyticsReport() {
  var data = window.ANALYTICS_DATA;
  if (!data) {
    return;
  }
  var reportData = {
    project: data.project_title,
    manager: data.manager_name,
    timeframeDays: analyticsTimeframe,
    exportedAt: new Date().toISOString(),
    kpis: data.kpis,
    distribution: data.distribution,
    burndown: data.burndown,
    aging: data.aging,
    workload: data.workload,
    pmNote: data.pm_note || ''
  };
  var blob = new Blob([JSON.stringify(reportData, null, 2)], { type: 'application/json' });
  var url = URL.createObjectURL(blob);
  var a = document.createElement('a');
  a.href = url;
  a.download = 'stickyflow-flow-report-' + (data.project_id || 'board') + '.json';
  a.click();
  URL.revokeObjectURL(url);
  if (window.StickyTheme) {
    window.StickyTheme.showToast('Flow Analytics report exported successfully!');
  }
}

function initAnalyticsCharts() {
  if (!window.ANALYTICS_DATA) {
    return;
  }
  analyticsTimeframe = Number(window.ANALYTICS_DATA.timeframe || 14);
  if (window.ANALYTICS_DATA.initial_tab) {
    switchAnalyticsTab(window.ANALYTICS_DATA.initial_tab);
    return;
  }
  renderCurrentAnalyticsChart();
}

window.AnalyticsView = {
  switchTab: switchAnalyticsTab,
  switchTimeframe: switchAnalyticsTimeframe,
  changeFilters: changeAnalyticsFilters,
  togglePmNoteEdit: togglePmNoteEdit,
  updateTheme: updateAnalyticsChartTheme,
  exportReport: exportAnalyticsReport
};

window.addEventListener('DOMContentLoaded', initAnalyticsCharts);
