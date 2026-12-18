/**
 * StickyFlow Team Directory & Custom Sub-Team UI Helper (WP-04 / Member 4)
 * Pure DOM helpers for Single/Batch toggle, role-chip fill, sub-team template presets,
 * roster live search, and join link copy.
 */

const InvitesView = {
  setMode(mode) {
    const isBatch = mode === 'batch';
    const actionInput = document.getElementById('inviteFormAction');
    const singleBox = document.getElementById('inviteSingleFields');
    const batchBox = document.getElementById('inviteBatchFields');
    const btnSingle = document.getElementById('modeBtnSingle');
    const btnBatch = document.getElementById('modeBtnBatch');
    const devName = document.getElementById('invDevName');
    const devEmail = document.getElementById('invDevEmail');
    const batchEmails = document.getElementById('invBatchEmails');

    if (actionInput) actionInput.value = isBatch ? 'invite_batch' : 'invite_single';
    if (singleBox) singleBox.style.display = isBatch ? 'none' : 'flex';
    if (batchBox) batchBox.style.display = isBatch ? 'block' : 'none';
    if (btnSingle) btnSingle.classList.toggle('active', !isBatch);
    if (btnBatch) btnBatch.classList.toggle('active', isBatch);

    if (devName) devName.required = !isBatch;
    if (devEmail) devEmail.required = !isBatch;
    if (batchEmails) batchEmails.required = isBatch;
  },

  setRole(roleTitle, btnEl = null) {
    const roleInput = document.getElementById('invDevRole');
    if (roleInput) roleInput.value = roleTitle;
    document.querySelectorAll('.role-chip-btn').forEach((chip) => {
      chip.classList.toggle('selected', chip === btnEl || chip.innerText.includes(roleTitle));
    });
  },

  fillSubTeamTemplate(name, desc, color) {
    const nameInput = document.getElementById('newSubTeamName');
    const descInput = document.getElementById('newSubTeamDesc');
    const colorInput = document.getElementById('newSubTeamColor');
    if (nameInput) {
      nameInput.value = name;
      nameInput.focus();
    }
    if (descInput && desc) {
      descInput.value = desc;
    }
    if (colorInput && color) {
      colorInput.value = color;
    }
    document.querySelectorAll('.subteam-template-chip').forEach((chip) => {
      chip.classList.toggle('selected', chip.dataset.template === name);
    });
  },

  filterRoster() {
    const q = (document.getElementById('teamSearchInput')?.value || '').trim().toLowerCase();
    const subFilter = document.getElementById('teamSubTeamFilter')?.value || 'all';
    document.querySelectorAll('.roster-item').forEach((row) => {
      const text = row.dataset.search || '';
      const rowSub = row.dataset.subteam || 'general';
      const matchesText = !q || text.includes(q);
      const matchesSub = subFilter === 'all' || rowSub === subFilter;
      row.style.display = (matchesText && matchesSub) ? 'flex' : 'none';
    });
  },

  copyJoinLink() {
    const input = document.getElementById('shareJoinLinkInput');
    const btn = document.getElementById('copyJoinLinkBtn');
    const btnText = document.getElementById('copyLinkBtnText');
    if (!input) return;

    const markCopied = () => {
      if (btn) btn.classList.add('copied');
      if (btnText) btnText.innerText = 'Copied!';
      window.StickyTheme?.showToast('Join link copied to clipboard');
      setTimeout(() => {
        if (btn) btn.classList.remove('copied');
        if (btnText) btnText.innerText = 'Copy Link';
      }, 2000);
    };

    navigator.clipboard?.writeText(input.value).then(markCopied).catch(() => {
      input.select();
      document.execCommand?.('copy');
      markCopied();
    });
  }
};

window.InvitesView = InvitesView;
