<?php
/**
 * StickyFlow Shared Footer, Flash Toast Renderer & Global Theme/Bell Script
 */
$flash = getFlash();
$isErrorFlash = (($flash['type'] ?? '') === 'error');
$hideTopbar = $hideTopbar ?? false;
$toastClass = 'toast';
if ($isErrorFlash) {
    $toastClass = 'toast toast-error';
}
?>
<?php if (!$hideTopbar): ?>
  </div>
<?php endif; ?>
    <?php if ($flash): ?>
      <div id="appToast" class="<?= $toastClass ?>" role="status" style="display:flex;">
        <span>
          <?php if ($isErrorFlash): ?>
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>
          <?php else: ?>
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 4 4L19 6"/></svg>
          <?php endif; ?>
        </span>
        <?= e($flash['message']) ?>
      </div>
    <?php else: ?>
      <div id="appToast" class="toast" role="status" style="display:none;"></div>
    <?php endif; ?>
  <script src="assets/js/theme.js"></script>
</body>
</html>
