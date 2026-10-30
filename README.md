# Turbo Group ERP

Process management system for Turbo Hi-Tech Forge, Turbo Machine Tool and Sivam Techno Forge.
Plain PHP + HTML + CSS — no JavaScript.

## Setup (XAMPP)
1. Start Apache + MySQL.
2. Import `database/turbo.sql` (creates the `turbo` database with schema and data).
3. Open `http://localhost/turboproject2/turboproject/` — demo logins: `admin`, `supervisor_forge`, `supervisor_plastic`, `accounts`, `hr` (password `demo1234`).

## Structure
```
index.php, login.php, logout.php, switch-company.php
pages/<view>.php     one server-rendered page per screen (forms post back to the page)
includes/            bootstrap, layout (header/navbar/sidebar/footer), data layer, helpers, UI + chart helpers, nav
includes/modules/    per-module business logic (sales, billing, purchasing, production, stock, accounts, hrms, core)
config/              config.php (session, constants), db.php (PDO)
middleware/auth.php  login / role guards
assets/css/style.css app styles
database/turbo.sql   schema + data
```
Exports: CSV via `?export=csv`; "PDF" buttons open a print-styled page (`?export=print`) to print or save as PDF from the browser.
