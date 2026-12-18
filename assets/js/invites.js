/**
 * StickyFlow Team Directory UI Interaction Helper (WP-04 / Member 4)
 * Branch: feat/m4-team-alerts | Spec: docs/work-packages/Member_4_Team_Invitations_And_Notifications.pdf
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
    if (singleBox) singleBox.style.display = isBatch ? 'none' : 'block';
    if (batchBox) batchBox.style.display = isBatch ? 'block' : 'none';
    if (btnSingle) btnSingle.classList.toggle('active', !isBatch);
    if (btnBatch) btnBatch.classList.toggle('active', isBatch);

    if (devName) devName.required = !isBatch;
    if (devEmail) devEmail.required = !isBatch;
    if (batchEmails) batchEmails.required = isBatch;
  },

  setRole(roleTitle) {
    const roleInput = document.getElementById('invDevRole');
    if (roleInput) roleInput.value = roleTitle;
  },

  filterRoster() {
    const q = (document.getElementById('teamSearchInput')?.value || '').trim().toLowerCase();
    document.querySelectorAll('.roster-row').forEach((row) => {
      const text = row.dataset.search || '';
      row.style.display = (!q || text.includes(q)) ? 'flex' : 'none';
    });
  },

  copyJoinLink() {
    const input = document.getElementById('shareJoinLinkInput');
    if (!input) return;
    navigator.clipboard?.writeText(input.value).then(() => {
      const btnText = document.getElementById('copyLinkBtnText');
      if (btnText) btnText.innerText = 'Copied!';
      window.StickyTheme?.showToast('✓ Join link copied to clipboard!');
      setTimeout(() => {
        if (btnText) btnText.innerText = 'Copy Link';
      }, 2000);
    }).catch(() => {
      input.select();
    });
  }
};

window.InvitesView = InvitesView;
