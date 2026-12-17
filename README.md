# StickyFlow &bull; 5-Member Team Starter Repository (SRS v1.2)

Pure **HTML5, CSS3, Vanilla ES6 JavaScript, PHP 8.5 (PDO), and MySQL 8.0** Step-0 bootstrap repository.  
All shared core dependencies, database schema, seed fixtures, styling tokens, offline Chart.js vendor bundle, and engineering contracts are pre-configured so every team member can focus directly on implementing their assigned vertical slice.

---

## Pre-Installed Step-0 Dependencies & Shared Core

- **Database Connection & Helpers**: [`config/database.php`](config/database.php) (`Database::getConnection()`, `jsonResponse()`, `getRequestBody()`, `getAuthUser()`, `requireAuth()`, `classifyColumnStage()`, `checkProjectAccess()`, `logActivity()`)
- **MySQL Schema & Seed Data**: [`database/schema.sql`](database/schema.sql) & [`database/setup.php`](database/setup.php)
  - 9 InnoDB tables (`users`, `projects`, `project_members`, `project_invitations`, `board_columns`, `task_cards`, `subtasks`, `notifications`, `activity_logs`)
  - Seeded multi-role accounts (password: `StickyFlow2026!`):
    - `alex@stickyflow.dev` (Project Manager — Welcome board & StickyFlow 2)
    - `sarah@stickyflow.dev` (Frontend Engineer — holds 10h WIP card at `4.8h` warning state in StickyFlow 2)
    - `david@stickyflow.dev` (Backend Engineer — great for testing `403` lock enforcement)
    - `elena@stickyflow.dev` & `devon@stickyflow.dev`
- **Design System**: [`assets/css/style.css`](assets/css/style.css) (Light & Dark CSS variables including Dark `--surface-soft: #222925`, sticky hues, WIP lock banners)
- **Offline Chart Engine**: [`assets/js/vendor/chart.umd.min.js`](assets/js/vendor/chart.umd.min.js) (Chart.js v4 UMD bundled locally)
- **SPA Shell & Stubs**: [`index.php`](index.php), `api/*.php`, and `assets/js/*.js`
- **Team Contracts & Guides**:
  - [`docs/StickyFlow_Master_Team_Guide.pdf`](docs/StickyFlow_Master_Team_Guide.pdf)
  - `docs/work-packages/Member_1..5_*.pdf`

---

## Prerequisites & Day-1 Setup

1. Ensure **PHP 8.1+** (`pdo_mysql`, `json`, `session`) and **MySQL 8.0+** are installed and running.
2. Start the PHP development server from the repository root:
   ```bash
   php -S 127.0.0.1:8000
   ```
3. Initialize the `stickyflow` database & seed data once:
   - Open `http://127.0.0.1:8000/database/setup.php` in your browser and submit your MySQL credentials (or run `php database/setup.php` via CLI).
   - This writes your machine-specific `config/config.local.php`, which is listed in `.gitignore` and must **never** be committed.

---

## Pre-Created Git Branches & Merge Order

| Branch | Owner | Owned Files (Push Scope) | PR Order |
|---|---|---|---|
| `main` | Protected Base | Shared core, schema, seed data, CSS, offline Chart.js, docs | PR merges only |
| `feat/m1-auth` | Member 1 (`WP-01`) | `api/auth.php`, `assets/js/app.js` (Auth/Theme/Router), `index.php` (`#view-auth`, `#appHeader`, `#forgotPasswordModal`) | PR #1 (First) |
| `feat/m2-projects` | Member 2 (`WP-02`) | `api/projects.php`, `assets/js/app.js` (Dashboard), `index.php` (`#view-dashboard`, `#newProjectModal`) | PR #2 |
| `feat/m3-kanban` | Member 3 (`WP-03`) | `api/columns.php`, `api/tasks.php`, `assets/js/board.js`, `index.php` (`#view-board`, `#taskModal`) | PR #3 |
| `feat/m4-team-alerts` | Member 4 (`WP-04`) | `api/invites.php`, `api/notifications.php`, `assets/js/invites.js`, `assets/js/app.js` (Bell & Review), `index.php` (`#view-team-invite`, `#view-invitation-review`) | PR #4 |
| `feat/m5-analytics` | Member 5 (`WP-05`) | `api/analytics.php`, `assets/js/analytics.js`, `index.php` (`#view-analytics`) | PR #5 (Last) |

---

## Standard Team Workflow (See Your Member PDF Section 8)

```bash
git clone https://github.com/melakuastawosegn/sticky-flow-G5.git
cd sticky-flow-G5
git fetch origin
git checkout -b <your-branch> origin/<your-branch>

# Work strictly inside your assigned files, verify with php -l / node --check, sync main, then push:
git pull origin main --no-rebase
git add <your-assigned-files>
git commit -m "feat(mX): implement assigned module"
git push -u origin <your-branch>
```

Then open a Pull Request into `main` on GitHub and run `TC-001` through `TC-021` after final integration.
