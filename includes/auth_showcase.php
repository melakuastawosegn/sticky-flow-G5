<?php
/**
 * Shared Left-Panel Showcase Markup for login.php and register.php (WP-01 / Member 1)
 */
?>
<section class="auth-showcase">
  <div class="auth-showcase-top">
    <a href="login.php" class="brand" style="text-decoration:none;color:inherit;">
      <div class="brand-mark"><span></span><span></span><span></span></div>
      <div>
        <h1>StickyFlow</h1>
        <p>Ideas into action</p>
      </div>
    </a>
    <button type="button" class="auth-theme" id="themeToggleBtn" title="Toggle color theme" aria-label="Toggle color theme">
      <svg id="sunIcon" style="display: none;" width="18" height="18" fill="none" viewBox="0 0 24 24" stroke="currentColor">
        <circle cx="12" cy="12" r="4" stroke-width="2"/>
        <path stroke-linecap="round" stroke-width="2" d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>
      </svg>
      <svg id="moonIcon" width="18" height="18" fill="none" viewBox="0 0 24 24" stroke="currentColor">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20.5 14.2A8 8 0 019.8 3.5 8.5 8.5 0 1020.5 14.2Z"/>
      </svg>
    </button>
  </div>

  <div class="auth-message">
    <div class="auth-eyebrow">
      <svg width="13" height="13" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
      <span>Lean &amp; Agile Sticky Workspace</span>
    </div>
    <h2>Turn scattered notes into <em>focused</em> execution.</h2>
    <p>Organize sprint work on tactile Kanban boards with 50% WIP ownership locks, instant search filters, and live flow analytics.</p>
  </div>

  <div class="auth-board-preview" aria-hidden="true">
    <div class="preview-column">
      <div class="preview-heading"><span></span>TO DO <b>2</b></div>
      <div class="preview-note preview-yellow">
        <small>HIGH PRIORITY</small>
        <strong>Design tactile sticky tokens</strong>
        <p>Warm editorial paper hues with subtle rotations.</p>
        <div><i></i><i></i></div>
      </div>
      <div class="preview-note preview-pink">
        <small>MEDIUM</small>
        <strong>Prepare Sprint 1 Demo</strong>
        <p>Seed sample boards &amp; team roster.</p>
      </div>
    </div>
    <div class="preview-column preview-column-two">
      <div class="preview-heading"><span></span>IN PROGRESS <b>1</b></div>
      <div class="preview-note preview-blue">
        <small>50% WIP LOCK</small>
        <strong>Cumulative Flow Area Chart</strong>
        <p>Locked by Sarah Chen &bull; 4.8h / 5h limit</p>
        <div><i></i><i></i></div>
      </div>
    </div>
  </div>

  <p class="auth-quote">&ldquo;Clarity in motion &mdash; every sticky note owns its lane.&rdquo;</p>
</section>
