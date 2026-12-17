/**
 * StickyFlow Team Directory & Invitations Module (WP-04 / Member 4)
 * Branch: feat/m4-team-alerts
 * Reference: docs/work-packages/Member_4_Team_Invitations_And_Notifications.pdf
 *
 * TODO (Member 4): Implement:
 *   - load(projectId), fetchData(), render() inside #teamInviteContent
 *   - Single & Batch invite modes + quick .role-chip pills
 *   - PM-only RBAC controls (FR-012) & member removal (DELETE api/invites.php?id=)
 *   - Shareable join link (?join={projectId}) clipboard copy & directory filters
 */

const InvitesView = {
  state: {
    projectId: null,
    project: null,
    summary: {},
    members: [],
    joinLink: '',
    mode: 'single',
    filter: 'all',
    searchQuery: '',
  },

  async load(projectId) {
    this.state.projectId = projectId;
    console.info(`TODO (Member 4 / feat/m4-team-alerts): Load team directory for project ${projectId}.`);
  },
};

window.InvitesView = InvitesView;
