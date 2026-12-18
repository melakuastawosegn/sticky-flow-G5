/**
 * StickyFlow Kanban Board UI Helper (WP-03 / Member 3)
 * Branch: feat/m3-kanban | Spec: docs/work-packages/Member_3_Kanban_Board_And_Sticky_Note_Engine.pdf
 *
 * Pure DOM + Native Form Submission (Zero REST API / Zero fetch() calls).
 * TODO (Member 3): Extend modal population (openEditTaskModal, color swatches, subtasks textarea,
 * locked In Progress UI state with column_id_fallback, and PM override state).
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
        const show = (!query || text.includes(query)) && (priority === 'all' || cardPrio === priority);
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
      window.StickyTheme?.showToast('🔒 Card locked in In Progress by teammate.', true);
      return;
    }
    this.draggedTaskId = cardEl.dataset.taskId;
    cardEl.classList.add('is-dragging');
    e.dataTransfer?.setData('text/plain', String(this.draggedTaskId));
  },

  handleDragEnd(e) {
    e.currentTarget.classList.remove('is-dragging');
    document.querySelectorAll('.card-list').forEach((c) => c.classList.remove('drag-over'));
  },

  handleDragOver(e) {
    e.preventDefault();
    e.currentTarget.classList.add('drag-over');
  },

  handleDragLeave(e) {
    e.currentTarget.classList.remove('drag-over');
  },

  handleDrop(e, targetColumnId) {
    e.preventDefault();
    document.querySelectorAll('.card-list').forEach((c) => c.classList.remove('drag-over'));
    const taskId = this.draggedTaskId || e.dataTransfer?.getData('text/plain');
    if (!taskId) return;
    const taskInput = document.getElementById('moveTaskIdInput');
    const colInput = document.getElementById('moveTargetColInput');
    const form = document.getElementById('moveTaskForm');
    if (taskInput && colInput && form) {
      taskInput.value = taskId;
      colInput.value = targetColumnId;
      form.submit();
    }
  },

  openAddColumnModal() {
    const modal = document.getElementById('addColumnModal');
    if (modal) modal.style.display = 'flex';
  },

  openNewTaskModal() {
    const modal = document.getElementById('taskModal');
    if (modal) modal.style.display = 'flex';
  },

  closeTaskModal() {
    const modal = document.getElementById('taskModal');
    if (modal) modal.style.display = 'none';
  }
};

window.BoardView = BoardView;
