/**
 * StickyFlow Kanban Board UI Interaction Helper (WP-03 / Member 3)
 * Pure DOM + Native Form Submission (Zero REST API / Zero fetch() calls).
 * Handles instant client-side Search/Priority DOM filtering (<200ms, NFR-002),
 * HTML5 drag-and-drop -> hidden POST form submission, Add Column & Task Modal helpers.
 */

const BoardView = {
  draggedTaskId: null,

  filterDom() {
    const query = (document.getElementById('boardSearchInput')?.value || '').trim().toLowerCase();
    const priority = document.getElementById('boardPrioritySelect')?.value || 'all';

    document.querySelectorAll('.kanban-column').forEach((col) => {
      let visibleCount = 0;
      col.querySelectorAll('.sticky-card').forEach((card) => {
        const text = card.dataset.search || '';
        const cardPrio = card.dataset.priority || 'medium';
        const matchQuery = !query || text.includes(query);
        const matchPrio = priority === 'all' || cardPrio === priority;
        const show = matchQuery && matchPrio;
        card.style.display = show ? 'flex' : 'none';
        if (show) visibleCount++;
      });
      const countBadge = col.querySelector('.column-count');
      if (countBadge) countBadge.innerText = visibleCount;
    });
  },

  handleDragStart(e, cardEl) {
    if (cardEl.dataset.lockedForUser === '1') {
      e.preventDefault();
      const owner = cardEl.dataset.lockedOwner || 'the assignee';
      window.StickyTheme?.showToast(`🔒 Locked in In Progress by ${owner}. Only they or the PM can move it before 50% of estimated time.`, true);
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
    e.currentTarget.classList.remove('drag-over');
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
      window.StickyTheme?.showToast(`🔒 Locked by ${owner}.`, true);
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
    if (modal) modal.style.display = 'flex';
  },

  openNewTaskModal(defaultColumnId = null) {
    document.getElementById('taskModalTitle').innerText = 'Create Sticky Note';
    document.getElementById('taskFormId').value = '';
    document.getElementById('taskFormTitle').value = '';
    document.getElementById('taskFormDesc').value = '';
    document.getElementById('taskFormPriority').value = 'medium';
    document.getElementById('taskFormColor').value = 'yellow';
    document.getElementById('taskFormDueDate').value = '';
    document.getElementById('taskFormEstimatedHours').value = '';
    document.getElementById('taskFormTags').value = '';
    document.getElementById('taskFormSubtasksText').value = '';
    document.getElementById('taskSubtaskToggleList').innerHTML = '';

    const colSelect = document.getElementById('taskFormColumn');
    if (defaultColumnId && colSelect) {
      colSelect.value = String(defaultColumnId);
    } else if (colSelect && colSelect.options.length > 0) {
      colSelect.selectedIndex = 0;
    }
    colSelect.disabled = false;
    document.getElementById('taskFormEstimatedHours').readOnly = false;
    document.getElementById('taskModalLockInfo').style.display = 'none';
    document.getElementById('taskDeleteForm').style.display = 'none';
    document.getElementById('taskModal').style.display = 'flex';
  },

  openEditTaskModal(cardEl) {
    if (!cardEl || !cardEl.dataset.task) return;
    const task = JSON.parse(cardEl.dataset.task);

    document.getElementById('taskModalTitle').innerText = 'Edit Sticky Note';
    document.getElementById('taskFormId').value = task.id;
    document.getElementById('taskFormTitle').value = task.title || '';
    document.getElementById('taskFormDesc').value = task.description || '';
    document.getElementById('taskFormColumn').value = String(task.column_id);
    const colFallback = document.getElementById('taskFormColumnFallback');
    if (colFallback) colFallback.value = String(task.column_id);
    document.getElementById('taskFormPriority').value = task.priority || 'medium';
    document.getElementById('taskFormColor').value = task.color || 'yellow';
    document.getElementById('taskFormDueDate').value = task.due_date || '';
    document.getElementById('taskFormEstimatedHours').value = task.estimated_hours ?? '';
    document.getElementById('taskFormTags').value = task.tags || '';

    const subtasks = task.subtasks || [];
    document.getElementById('taskFormSubtasksText').value = subtasks.map((s) => s.text).join('\n');

    const toggleWrap = document.getElementById('taskSubtaskToggleList');
    if (subtasks.length > 0) {
      toggleWrap.innerHTML = '<div style="font-size:11px;font-weight:700;margin-bottom:6px;color:var(--muted);">Quick Check Subtasks:</div>' +
        subtasks.map((s) => `
          <label style="display:flex;align-items:center;gap:8px;font-size:12px;margin-bottom:4px;cursor:pointer;">
            <input type="checkbox" ${s.done ? 'checked' : ''} onchange="BoardView.toggleSubtask(${s.id}, this.checked)">
            <span style="${s.done ? 'text-decoration:line-through;opacity:0.65;' : ''}">${this.escapeHtml(s.text)}</span>
          </label>
        `).join('');
    } else {
      toggleWrap.innerHTML = '';
    }

    const lockBanner = document.getElementById('taskModalLockInfo');
    const colSelect = document.getElementById('taskFormColumn');
    const estInput = document.getElementById('taskFormEstimatedHours');
    const delForm = document.getElementById('taskDeleteForm');
    document.getElementById('taskDeleteId').value = task.id;

    if (task.column_stage === 'in_progress' && task.locked_by_name) {
      lockBanner.style.display = 'block';
      lockBanner.className = 'task-modal-lock-info ' + (task.is_locked_for_user ? 'locked' : (task.lock_state === 'warning' ? 'warning' : 'self'));
      if (task.is_locked_for_user) {
        lockBanner.innerText = `🔒 Locked in In Progress by ${task.locked_by_name}. Only ${task.locked_by_name} or the PM can move or delete it before the 50% time limit expires.`;
        colSelect.disabled = true;
        estInput.readOnly = true;
        delForm.style.display = 'none';
      } else {
        const limitText = task.lock_limit_hours ? `50% WIP limit: ${task.lock_limit_hours}h` : 'No timeout set';
        lockBanner.innerText = task.lock_state === 'warning'
          ? `⚠️ Warning: ${task.elapsed_hours}h / ${task.lock_limit_hours}h elapsed! Move to "To do" to reset timer & unlock, or it will force-return in ~${task.remaining_lock_hours}h.`
          : `🔒 Locked by ${task.locked_by_name} (${limitText}). Moving back to "To do" resets the clock and unlocks for the team.`;
        colSelect.disabled = false;
        estInput.readOnly = false;
        delForm.style.display = 'block';
      }
    } else {
      lockBanner.style.display = 'none';
      colSelect.disabled = false;
      estInput.readOnly = false;
      delForm.style.display = 'block';
    }

    document.getElementById('taskModal').style.display = 'flex';
  },

  toggleSubtask(subId, isChecked) {
    document.getElementById('toggleSubId').value = subId;
    document.getElementById('toggleSubDone').value = isChecked ? '1' : '0';
    document.getElementById('toggleSubtaskForm').submit();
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
