<?php
/**
 * StickyFlow Shared Footer, Flash Toast Renderer & Global Theme/Bell Script
 */
$flash = getFlash();
?>
    <?php if ($flash): ?>
      <div id="appToast" class="toast" role="status" style="display:flex; background:<?= ($flash['type'] ?? '') === 'error' ? '#d9534f' : '#1c1e1c' ?>;">
        <?= e($flash['message']) ?>
      </div>
    <?php else: ?>
      <div id="appToast" class="toast" role="status" style="display:none;"></div>
    <?php endif; ?>
  </div>
  <script src="assets/js/theme.js"></script>
</body>
</html>
