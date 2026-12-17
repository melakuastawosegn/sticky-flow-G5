/**
 * StickyFlow Kanban Board & Sticky Note Engine (WP-03 / Member 3)
 * Branch: feat/m3-kanban
 * Reference: docs/work-packages/Member_3_Kanban_Board_And_Sticky_Note_Engine.pdf
 *
 * TODO (Member 3): Implement:
 *   - load(projectId), fetchProjectData(), fetchBoardData(), render()
 *   - Dynamic columns (promptAddColumn, deleteColumn via api/columns.php)
 *   - Sticky-note card CRUD & subtasks (#taskModal via api/tasks.php)
 *   - HTML5 drag-and-drop transitions + live search/priority filtering (<200ms)
 *   - WIP owner locking, 50% time ceiling warning banner (.card-lock-warning),
 *     manual To Do reset, forceful return notifications, & 20s background monitor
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

  async load(projectId) {
    this.state.projectId = projectId;
    console.info(`TODO (Member 3 / feat/m3-kanban): Fetch columns & tasks for project ${projectId}.`);
  },

  stopMonitor() {
    if (this.state.monitorTimer) {
      clearInterval(this.state.monitorTimer);
      this.state.monitorTimer = null;
    }
  },

  handleSearch(query) {
    this.state.searchQuery = query;
  },

  handlePriorityFilter(priority) {
    this.state.priorityFilter = priority;
  },

  promptAddColumn() {
    window.App?.showToast('TODO (Member 3): Implement Add Column on branch feat/m3-kanban', true);
  },

  openNewTaskModal() {
    const modal = document.getElementById('taskModal');
    if (modal) modal.style.display = 'grid';
  },

  closeTaskModal() {
    const modal = document.getElementById('taskModal');
    if (modal) modal.style.display = 'none';
  },

  async handleSaveTask(e) {
    e.preventDefault();
    window.App?.showToast('TODO (Member 3): Implement Task save against api/tasks.php', true);
  },

  async handleDeleteCurrentTask() {
    window.App?.showToast('TODO (Member 3): Implement Task delete against api/tasks.php', true);
  },
};

window.BoardView = BoardView;
