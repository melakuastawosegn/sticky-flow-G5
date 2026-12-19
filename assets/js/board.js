// StickyFlow Kanban Board Interaction Helpers (Search, Drag & Drop, Checklist, Task Modal)

var currentDraggedTaskId = null;
var modalSubtasks = [];

function escapeCardHtml(str) {
  var text = '';
  if (str !== null && str !== undefined) {
    text = String(str);
  }
  text = text.replace(/&/g, '&amp;');
  text = text.replace(/</g, '&lt;');
  text = text.replace(/>/g, '&gt;');
  text = text.replace(/"/g, '&quot;');
  return text;
}

function findCardByTaskId(taskId) {
  var cards = document.querySelectorAll('.sticky-card');
  for (var i = 0; i < cards.length; i++) {
    if (String(cards[i].dataset.taskId) === String(taskId)) {
      return cards[i];
    }
  }
  return null;
}

function filterBoardTasks() {
  var searchInput = document.getElementById('boardSearchInput');
  var clearBtn = document.getElementById('clearSearchBtn');
  var prioritySelect = document.getElementById('boardPrioritySelect');

  var query = '';
  if (searchInput) {
    query = searchInput.value.trim().toLowerCase();
  }

  var priority = 'all';
  if (prioritySelect) {
    priority = prioritySelect.value;
  }

  if (clearBtn) {
    if (query !== '') {
      clearBtn.style.display = 'inline-flex';
    } else {
      clearBtn.style.display = 'none';
    }
  }

  var columns = document.querySelectorAll('.kanban-column');
  for (var i = 0; i < columns.length; i++) {
    var col = columns[i];
    var visibleCount = 0;
    var cards = col.querySelectorAll('.sticky-card');

    for (var j = 0; j < cards.length; j++) {
      var card = cards[j];
      var text = card.dataset.search || '';
      var cardPriority = card.dataset.priority || 'medium';
      var matchesSearch = (query === '') || (text.indexOf(query) !== -1);
      var matchesPriority = (priority === 'all') || (cardPriority === priority);

      if (matchesSearch && matchesPriority) {
        card.style.display = 'block';
        visibleCount++;
      } else {
        card.style.display = 'none';
      }
    }

    var countBadge = col.querySelector('.column-count');
    if (countBadge) {
      countBadge.innerText = visibleCount;
    }
  }
}

function clearBoardSearch() {
  var searchInput = document.getElementById('boardSearchInput');
  if (searchInput) {
    searchInput.value = '';
    filterBoardTasks();
    searchInput.focus();
  }
}

function handleCardDragStart(e, cardEl) {
  if (cardEl.dataset.lockedForUser === '1') {
    e.preventDefault();
    var owner = cardEl.dataset.lockedOwner || 'the assignee';
    if (window.StickyTheme) {
      window.StickyTheme.showToast('Locked in In Progress by ' + owner + '. Only they, Leader, or PM can move before 50%.', true);
    }
    return;
  }

  currentDraggedTaskId = cardEl.dataset.taskId;
  cardEl.classList.add('is-dragging');
  e.dataTransfer.setData('text/plain', String(currentDraggedTaskId));
  e.dataTransfer.effectAllowed = 'move';
}

function handleCardDragEnd(e) {
  e.currentTarget.classList.remove('is-dragging');
  var lists = document.querySelectorAll('.card-list');
  for (var i = 0; i < lists.length; i++) {
    lists[i].classList.remove('drag-over');
  }
}

function handleColumnDragOver(e) {
  e.preventDefault();
  e.dataTransfer.dropEffect = 'move';
  e.currentTarget.classList.add('drag-over');
}

function handleColumnDragLeave(e) {
  if (!e.currentTarget.contains(e.relatedTarget)) {
    e.currentTarget.classList.remove('drag-over');
  }
}

function handleColumnDrop(e, targetColumnId) {
  e.preventDefault();
  e.currentTarget.classList.remove('drag-over');

  var taskId = currentDraggedTaskId;
  if (!taskId && e.dataTransfer) {
    taskId = e.dataTransfer.getData('text/plain');
  }
  currentDraggedTaskId = null;
  if (!taskId) {
    return;
  }

  var card = findCardByTaskId(taskId);
  if (card && card.dataset.lockedForUser === '1') {
    var owner = card.dataset.lockedOwner || 'the assignee';
    if (window.StickyTheme) {
      window.StickyTheme.showToast('Locked by ' + owner + '.', true);
    }
    return;
  }

  var parentCol = null;
  if (card && card.parentElement) {
    var node = card.parentElement;
    while (node && !node.classList.contains('kanban-column')) {
      node = node.parentElement;
    }
    parentCol = node;
  }
  if (parentCol && Number(parentCol.dataset.columnId) === Number(targetColumnId)) {
    return;
  }

  document.getElementById('moveTaskId').value = taskId;
  document.getElementById('moveTargetColId').value = targetColumnId;
  document.getElementById('moveTaskForm').submit();
}

function openAddColumnModal() {
  var modal = document.getElementById('addColumnModal');
  if (modal) {
    modal.style.display = 'grid';
    setTimeout(function () {
      var input = document.getElementById('newColumnTitle');
      if (input) {
        input.focus();
      }
    }, 20);
  }
}

function setCardColorRadio(color) {
  var radios = document.querySelectorAll('.color-options input');
  var targetColor = color || 'yellow';
  for (var i = 0; i < radios.length; i++) {
    radios[i].checked = (radios[i].value === targetColor);
  }
}

function syncSubtasksJson() {
  var hidden = document.getElementById('taskFormSubtasksJson');
  if (hidden) {
    hidden.value = JSON.stringify(modalSubtasks);
  }
}

function renderSubtasksList() {
  var container = document.getElementById('subtask-list');
  if (!container) {
    return;
  }

  var html = '';
  for (var i = 0; i < modalSubtasks.length; i++) {
    var st = modalSubtasks[i];
    var checkedAttr = '';
    if (st.done) {
      checkedAttr = 'checked';
    }
    var safeText = escapeCardHtml(st.text);
    html += '<div class="subtask">'
      + '<label><input type="checkbox" class="subtask-checkbox" data-sub-idx="' + i + '" ' + checkedAttr + ' /><span>' + safeText + '</span></label>'
      + '<button type="button" class="subtask-remove-btn" data-remove-idx="' + i + '" aria-label="Remove ' + safeText + '">'
      + '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m6 6 12 12M18 6 6 18"/></svg>'
      + '</button></div>';
  }

  html += '<div class="subtask-add">'
    + '<input type="text" id="new-subtask-input" placeholder="Add a checklist item" />'
    + '<button type="button" id="add-subtask-btn" disabled>Add</button>'
    + '</div>';

  container.innerHTML = html;

  var checkboxes = container.querySelectorAll('.subtask-checkbox');
  for (var j = 0; j < checkboxes.length; j++) {
    checkboxes[j].addEventListener('change', function () {
      var idx = Number(this.dataset.subIdx);
      if (modalSubtasks[idx]) {
        modalSubtasks[idx].done = this.checked;
        syncSubtasksJson();
        renderSubtasksList();
      }
    });
  }

  var removeBtns = container.querySelectorAll('.subtask-remove-btn');
  for (var k = 0; k < removeBtns.length; k++) {
    removeBtns[k].addEventListener('click', function () {
      var idx = Number(this.dataset.removeIdx);
      modalSubtasks.splice(idx, 1);
      syncSubtasksJson();
      renderSubtasksList();
    });
  }

  var subInput = document.getElementById('new-subtask-input');
  var subBtn = document.getElementById('add-subtask-btn');

  function addNewSubtaskItem() {
    if (!subInput) {
      return;
    }
    var val = subInput.value.trim();
    if (!val) {
      return;
    }
    modalSubtasks.push({ text: val, done: false });
    syncSubtasksJson();
    renderSubtasksList();
    var nextInput = document.getElementById('new-subtask-input');
    if (nextInput) {
      nextInput.focus();
    }
  }

  if (subInput && subBtn) {
    subInput.addEventListener('input', function () {
      subBtn.disabled = (subInput.value.trim() === '');
    });
    subInput.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') {
        e.preventDefault();
        addNewSubtaskItem();
      }
    });
    subBtn.addEventListener('click', addNewSubtaskItem);
  }

  syncSubtasksJson();
}

function selectOptionIfPresent(selectEl, valueToSelect) {
  if (!selectEl) {
    return;
  }
  for (var i = 0; i < selectEl.options.length; i++) {
    if (selectEl.options[i].value === valueToSelect) {
      selectEl.value = valueToSelect;
      return;
    }
  }
  if (selectEl.options.length > 0) {
    selectEl.selectedIndex = 0;
  }
}

function openNewTaskModal(defaultColumnId) {
  document.getElementById('taskModalKicker').innerText = 'New note';
  document.getElementById('taskModalTitle').innerText = 'Capture a new task';
  document.getElementById('taskFormId').value = '';
  document.getElementById('taskFormTitle').value = '';
  document.getElementById('taskFormDesc').value = '';
  document.getElementById('taskFormPriority').value = 'medium';

  var subSel = document.getElementById('taskFormSubTeam');
  var subFallback = document.getElementById('taskFormSubTeamFallback');
  if (subSel) {
    subSel.disabled = false;
    var defaultSub = subSel.dataset.defaultSubteam || '0';
    selectOptionIfPresent(subSel, defaultSub);
    if (subFallback) {
      subFallback.value = subSel.value;
    }
  }

  setCardColorRadio('yellow');
  document.getElementById('taskFormDueDate').value = '';
  document.getElementById('taskFormEstimatedHours').value = '';
  document.getElementById('taskFormTags').value = '';

  modalSubtasks = [];
  renderSubtasksList();

  var colSelect = document.getElementById('taskFormColumn');
  if (defaultColumnId && colSelect) {
    colSelect.value = String(defaultColumnId);
  } else if (colSelect && colSelect.options.length > 0) {
    colSelect.selectedIndex = 0;
  }

  var colFallback = document.getElementById('taskFormColumnFallback');
  if (colFallback && colSelect) {
    colFallback.value = colSelect.value;
  }

  if (colSelect) {
    colSelect.disabled = false;
  }
  document.getElementById('taskFormEstimatedHours').readOnly = false;
  document.getElementById('taskModalLockInfo').style.display = 'none';
  document.getElementById('taskModalDeleteTrigger').style.display = 'none';
  document.getElementById('taskModalFooterSpacer').style.display = 'inline';
  document.getElementById('taskModal').style.display = 'grid';

  setTimeout(function () {
    var titleEl = document.getElementById('taskFormTitle');
    if (titleEl) {
      titleEl.focus();
    }
  }, 20);
}

function openEditTaskModal(cardEl) {
  if (!cardEl || !cardEl.dataset.task) {
    return;
  }
  var task = JSON.parse(cardEl.dataset.task);

  document.getElementById('taskModalKicker').innerText = 'Task details';
  document.getElementById('taskModalTitle').innerText = 'Edit your task';
  document.getElementById('taskFormId').value = task.id;
  document.getElementById('taskFormTitle').value = task.title || '';
  document.getElementById('taskFormDesc').value = task.description || '';
  document.getElementById('taskFormColumn').value = String(task.column_id);

  var colFallback = document.getElementById('taskFormColumnFallback');
  if (colFallback) {
    colFallback.value = String(task.column_id);
  }

  document.getElementById('taskFormPriority').value = task.priority || 'medium';

  var subSel = document.getElementById('taskFormSubTeam');
  var subFallback = document.getElementById('taskFormSubTeamFallback');
  if (subSel) {
    var subVal = '0';
    if (task.sub_team_id !== null && task.sub_team_id !== undefined) {
      subVal = String(task.sub_team_id);
    }
    selectOptionIfPresent(subSel, subVal);
    if (subFallback) {
      subFallback.value = subVal;
    }
    if (task.column_stage === 'in_progress' && task.locked_by_name && task.is_locked_for_user) {
      subSel.disabled = true;
    } else {
      subSel.disabled = false;
    }
  }

  setCardColorRadio(task.color || 'yellow');
  document.getElementById('taskFormDueDate').value = task.due_date || '';

  var estValue = '';
  if (task.estimated_hours !== null && task.estimated_hours !== undefined) {
    estValue = task.estimated_hours;
  }
  document.getElementById('taskFormEstimatedHours').value = estValue;
  document.getElementById('taskFormTags').value = task.tags || '';

  modalSubtasks = [];
  var existingSubtasks = task.subtasks || [];
  for (var i = 0; i < existingSubtasks.length; i++) {
    modalSubtasks.push({ text: existingSubtasks[i].text, done: Boolean(existingSubtasks[i].done) });
  }
  renderSubtasksList();

  var lockBanner = document.getElementById('taskModalLockInfo');
  var colSelect = document.getElementById('taskFormColumn');
  var estInput = document.getElementById('taskFormEstimatedHours');
  var delTrigger = document.getElementById('taskModalDeleteTrigger');
  var spacer = document.getElementById('taskModalFooterSpacer');
  document.getElementById('taskDeleteId').value = task.id;

  if (task.column_stage === 'in_progress' && task.locked_by_name) {
    lockBanner.style.display = 'block';
    if (task.is_locked_for_user) {
      lockBanner.className = 'task-modal-lock-info field full locked';
      lockBanner.innerText = 'Locked in In Progress by ' + task.locked_by_name + '. Only ' + task.locked_by_name + ', Sub-Team Leader, or PM can move or delete it before the 50% time limit expires.';
      colSelect.disabled = true;
      estInput.readOnly = true;
      delTrigger.style.display = 'none';
      spacer.style.display = 'inline';
    } else {
      var limitText = 'No timeout set';
      if (task.lock_limit_hours) {
        limitText = '50% WIP limit: ' + task.lock_limit_hours + 'h';
      }
      if (task.lock_state === 'warning') {
        lockBanner.className = 'task-modal-lock-info field full warning';
        lockBanner.innerText = 'Warning: ' + task.elapsed_hours + 'h / ' + task.lock_limit_hours + 'h elapsed! Move to "To do" to reset timer & unlock, or it will force-return in ~' + task.remaining_lock_hours + 'h.';
      } else {
        lockBanner.className = 'task-modal-lock-info field full self';
        lockBanner.innerText = 'Locked by ' + task.locked_by_name + ' (' + limitText + '). Moving back to "To do" resets the clock and unlocks for the team.';
      }
      colSelect.disabled = false;
      estInput.readOnly = false;
      delTrigger.style.display = 'inline-flex';
      spacer.style.display = 'none';
    }
  } else {
    lockBanner.style.display = 'none';
    colSelect.disabled = false;
    estInput.readOnly = false;
    delTrigger.style.display = 'inline-flex';
    spacer.style.display = 'none';
  }

  document.getElementById('taskModal').style.display = 'grid';
  setTimeout(function () {
    var titleEl = document.getElementById('taskFormTitle');
    if (titleEl) {
      titleEl.focus();
    }
  }, 20);
}

function deleteCurrentTask() {
  if (!confirm('Delete this sticky note permanently?')) {
    return;
  }
  document.getElementById('taskDeleteForm').submit();
}

window.BoardView = {
  filterDom: filterBoardTasks,
  clearSearch: clearBoardSearch,
  handleDragStart: handleCardDragStart,
  handleDragEnd: handleCardDragEnd,
  handleDragOver: handleColumnDragOver,
  handleDragLeave: handleColumnDragLeave,
  handleDrop: handleColumnDrop,
  openAddColumnModal: openAddColumnModal,
  openNewTaskModal: openNewTaskModal,
  openEditTaskModal: openEditTaskModal,
  deleteCurrentTask: deleteCurrentTask
};
