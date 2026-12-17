<?php
// StickyFlow - Step-0 Team Starter SPA Shell (Aligned with SRS v1.2)
// Shared Core is ready (config/database.php, database/, assets/css/style.css, assets/js/vendor/chart.umd.min.js).
// Each team member edits ONLY inside their assigned #view-* / modal block below.

require_once __DIR__ . '/config/database.php';
$authUser = getAuthUser();
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>StickyFlow &bull; Lean &amp; Agile Kanban Workspace</title>

  <!-- Typography: DM Sans & Manrope (falls back cleanly offline) -->
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=DM+Sans:ital,opsz,wght@0,9..40,400..800;1,9..40,400..800&family=Manrope:wght@600;700;800&display=swap" rel="stylesheet">

  <!-- Local Offline Vendor Dependency: Chart.js v4 -->
  <script src="assets/js/vendor/chart.umd.min.js"></script>

  <!-- Shared Design System & Tokens (Light/Dark + Tactile Sticky Notes) -->
  <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
  <div class="app-shell">

    <!-- === [MEMBER 1: Topbar Shell & Navigation Slots] === -->
    <header class="topbar" id="appHeader" style="display: none;">
      <a href="#" class="brand" onclick="App.showView('dashboard'); return false;">
        <div class="brand-mark">
          <span></span>
          <span></span>
          <span></span>
        </div>
        <div>
          <h1>StickyFlow</h1>
          <p>Ideas into action</p>
        </div>
      </a>

      <div class="top-actions" id="topActionsContainer">
        <!-- Member 2 Back to Projects Slot -->
        <button class="button ghost back-projects-button" id="backToDashBtn" style="display: none;" onclick="App.showView('dashboard')">
          <span>&larr; Projects</span>
        </button>

        <!-- Member 3 Back to Board Slot -->
        <button class="button ghost" id="backToBoardBtn" style="display: none;" onclick="App.showView('board')">
          <span>&larr; Board View</span>
        </button>

        <!-- === [MEMBER 3 START: Board Toolbar Actions (#boardToolbarActions)] === -->
        <div id="boardToolbarActions" style="display: none; align-items: center; gap: 8px;">
          <input type="text" class="select-dropdown" placeholder="Search tasks or tags" oninput="BoardView.handleSearch(this.value)">
          <select class="select-dropdown" onchange="BoardView.handlePriorityFilter(this.value)">
            <option value="all">All priorities</option>
            <option value="high">High priority</option>
            <option value="medium">Medium priority</option>
            <option value="low">Low priority</option>
          </select>
          <button class="button ghost" onclick="BoardView.promptAddColumn()">Add column</button>
          <button class="button ghost team-nav-button" onclick="App.showView('team-invite')">
            <span>Team</span>
            <span class="team-badge" id="boardMemberCountBadge">1</span>
          </button>
          <button class="button ghost analytics-nav-button" onclick="App.showView('analytics')">Analytics</button>
          <button class="button primary" onclick="BoardView.openNewTaskModal()">+ New task</button>
        </div>
        <!-- === [MEMBER 3 END] === -->

        <!-- Member 2 Dashboard Analytics Nav -->
        <button class="button ghost" id="dashAnalyticsBtn" onclick="App.showView('analytics')">Analytics</button>

        <!-- === [MEMBER 4 START: Notification Bell & Popover (#bellBtn / #bellDropdown)] === -->
        <div style="position: relative;">
          <button class="bell-button" id="bellBtn" title="Notifications" aria-label="Notifications">
            <span>&#128276;</span>
            <span class="bell-badge" id="bellBadge" style="display: none;">0</span>
          </button>
          <div class="notif-dropdown-menu" id="bellDropdown" style="display: none;">
            <div class="notif-dropdown-header">
              <span>Notifications</span>
              <button type="button" onclick="App.closeNotifDropdown()">&times; Close</button>
            </div>
            <div id="notifDropdownBody">
              <p style="padding:12px; margin:0; font-size:12px; color:var(--muted);">TODO (Member 4): Wire api/notifications.php</p>
            </div>
          </div>
        </div>
        <!-- === [MEMBER 4 END] === -->

        <!-- Member 1 Global Theme & Sign Out -->
        <button class="icon-button" id="themeToggleBtn" title="Toggle color theme" aria-label="Toggle color theme">
          <svg id="sunIcon" style="display: none;" width="19" height="19" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <circle cx="12" cy="12" r="4" stroke-width="2"/>
            <path stroke-linecap="round" stroke-width="2" d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>
          </svg>
          <svg id="moonIcon" width="19" height="19" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20.5 14.2A8 8 0 019.8 3.5 8.5 8.5 0 1020.5 14.2Z"/>
          </svg>
        </button>

        <button class="signout-button" id="signOutBtn" title="Click to Sign out">
          <span id="userAvatarInitial">U</span>
          <span id="userDisplayName" style="color: var(--text);">Guest</span>
        </button>
      </div>
    </header>

    <!-- === [MEMBER 1 START: Authentication View (#view-auth)] === -->
    <!-- Branch: feat/m1-auth | Implement Sign In / Create Workspace tabs, #authForm, show/hide password, #forgotPwdLink -->
    <main id="view-auth" class="auth-screen" style="display: none;">
      <div class="auth-panel">
        <div class="auth-card" style="padding:28px;">
          <h2 id="authFormHeading" style="margin-top:0;">StickyFlow Step-0 Starter Ready</h2>
          <p id="authFormSub" style="color:var(--muted); font-size:13px; line-height:1.5;">
            All Step-0 dependencies (MySQL schema &amp; seed data, <code>config/database.php</code>, <code>style.css</code>, and offline Chart.js) are configured.
            <br><b>Member 1 (<code>feat/m1-auth</code>)</b> builds the login, registration, and <code>#forgotPasswordModal</code> UI inside this <code>#view-auth</code> container.
          </p>
          <div style="display:flex; gap:10px; flex-wrap:wrap; margin-top:16px;">
            <a href="database/setup.php" class="button primary" target="_blank">Run 1-Click DB Installer &amp; Seed</a>
            <button type="button" class="button ghost" onclick="App.toggleTheme()">Test Theme Toggle</button>
            <button type="button" class="button ghost" onclick="App.showView('dashboard')">Preview Shell Topbar</button>
          </div>
        </div>
      </div>
    </main>
    <!-- === [MEMBER 1 END] === -->

    <!-- === [MEMBER 2 START: Workspace Dashboard (#view-dashboard)] === -->
    <!-- Branch: feat/m2-projects | Implement KPI summary (#dashProjCount, #dashTaskCount) & #dashboardProjectsGrid -->
    <main id="view-dashboard" class="dashboard-main main-wrap" style="display: none;">
      <section class="board-heading dashboard-heading">
        <div>
          <h2>Workspace Dashboard</h2>
          <p>TODO (Member 2 / <code>feat/m2-projects</code>): Wire <code>#dashboardProjectsGrid</code> to <code>api/projects.php</code>.</p>
        </div>
        <div class="board-summary">
          <div><strong id="dashProjCount">0</strong><span>Projects</span></div>
          <div><strong id="dashTaskCount">0</strong><span>Total Tasks</span></div>
        </div>
      </section>
      <section class="projects-grid" id="dashboardProjectsGrid"></section>
    </main>
    <!-- === [MEMBER 2 END] === -->

    <!-- === [MEMBER 3 START: Kanban Board View (#view-board)] === -->
    <!-- Branch: feat/m3-kanban | Render #kanbanColumnsContainer via assets/js/board.js -->
    <main id="view-board" class="board-main" style="display: none;">
      <section class="workspace-header">
        <div class="workspace-header-inner">
          <div>
            <h2 id="boardProjectTitle">Kanban Board</h2>
            <p id="boardProjectDesc">Kanban workflow board and sticky note cards.</p>
          </div>
          <div class="workspace-meta">
            <span>Project Manager: <b id="boardProjectManager">&mdash;</b></span>
          </div>
        </div>
      </section>
      <div class="kanban-board-container">
        <div class="board" id="kanbanColumnsContainer"></div>
      </div>
    </main>
    <!-- === [MEMBER 3 END] === -->

    <!-- === [MEMBER 4 START: Team Directory & Invitation Review] === -->
    <!-- Branch: feat/m4-team-alerts | Render #teamInviteContent (invites.js) & #invitationReviewContainer (app.js) -->
    <main id="view-team-invite" class="main-wrap" style="display: none;">
      <div id="teamInviteContent">
        <p style="color:var(--muted);">TODO (Member 4 / <code>feat/m4-team-alerts</code>): Render team directory &amp; invite forms inside <code>#teamInviteContent</code>.</p>
      </div>
    </main>

    <main id="view-invitation-review" class="main-wrap" style="display: none;">
      <div class="invitation-review-wrap" id="invitationReviewContainer">
        <p style="color:var(--muted);">TODO (Member 4 / <code>feat/m4-team-alerts</code>): Render Accept/Reject invitation screen inside <code>#invitationReviewContainer</code>.</p>
      </div>
    </main>
    <!-- === [MEMBER 4 END] === -->

    <!-- === [MEMBER 5 START: Flow Analytics (#view-analytics)] === -->
    <!-- Branch: feat/m5-analytics | Render #analyticsContent & Chart.js canvases via assets/js/analytics.js -->
    <main id="view-analytics" class="main-wrap" style="display: none;">
      <div id="analyticsContent">
        <p style="color:var(--muted);">TODO (Member 5 / <code>feat/m5-analytics</code>): Render KPI ribbon &amp; Chart.js visualizations inside <code>#analyticsContent</code>.</p>
      </div>
    </main>
    <!-- === [MEMBER 5 END] === -->

    <!-- === [MEMBER 2 MODAL: #newProjectModal] === -->
    <div class="modal-backdrop" id="newProjectModal" style="display: none;">
      <div class="modal-card">
        <div class="modal-header">
          <h3>Create New Project (TODO Member 2)</h3>
          <button type="button" class="modal-close-btn" onclick="App.closeNewProjectModal()">&times;</button>
        </div>
        <form onsubmit="App.handleCreateProject(event)">
          <input type="text" id="newProjTitle" placeholder="Project Title" required style="width:100%; margin-bottom:10px; padding:10px;">
          <textarea id="newProjDesc" placeholder="Description" style="width:100%; margin-bottom:10px; padding:10px;"></textarea>
          <input type="date" id="newProjDueDate" style="width:100%; margin-bottom:14px; padding:10px;">
          <button type="submit" class="button primary">Create Board</button>
        </form>
      </div>
    </div>

    <!-- === [MEMBER 3 MODAL: #taskModal] === -->
    <div class="modal-backdrop" id="taskModal" style="display: none;">
      <div class="modal-card">
        <div class="modal-header">
          <h3 id="taskModalTitle">Sticky Note Task</h3>
          <button type="button" class="modal-close-btn" onclick="BoardView.closeTaskModal()">&times;</button>
        </div>
        <form onsubmit="BoardView.handleSaveTask(event)">
          <input type="hidden" id="taskFormId">
          <input type="text" id="taskFormTitle" placeholder="Task Title" required style="width:100%; margin-bottom:10px; padding:10px;">
          <input type="number" step="0.05" min="0.05" id="taskFormEstimatedHours" placeholder="Estimated Hours (e.g. 10)" style="width:100%; margin-bottom:14px; padding:10px;">
          <div style="display:flex; gap:8px; justify-content:flex-end;">
            <button type="button" id="taskDeleteBtn" class="button ghost" onclick="BoardView.handleDeleteCurrentTask()">Delete</button>
            <button type="submit" class="button primary">Save Note</button>
          </div>
        </form>
      </div>
    </div>

    <!-- === [MEMBER 1 MODAL: #forgotPasswordModal (FR-003)] === -->
    <div class="modal-backdrop" id="forgotPasswordModal" style="display: none;">
      <div class="modal-card" style="max-width: 440px;">
        <div class="modal-header">
          <h3>Password Recovery (TODO Member 1)</h3>
          <button type="button" class="modal-close-btn" onclick="document.getElementById('forgotPasswordModal').style.display='none'">&times;</button>
        </div>
        <p style="font-size:13px; color:var(--muted);">TODO (Member 1 / <code>feat/m1-auth</code>): Wire <code>#forgotPasswordForm</code> to <code>POST api/auth.php?action=forgot_password</code>.</p>
      </div>
    </div>

  </div>

  <!-- Module Script Load Order (Maintained by Shared Core) -->
  <script src="assets/js/board.js"></script>
  <script src="assets/js/invites.js"></script>
  <script src="assets/js/analytics.js"></script>
  <script src="assets/js/app.js"></script>
</body>
</html>
