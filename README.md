# StickyFlow &bull; 5-Member XAMPP Pure PHP Team Starter (SRS v1.2)

Pure **XAMPP (Apache + PHP 8+ PDO + MySQL 8.0) + HTML5 + CSS3 + Minimal Vanilla JS** Step-0 starter repository (**no REST `api/` folder**).  
All shared dependencies, MySQL schema, seeded fixtures, Light/Dark CSS tokens, shared header/footer chrome, offline Chart.js vendor bundle, and engineering contracts are pre-configured so each team member can build and test directly in XAMPP `htdocs`.

---

## Pre-Installed Step-0 Dependencies & Shared Core

- **Database Connection & Helpers**: [`config/database.php`](config/database.php) (`Database::getConnection()`, `e()`, `redirect()`, `setFlash()`, `getFlash()`, `getAuthUser()`, `requireAuth()`, `appUrl()`, `denyAccess()`, `classifyColumnStage()`, `checkProjectAccess()`, `logActivity()`)
- **MySQL Schema & Seed Data**: [`database/schema.sql`](database/schema.sql) & [`database/setup.php`](database/setup.php)
  - 9 InnoDB tables (`users`, `projects`, `project_members`, `project_invitations`, `board_columns`, `task_cards`, `subtasks`, `notifications`, `activity_logs`)
  - Seeded multi-role accounts (password: `StickyFlow2026!`):
    - `alex@stickyflow.dev` (Project Manager — Welcome board & StickyFlow 2)
    - `sarah@stickyflow.dev` (Frontend Engineer — holds 10h WIP card at `4.8h` warning state in StickyFlow 2)
    - `david@stickyflow.dev` (Backend Engineer — verifies `403` WIP lock & contributor RBAC)
    - `elena@stickyflow.dev` & `devon@stickyflow.dev`
- **Shared HTML5 Layout Shell & Design Tokens**:
  - [`includes/header.php`](includes/header.php), [`includes/footer.php`](includes/footer.php), [`includes/auth_showcase.php`](includes/auth_showcase.php)
  - [`assets/css/style.css`](assets/css/style.css) (Light/Dark tokens including Dark `--surface-soft: #222925`, sticky hues, WIP warnings)
  - [`assets/js/theme.js`](assets/js/theme.js) (Light/Dark persistence, bell toggle, modal backdrop close, toast timer)
- **Offline Chart Engine**: [`assets/js/vendor/chart.umd.min.js`](assets/js/vendor/chart.umd.min.js) (Chart.js v4 UMD bundled locally)
- **Team Contracts & Guides**:
  - [`docs/Notice.pdf`](docs/Notice.pdf) (1-page onboarding quick-start notice)
  - [`docs/StickyFlow_Master_Team_Guide.pdf`](docs/StickyFlow_Master_Team_Guide.pdf)
  - `docs/work-packages/Member_1..5_*.pdf`

---

## XAMPP Day-1 Setup

1. Clone this repository directly into your XAMPP `htdocs` folder:
   ```bash
   cd C:\xampp\htdocs
   git clone https://github.com/melakuastawosegn/sticky-flow-G5.git
   cd sticky-flow-G5
   git fetch origin
   git checkout -b <your-branch> origin/<your-branch>
   ```
2. Open **XAMPP Control Panel** and start **Apache** and **MySQL**.
3. Initialize the `stickyflow` database & seed data once:
   - Open `http://localhost/sticky-flow-G5/database/setup.php` in your browser and submit your XAMPP MySQL credentials (default user `root`, blank password), or run `php database/setup.php` via CLI.
   - This writes your machine-specific `config/config.local.php`, which is `.gitignore`d and must **never** be committed.
4. Access the app at `http://localhost/sticky-flow-G5/`.

---

## Pre-Created Git Branches & Merge Order (Zero REST API)

| Branch | Owner | Owned PHP Pages & JS Files (Zero Overlap) | PR Order |
|---|---|---|---|
| `main` | Protected Base | `config/database.php`, `database/*`, `includes/*`, `assets/css/style.css`, `assets/js/theme.js`, offline Chart.js, docs | PR merges only |
| `feat/m1-auth` | Member 1 (`WP-01`) | `index.php`, `login.php`, `register.php`, `logout.php`, `includes/header.php`, `includes/footer.php`, `includes/auth_showcase.php`, `assets/js/theme.js` | PR #1 (First) |
| `feat/m2-projects` | Member 2 (`WP-02`) | `dashboard.php` | PR #2 |
| `feat/m3-kanban` | Member 3 (`WP-03`) | `board.php`, `assets/js/board.js` | PR #3 |
| `feat/m4-team-alerts` | Member 4 (`WP-04`) | `team.php`, `invitation_review.php`, `includes/notifications_helper.php`, `assets/js/invites.js` | PR #4 |
| `feat/m5-analytics` | Member 5 (`WP-05`) | `analytics.php`, `assets/js/analytics.js` | PR #5 (Last) |

---

## Standard Team Workflow (See Your Member PDF Section 8)

```bash
# Work strictly inside your assigned files, verify with php -l / node --check, sync main, then push:
git pull origin main --no-rebase
git add <your-assigned-files>
git commit -m "feat(mX): implement assigned XAMPP PHP module"
git push -u origin <your-branch>
```

Then open a Pull Request into `main` on GitHub (`M1 -> M2 -> M3 -> M4 -> M5`) and verify `TC-001` through `TC-021` in Light and Dark themes.
