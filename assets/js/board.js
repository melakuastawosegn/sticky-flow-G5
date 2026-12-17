/**
 * StickyFlow Kanban Board & Sticky Note Engine (WP-03 / Member 3)
 * Branch: feat/m3-kanban
 * Reference: docs/work-packages/Member_3_Kanban_Board_And_Sticky_Note_Engine.pdf
 */

const BoardView = {
  state: {
    projectId: null,
    project: null,
    isPm: false,
    columns: [],
    tasks: [],
    searchQuery: '',
    priorityFilter: 'all',
    draggedTaskId: null,
    editingTask: null,
    monitorTimer: null,
  },

  escapeHtml(value) {
    return String(value ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  },

  classifyStage(title) {
    const lower = String(title || '').toLowerCase().trim();
    if (lower.includes('done') || lower.includes('complete') || lower.includes('shipped')) {
      return 'done';
    }
    if (lower.includes('review') || lower.includes('test')) {
      return 'review';
    }
    if (lower.includes('progress') || lower.includes('doing') || lower.includes('wip')) {
      return 'in_progress';
    }
    return 'todo';
  },

  async load(projectId) {
    const numericId = Number(projectId);
    if (!numericId) return;

    this.state.projectId = numericId;
    this.stopMonitor();

    await this.fetchProjectData();
    await this.fetchBoardData();
    this.render();

    // Poll every 20 seconds for WIP lock and 50% time-ceiling status updates
    this.state.monitorTimer = setInterval(async () => {
      if (this.state.projectId && window.App?.state?.view === 'board') {
        await this.fetchBoardData();
        this.render();
      }
    }, 20000);
  },

  stopMonitor() {
    if (this.state.monitorTimer) {
      clearInterval(this.state.monitorTimer);
      this.state.monitorTimer = null;
    }
  },

  async fetchProjectData() {
    const cached = window.App?.state?.projects?.find((p) => Number(p.id) === Number(this.state.projectId));
    if (cached) {
      this.state.project = cached;
    }

    try {
      const res = await fetch(`api/projects.php?id=${encodeURIComponent(this.state.projectId)}`);
      if (!res.ok) return;
      const data = await res.json();
      if (data.success && data.project) {
        this.state.project = data.project;
        this.state.isPm = Boolean(data.project.is_pm);
      }
    } catch (_) {
      // Keep cached project metadata if projects endpoint is not yet active
    }
  },

  async fetchBoardData() {
    const pid = encodeURIComponent(this.state.projectId);

    const [colRes, taskRes] = await Promise.all([
      fetch(`api/columns.php?project_id=${pid}`),
      fetch(`api/tasks.php?project_id=${pid}`),
    ]);

    const colData = await colRes.json();
    const taskData = await taskRes.json();

    if (!colRes.ok || !colData.success) {
      window.App?.showToast(colData.error || 'Failed to load board columns.', true);
      return;
    }
    if (!taskRes.ok || !taskData.success) {
      window.App?.showToast(taskData.error || 'Failed to load task cards.', true);
      return;
    }

    this.state.columns = Array.isArray(colData.columns) ? colData.columns : [];
    this.state.tasks = Array.isArray(taskData.tasks) ? taskData.tasks : [];

    if (Array.isArray(taskData.force_returned) && taskData.force_returned.length > 0) {
      taskData.force_returned.forEach((item) => {
        window.App?.showToast(
          `WIP Ceiling Reached: "${item.title}" was returned to To Do.`,
          true
        );
      });
    }
  },

  getFilteredTasks() {
    const q = String(this.state.searchQuery || '').trim().toLowerCase();
    const prio = String(this.state.priorityFilter || 'all').toLowerCase();

    return this.state.tasks.filter((task) => {
      if (prio !== 'all' && String(task.priority || 'medium').toLowerCase() !== prio) {
        return false;
      }
      if (!q) return true;

      const titleMatch = String(task.title || '').toLowerCase().includes(q);
      const descMatch = String(task.description || '').toLowerCase().includes(q);
      const tagsMatch = String(task.tags || '').toLowerCase().includes(q);
      return titleMatch || descMatch || tagsMatch;
    });
  },

  getWipWarning(task, colStage) {
    if (colStage !== 'in_progress') return null;
    const est = Number(task.estimated_hours);
    if (!est || est <= 0 || !task.in_progress_started_at) return null;

    const startedMs = Date.parse(String(task.in_progress_started_at).replace(' ', 'T'));
    if (Number.isNaN(startedMs)) return null;

    const elapsedHours = (Date.now() - startedMs) / 3600000;
    const ratio = elapsedHours / est;
    if (ratio >= 0.5) {
      const pct = Math.min(100, Math.round(ratio * 100));
      return `WIP Time Alert: ${pct}% of ${est}h estimate elapsed`;
    }
    return null;
  },

  renderHeaderMeta() {
    const titleEl = document.getElementById('boardProjectTitle');
    const descEl = document.getElementById('boardProjectDesc');
    const pmEl = document.getElementById('boardProjectManager');

    if (this.state.project) {
      if (titleEl) titleEl.textContent = this.state.project.title || 'Kanban Board';
      if (descEl) descEl.textContent = this.state.project.description || 'Active Kanban workspace';
      if (pmEl) pmEl.textContent = this.state.project.manager_name || '—';
    } else if (titleEl) {
      titleEl.textContent = `Kanban Board #${this.state.projectId}`;
    }
  },

  render() {
    this.renderHeaderMeta();
    const container = document.getElementById('kanbanColumnsContainer');
    if (!container) return;

    const filteredTasks = this.getFilteredTasks();
    const currentUserId = Number(window.App?.state?.user?.id || 0);

    if (this.state.columns.length === 0) {
      container.innerHTML = `
        <div class="empty-board-state" style="padding:24px;">
          <p>No columns on this board yet. Click <strong>Add column</strong> to create your first workflow column.</p>
        </div>
      `;
      return;
    }

    container.innerHTML = this.state.columns
      .map((col) => {
        const colId = Number(col.id);
        const colStage = this.classifyStage(col.title);
        const colTasks = filteredTasks.filter((t) => Number(t.column_id) === colId);

        const cardsHtml = colTasks
          .map((task) => {
            const taskId = Number(task.id);
            const isLocked = task.locked_by_user_id !== null && task.locked_by_user_id !== undefined;
            const lockedByOther = isLocked && Number(task.locked_by_user_id) !== currentUserId;
            const wipWarning = this.getWipWarning(task, colStage);
            const estText = task.estimated_hours ? `${this.escapeHtml(task.estimated_hours)}h est` : '';
            const priorityBadge = `<span class="task-priority priority-${this.escapeHtml(task.priority || 'medium')}">${this.escapeHtml(task.priority || 'medium')}</span>`;

            const lockBadge = isLocked
              ? `<div class="card-lock-badge">Locked: ${this.escapeHtml(task.locked_by_name || 'Owner')}</div>`
              : '';

            const warningBanner = wipWarning
              ? `<div class="card-lock-warning">${this.escapeHtml(wipWarning)}</div>`
              : '';

            return `
              <article
                class="sticky-card color-${this.escapeHtml(task.color || 'yellow')}"
                draggable="${lockedByOther && !this.state.isPm ? 'false' : 'true'}"
                data-task-id="${taskId}"
                ondragstart="BoardView.handleDragStart(event, ${taskId})"
                onclick="BoardView.openEditTaskModal(${taskId})"
              >
                ${warningBanner}
                <div class="sticky-card-header">
                  <strong class="sticky-card-title">${this.escapeHtml(task.title)}</strong>
                  ${priorityBadge}
                </div>
                ${task.description ? `<p class="sticky-card-desc">${this.escapeHtml(task.description)}</p>` : ''}
                ${lockBadge}
                <div class="sticky-card-footer">
                  <span>${estText}</span>
                  <span>${this.escapeHtml(task.tags || '')}</span>
                </div>
              </article>
            `;
          })
          .join('');

        return `
          <section
            class="kanban-column stage-${this.escapeHtml(colStage)}"
            data-column-id="${colId}"
            ondragover="BoardView.handleDragOver(event)"
            ondrop="BoardView.handleDrop(event, ${colId})"
          >
            <div class="kanban-column-header">
              <h3>${this.escapeHtml(col.title)} <span class="col-count">(${colTasks.length})</span></h3>
              <button
                type="button"
                class="button ghost small"
                title="Delete column"
                onclick="BoardView.deleteColumn(${colId})"
              >&times;</button>
            </div>
            <div class="kanban-column-cards">${cardsHtml}</div>
          </section>
        `;
      })
      .join('');
  },

  handleSearch(query) {
    this.state.searchQuery = query ?? '';
    this.render();
  },

  handlePriorityFilter(priority) {
    this.state.priorityFilter = priority || 'all';
    this.render();
  },

  async promptAddColumn() {
    if (!this.state.projectId) return;
    const title = window.prompt('Enter new column title (e.g., In Progress, QA Review, Done):');
    if (title === null) return;

    const trimmed = title.trim();
    if (!trimmed) {
      window.App?.showToast('Column title cannot be empty.', true);
      return;
    }

    const res = await fetch('api/columns.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ project_id: this.state.projectId, title: trimmed }),
    });
    const data = await res.json();

    if (!res.ok || !data.success) {
      window.App?.showToast(data.error || 'Could not create column.', true);
      return;
    }

    await this.fetchBoardData();
    this.render();
    window.App?.showToast(`Column "${trimmed}" added.`);
  },

  async deleteColumn(columnId) {
    const id = Number(columnId);
    if (!id) return;

    const confirmed = window.confirm('Delete this column?');
    if (!confirmed) return;

    const res = await fetch(`api/columns.php?id=${encodeURIComponent(id)}`, {
      method: 'DELETE',
    });
    const data = await res.json();

    if (!res.ok || !data.success) {
      window.App?.showToast(data.error || 'Could not delete column.', true);
      return;
    }

    await this.fetchBoardData();
    this.render();
    window.App?.showToast('Column deleted.');
  },

  handleDragStart(event, taskId) {
    this.state.draggedTaskId = Number(taskId);
    if (event.dataTransfer) {
      event.dataTransfer.effectAllowed = 'move';
      event.dataTransfer.setData('text/plain', String(taskId));
    }
  },

  handleDragOver(event) {
    event.preventDefault();
    if (event.dataTransfer) {
      event.dataTransfer.dropEffect = 'move';
    }
  },

  async handleDrop(event, targetColumnId) {
    event.preventDefault();
    const rawId = this.state.draggedTaskId || (event.dataTransfer ? Number(event.dataTransfer.getData('text/plain')) : 0);
    this.state.draggedTaskId = null;

    const taskId = Number(rawId);
    const colId = Number(targetColumnId);
    if (!taskId || !colId) return;

    const res = await fetch('api/tasks.php', {
      method: 'PUT',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ id: taskId, column_id: colId }),
    });
    const data = await res.json();

    if (!res.ok || !data.success) {
      window.App?.showToast(data.error || 'Could not move card.', true);
      return;
    }

    await this.fetchBoardData();
    this.render();
  },

  openNewTaskModal() {
    this.state.editingTask = null;
    const modal = document.getElementById('taskModal');
    const heading = document.getElementById('taskModalTitle');
    const idInput = document.getElementById('taskFormId');
    const titleInput = document.getElementById('taskFormTitle');
    const estInput = document.getElementById('taskFormEstimatedHours');

    if (heading) heading.textContent = 'New Sticky Note Task';
    if (idInput) idInput.value = '';
    if (titleInput) titleInput.value = '';
    if (estInput) estInput.value = '';
    if (modal) modal.style.display = 'grid';
  },

  openEditTaskModal(taskId) {
    const task = this.state.tasks.find((t) => Number(t.id) === Number(taskId));
    if (!task) return;

    this.state.editingTask = task;
    const modal = document.getElementById('taskModal');
    const heading = document.getElementById('taskModalTitle');
    const idInput = document.getElementById('taskFormId');
    const titleInput = document.getElementById('taskFormTitle');
    const estInput = document.getElementById('taskFormEstimatedHours');

    if (heading) heading.textContent = 'Edit Sticky Note Task';
    if (idInput) idInput.value = String(task.id);
    if (titleInput) titleInput.value = task.title || '';
    if (estInput) estInput.value = task.estimated_hours ?? '';
    if (modal) modal.style.display = 'grid';
  },

  closeTaskModal() {
    const modal = document.getElementById('taskModal');
    if (modal) modal.style.display = 'none';
    this.state.editingTask = null;
  },

  async handleSaveTask(e) {
    e.preventDefault();
    if (!this.state.projectId) return;

    const idVal = document.getElementById('taskFormId')?.value?.trim() || '';
    const titleVal = document.getElementById('taskFormTitle')?.value?.trim() || '';
    const estRaw = document.getElementById('taskFormEstimatedHours')?.value?.trim() || '';

    if (!titleVal) {
      window.App?.showToast('Task title is required.', true);
      return;
    }

    const defaultColId = this.state.editingTask?.column_id || this.state.columns[0]?.id;
    if (!defaultColId) {
      window.App?.showToast('Create a column first before adding tasks.', true);
      return;
    }

    const payload = {
      project_id: this.state.projectId,
      column_id: Number(defaultColId),
      title: titleVal,
      estimated_hours: estRaw === '' ? null : Number(estRaw),
    };

    const isUpdate = idVal !== '';
    if (isUpdate) {
      payload.id = Number(idVal);
    }

    const res = await fetch('api/tasks.php', {
      method: isUpdate ? 'PUT' : 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
    });
    const data = await res.json();

    if (!res.ok || !data.success) {
      window.App?.showToast(data.error || 'Could not save task.', true);
      return;
    }

    this.closeTaskModal();
    await this.fetchBoardData();
    this.render();
    window.App?.showToast(isUpdate ? 'Task updated.' : 'Task created.');
  },

  async handleDeleteCurrentTask() {
    const taskId = Number(document.getElementById('taskFormId')?.value || this.state.editingTask?.id || 0);
    if (!taskId) return;

    const res = await fetch(`api/tasks.php?id=${encodeURIComponent(taskId)}`, {
      method: 'DELETE',
    });
    const data = await res.json();

    if (!res.ok || !data.success) {
      window.App?.showToast(data.error || 'Could not delete task.', true);
      return;
    }

    this.closeTaskModal();
    await this.fetchBoardData();
    this.render();
    window.App?.showToast('Task deleted.');
  },
};

window.BoardView = BoardView;