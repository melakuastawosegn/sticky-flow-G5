/**
 * StickyFlow Kanban Board UI Interaction Helper (WP-03 / Member 3)
 * Pure DOM + Native Form Submission (Zero REST API / Zero fetch() calls).
 * Matches stickyflow-plain-js (1) feel: interactive checklist items, color swatches,
 * instant search clear & live filter, HTML5 drag/drop, and WIP 50% lock feedback.
 */

const BoardView = {
  draggedTaskId: null,
  subtasks: [],

  filterDom() {
    const searchInput = document.getElementById('boardSearchInput');
    const clearBtn = document.getElementById('clearSearchBtn');
    const query = (searchInput?.value || '').trim().toLowerCase();
    const priority = document.getElementById('boardPrioritySelect')?.value || 'all';

    if (clearBtn) clearBtn.style.display = query ? 'inline-flex' : 'none';

    document.querySelectorAll('.kanban-column').forEach((col) => {
      let visibleCount = 0;
      col.querySelectorAll('.sticky-card').forEach((card) => {
        const text = card.dataset.search || '';
        const cardPrio = card.dataset.priority || 'medium';
        const show = (!query || text.includes(query)) && (priority === 'all' || cardPrio === priority);
        card.style.display = show ? 'block' : 'none';
        if (show) visibleCount++;
      });
      const countBadge = col.querySelector('.column-count');
      if (countBadge) countBadge.innerText = visibleCount;
    });
  },

  clearSearch() {
    const searchInput = document.getElementById('boardSearchInput');
    if (searchInput) {
      searchInput.value = '';
      this.filterDom();
      searchInput.focus();
    }
  },

  handleDragStart(e, cardEl) {
    if (cardEl.dataset.lockedForUser === '1') {
      e.preventDefault();
      const owner = cardEl.dataset.lockedOwner || 'the assignee';
      window.StickyTheme?.showToast(`Locked in In Progress by ${owner}. Only they or PM can move before 50%.`, true);
      return;
    }
    this.draggedTaskId = cardEl.dataset.taskId;
    cardEl.classList.add('is-dragging');
    e.dataTransfer.setData('text/plain', String(this.draggedTaskId));
    e.dataTransfer.effectAllowed = 'move';
  },

  handleDragEnd(e) {
    e.currentTarget.classList.remove('is-dragging');
    document.querySelectorAll('.card-list').forEach((c) => c.classList.remove('drag-over'));
  },

  handleDragOver(e) {
    e.preventDefault();
    e.dataTransfer.dropEffect = 'move';
    e.currentTarget.classList.add('drag-over');
  },

  handleDragLeave(e) {
    if (!e.currentTarget.contains(e.relatedTarget)) {
      e.currentTarget.classList.remove('drag-over');
    }
  },

  handleDrop(e, targetColumnId) {
    e.preventDefault();
    e.currentTarget.classList.remove('drag-over');

    const taskId = this.draggedTaskId || e.dataTransfer.getData('text/plain');
    this.draggedTaskId = null;
    if (!taskId) return;

    const card = document.querySelector(`.sticky-card[data-task-id="${taskId}"]`);
    if (card && card.dataset.lockedForUser === '1') {
      const owner = card.dataset.lockedOwner || 'the assignee';
      window.StickyTheme?.showToast(`Locked by ${owner}.`, true);
      return;
    }

    const parentCol = card?.closest('.kanban-column');
    if (parentCol && Number(parentCol.dataset.columnId) === Number(targetColumnId)) {
      return;
    }

    document.getElementById('moveTaskId').value = taskId;
    document.getElementById('moveTargetColId').value = targetColumnId;
    document.getElementById('moveTaskForm').submit();
  },

  openAddColumnModal() {
    const modal = document.getElementById('addColumnModal');
    if (modal) {
      modal.style.display = 'grid';
      setTimeout(() => document.getElementById('newColumnTitle')?.focus(), 20);
    }
  },

  setColorRadio(color) {
    document.querySelectorAll('input[name="color"]').forEach((r) => {
      r.checked = r.value === (color || 'yellow');
    });
  },

  syncSubtasksJson() {
    const hidden = document.getElementById('taskFormSubtasksJson');
    if (hidden) hidden.value = JSON.stringify(this.subtasks);
  },

  renderSubtasks() {
    const container = document.getElementById('subtask-list');
    if (!container) return;

    const itemsHtml = this.subtasks.map((st, idx) => `
      <div class="subtask">
        <label>
          <input type="checkbox" data-sub-idx="${idx}" ${st.done ? 'checked' : ''} />
          <span>${this.escapeHtml(st.text)}</span>
        </label>
        <button type="button" data-remove-idx="${idx}" aria-label="Remove ${this.escapeHtml(st.text)}">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m6 6 12 12M18 6 6 18"/></svg>
        </button>
      </div>
    `).join('');

    container.innerHTML = `
      ${itemsHtml}
      <div class="subtask-add">
        <input type="text" id="new-subtask-input" placeholder="Add a checklist item" />
        <button type="button" id="add-subtask-btn" disabled>Add</button>
      </div>
    `;

    container.querySelectorAll('[data-sub-idx]').forEach((cb) => {
      cb.addEventListener('change', () => {
        const idx = Number(cb.dataset.subIdx);
        if (this.subtasks[idx]) {
          this.subtasks[idx].done = cb.checked;
          this.syncSubtasksJson();
          this.renderSubtasks();
        }
      });
    });

    container.querySelectorAll('[data-remove-idx]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const idx = Number(btn.dataset.removeIdx);
        this.subtasks.splice(idx, 1);
        this.syncSubtasksJson();
        this.renderSubtasks();
      });
    });

    const subInput = document.getElementById('new-subtask-input');
    const subBtn = document.getElementById('add-subtask-btn');
    const addSubtask = () => {
      const val = (subInput?.value || '').trim();
      if (!val) return;
      this.subtasks.push({ text: val, done: false });
      this.syncSubtasksJson();
      this.renderSubtasks();
      document.getElementById('new-subtask-input')?.focus();
    };

    if (subInput && subBtn) {
      subInput.addEventListener('input', () => {
        subBtn.disabled = !subInput.value.trim();
      });
      subInput.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
          e.preventDefault();
          addSubtask();
        }
      });
      subBtn.addEventListener('click', addSubtask);
    }

    this.syncSubtasksJson();
  },

  openNewTaskModal(defaultColumnId = null) {
    document.getElementById('taskModalKicker').innerText = 'New note';
    document.getElementById('taskModalTitle').innerText = 'Capture a new task';
    document.getElementById('taskFormId').value = '';
    document.getElementById('taskFormTitle').value = '';
    document.getElementById('taskFormDesc').value = '';
    document.getElementById('taskFormPriority').value = 'medium';
    const subSel = document.getElementById('taskFormSubTeam');
    const subFallback = document.getElementById('taskFormSubTeamFallback');
    if (subSel) {
      subSel.disabled = false;
      const defVal = subSel.dataset.defaultSubteam || '0';
      const hasDef = Array.from(subSel.options).some((opt) => opt.value === defVal);
      subSel.value = hasDef ? defVal : '0';
      if (subFallback) subFallback.value = subSel.value;
    }
    this.setColorRadio('yellow');
    document.getElementById('taskFormDueDate').value = '';
    document.getElementById('taskFormEstimatedHours').value = '';
    document.getElementById('taskFormTags').value = '';
    this.subtasks = [];
    this.renderSubtasks();

    const colSelect = document.getElementById('taskFormColumn');
    if (defaultColumnId && colSelect) {
      colSelect.value = String(defaultColumnId);
    } else if (colSelect && colSelect.options.length > 0) {
      colSelect.selectedIndex = 0;
    }
    const colFallback = document.getElementById('taskFormColumnFallback');
    if (colFallback && colSelect) colFallback.value = colSelect.value;

    colSelect.disabled = false;
    document.getElementById('taskFormEstimatedHours').readOnly = false;
    document.getElementById('taskModalLockInfo').style.display = 'none';
    document.getElementById('taskModalDeleteTrigger').style.display = 'none';
    document.getElementById('taskModalFooterSpacer').style.display = 'inline';
    document.getElementById('taskModal').style.display = 'grid';
    setTimeout(() => document.getElementById('taskFormTitle')?.focus(), 20);
  },

  openEditTaskModal(cardEl) {
    if (!cardEl || !cardEl.dataset.task) return;
    const task = JSON.parse(cardEl.dataset.task);

    document.getElementById('taskModalKicker').innerText = 'Task details';
    document.getElementById('taskModalTitle').innerText = 'Edit your task';
    document.getElementById('taskFormId').value = task.id;
    document.getElementById('taskFormTitle').value = task.title || '';
    document.getElementById('taskFormDesc').value = task.description || '';
    document.getElementById('taskFormColumn').value = String(task.column_id);
    const colFallback = document.getElementById('taskFormColumnFallback');
    if (colFallback) colFallback.value = String(task.column_id);
    document.getElementById('taskFormPriority').value = task.priority || 'medium';
    const subSel = document.getElementById('taskFormSubTeam');
    const subFallback = document.getElementById('taskFormSubTeamFallback');
    if (subSel) {
      const subVal = task.sub_team_id != null ? String(task.sub_team_id) : '0';
      const hasSub = Array.from(subSel.options).some((opt) => opt.value === subVal);
      subSel.value = hasSub ? subVal : '0';
      if (subFallback) subFallback.value = subVal;
      subSel.disabled = Boolean(task.column_stage === 'in_progress' && task.locked_by_name && task.is_locked_for_user);
    }
    this.setColorRadio(task.color || 'yellow');
    document.getElementById('taskFormDueDate').value = task.due_date || '';
    document.getElementById('taskFormEstimatedHours').value = task.estimated_hours ?? '';
    document.getElementById('taskFormTags').value = task.tags || '';

    this.subtasks = (task.subtasks || []).map((s) => ({ text: s.text, done: Boolean(s.done) }));
    this.renderSubtasks();

    const lockBanner = document.getElementById('taskModalLockInfo');
    const colSelect = document.getElementById('taskFormColumn');
    const estInput = document.getElementById('taskFormEstimatedHours');
    const delTrigger = document.getElementById('taskModalDeleteTrigger');
    const spacer = document.getElementById('taskModalFooterSpacer');
    document.getElementById('taskDeleteId').value = task.id;

    if (task.column_stage === 'in_progress' && task.locked_by_name) {
      lockBanner.style.display = 'block';
      lockBanner.className = 'task-modal-lock-info field full ' + (task.is_locked_for_user ? 'locked' : (task.lock_state === 'warning' ? 'warning' : 'self'));
      if (task.is_locked_for_user) {
        lockBanner.innerText = `🔒 Locked in In Progress by ${task.locked_by_name}. Only ${task.locked_by_name} or the PM can move or delete it before the 50% time limit expires.`;
        colSelect.disabled = true;
        estInput.readOnly = true;
        delTrigger.style.display = 'none';
        spacer.style.display = 'inline';
      } else {
        const limitText = task.lock_limit_hours ? `50% WIP limit: ${task.lock_limit_hours}h` : 'No timeout set';
        lockBanner.innerText = task.lock_state === 'warning'
          ? `⚠️ Warning: ${task.elapsed_hours}h / ${task.lock_limit_hours}h elapsed! Move to "To do" to reset timer & unlock, or it will force-return in ~${task.remaining_lock_hours}h.`
          : `🔒 Locked by ${task.locked_by_name} (${limitText}). Moving back to "To do" resets the clock and unlocks for the team.`;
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
    setTimeout(() => document.getElementById('taskFormTitle')?.focus(), 20);
  },

  deleteCurrentTask() {
    if (!confirm('Delete this sticky note permanently?')) return;
    document.getElementById('taskDeleteForm').submit();
  },

  escapeHtml(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }
};

window.BoardView = BoardView;
