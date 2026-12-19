// StickyFlow Team Directory & Sub-Team UI Helpers

function setInviteMode(mode) {
  var isBatch = mode === 'batch';
  var actionInput = document.getElementById('inviteFormAction');
  var singleBox = document.getElementById('inviteSingleFields');
  var batchBox = document.getElementById('inviteBatchFields');
  var btnSingle = document.getElementById('modeBtnSingle');
  var btnBatch = document.getElementById('modeBtnBatch');
  var devName = document.getElementById('invDevName');
  var devEmail = document.getElementById('invDevEmail');
  var batchEmails = document.getElementById('invBatchEmails');

  if (actionInput) {
    actionInput.value = isBatch ? 'invite_batch' : 'invite_single';
  }
  if (singleBox) {
    singleBox.style.display = isBatch ? 'none' : 'flex';
  }
  if (batchBox) {
    batchBox.style.display = isBatch ? 'block' : 'none';
  }
  if (btnSingle) {
    btnSingle.classList.toggle('active', !isBatch);
  }
  if (btnBatch) {
    btnBatch.classList.toggle('active', isBatch);
  }
  if (devName) {
    devName.required = !isBatch;
  }
  if (devEmail) {
    devEmail.required = !isBatch;
  }
  if (batchEmails) {
    batchEmails.required = isBatch;
  }
}

function setInviteRole(roleTitle, btnEl) {
  var roleInput = document.getElementById('invDevRole');
  if (roleInput) {
    roleInput.value = roleTitle;
  }
  var chips = document.querySelectorAll('.role-chip-btn');
  for (var i = 0; i < chips.length; i++) {
    var chip = chips[i];
    if (chip.classList.contains('subteam-template-chip')) {
      continue;
    }
    var selected = (chip === btnEl) || (chip.innerText.indexOf(roleTitle) !== -1);
    chip.classList.toggle('selected', selected);
  }
}

function fillSubTeamTemplate(name, desc, color) {
  var nameInput = document.getElementById('newSubTeamName');
  var descInput = document.getElementById('newSubTeamDesc');
  var colorInput = document.getElementById('newSubTeamColor');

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

  var templateChips = document.querySelectorAll('.subteam-template-chip');
  for (var i = 0; i < templateChips.length; i++) {
    var chip = templateChips[i];
    chip.classList.toggle('selected', chip.dataset.template === name);
  }
}

function filterTeamRoster() {
  var searchEl = document.getElementById('teamSearchInput');
  var subFilterEl = document.getElementById('teamSubTeamFilter');
  var query = searchEl ? searchEl.value.trim().toLowerCase() : '';
  var subFilter = subFilterEl ? subFilterEl.value : 'all';

  var rows = document.querySelectorAll('.roster-item');
  for (var i = 0; i < rows.length; i++) {
    var row = rows[i];
    var text = row.dataset.search || '';
    var rowSub = row.dataset.subteam || 'general';
    var matchesText = (query === '') || (text.indexOf(query) !== -1);
    var matchesSub = (subFilter === 'all') || (rowSub === subFilter);
    row.style.display = (matchesText && matchesSub) ? 'flex' : 'none';
  }
}

function copyJoinLink() {
  var input = document.getElementById('shareJoinLinkInput');
  var btn = document.getElementById('copyJoinLinkBtn');
  var btnText = document.getElementById('copyLinkBtnText');
  if (!input) {
    return;
  }

  function markCopied() {
    if (btn) {
      btn.classList.add('copied');
    }
    if (btnText) {
      btnText.innerText = 'Copied!';
    }
    if (window.StickyTheme) {
      window.StickyTheme.showToast('Join link copied to clipboard');
    }
    setTimeout(function () {
      if (btn) {
        btn.classList.remove('copied');
      }
      if (btnText) {
        btnText.innerText = 'Copy Link';
      }
    }, 2000);
  }

  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(input.value).then(markCopied, function () {
      input.select();
      document.execCommand('copy');
      markCopied();
    });
  } else {
    input.select();
    document.execCommand('copy');
    markCopied();
  }
}

window.InvitesView = {
  setMode: setInviteMode,
  setRole: setInviteRole,
  fillSubTeamTemplate: fillSubTeamTemplate,
  filterRoster: filterTeamRoster,
  copyJoinLink: copyJoinLink
};
