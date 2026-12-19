<?php
/**
 * Shared Left-Panel Editorial Showcase for login.php and register.php (WP-01 / Member 1)
 * Styled identically to stickyflow-plain-js (1) including floating showcase orbs & tactile sticky previews.
 */
?>
<section class="auth-showcase">
  <div class="auth-showcase-top">
    <a href="login.php" class="brand">
      <div class="brand-mark"><span class="brand-note-1"></span><span class="brand-note-2"></span><span class="brand-note-3"></span></div>
      <div>
        <h1>StickyFlow</h1>
        <p>Ideas into action</p>
      </div>
    </a>
    <button type="button" class="auth-theme" id="themeToggleBtn" data-action="toggle-theme" title="Toggle color theme" aria-label="Toggle color theme">
      <svg id="sunIcon" class="icon-sun" style="display: none;" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>
      </svg>
      <svg id="moonIcon" class="icon-moon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M20.5 14.2A8 8 0 0 1 9.8 3.5 8.5 8.5 0 1 0 20.5 14.2Z"/>
      </svg>
    </button>
  </div>

  <div class="auth-message">
    <span class="auth-eyebrow">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 3 1.6 4.4L18 9l-4.4 1.6L12 15l-1.6-4.4L6 9l4.4-1.6Z"/></svg>
      Your calm corner for getting things done
    </span>
    <h2>Turn scattered thoughts into <em>clear progress.</em></h2>
    <p>A simple, visual workspace that helps your team focus on what matters and move ideas forward.</p>
  </div>

  <div class="auth-board-preview" aria-hidden="true">
    <div class="preview-column preview-column-one">
      <div class="preview-heading"><span></span>TO DO <b>2</b></div>
      <div class="preview-note preview-yellow">
        <small>HIGH PRIORITY</small>
        <strong>Define visual direction</strong>
        <p>Explore a warmer, more tactile feel.</p>
        <div><i></i><i></i></div>
      </div>
      <div class="preview-note preview-pink">
        <small>MEDIUM</small>
        <strong>Plan launch campaign</strong>
        <div><i></i></div>
      </div>
    </div>
    <div class="preview-column preview-column-two">
      <div class="preview-heading"><span></span>IN PROGRESS <b>1</b></div>
      <div class="preview-note preview-blue">
        <small>50% WIP LOCK</small>
        <strong>Build board interactions</strong>
        <p>Locked by Sarah Chen &bull; 4.8h / 5h limit</p>
        <div><i></i><i></i></div>
      </div>
    </div>
  </div>

  <p class="auth-quote">&ldquo;Finally, a task board that feels as good as it works.&rdquo;</p>
  <div class="showcase-orb orb-one"></div>
  <div class="showcase-orb orb-two"></div>
</section>
