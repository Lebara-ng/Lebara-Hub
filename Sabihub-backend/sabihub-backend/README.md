# Sabihub backend (Laravel 12 + SQLite)

The server behind the Sabihub staff intranet. Laravel serves the Sabihub page itself and a JSON API behind it, so the page looks and works exactly as before. The difference is that accounts, approvals and records now live in one database. Browser storage is no longer used.

```
sabihub-backend/
├── install.sh                  one-time install (creates the Laravel app and copies these files in)
├── .env.production.example     settings for the live server
├── resources/sabihub/index.html   the Sabihub page, connected to the API
├── app/Support/Access.php      every access rule, in one file
├── app/Support/Workflow.php    every approval route, in one file
├── app/Http/Controllers/Api/   one controller per module
├── routes/api.php              the full API list
└── database/                   tables, starter data, test accounts
```

## 1. Install

You need PHP 8.2 or newer (with the `pdo_sqlite` and `fileinfo` extensions) and Composer.

```bash
bash install.sh                       # creates ./sabihub
cd sabihub
php artisan sabihub:admin first.last@lebara.ng "Full Name"   # prints the first Admin's set-up link
php artisan serve                     # http://localhost:8000
```

Open the printed link and create a password. You're then signed in as Admin. Add staff in **Users & access**.

## 2. How accounts work

1. Admin adds a person (**+ Add employee**) and presses **Copy set-up link**.
2. Admin sends the link to the person's work email. The link works once and expires after 72 hours (`SABIHUB_SETUP_LINK_HOURS`).
3. The person opens the link and creates their own password: 8+ characters with a capital letter, a small letter and a number. They're then signed in.
4. **Forgot password?** on the sign-in page only alerts Admin. It always gives the same reply, so it can't reveal who has an account.
5. Admin presses **Reset password**. The old password stops working at once, the person is signed out everywhere, and Admin sends them the new link.

Other protections:
- Passwords are stored only as bcrypt hashes.
- Five wrong attempts lock sign-in for one minute.
- Suspended and deactivated accounts are signed out on their next click.
- Sign-in uses Laravel Sanctum's secure session cookie with CSRF protection. No tokens are kept in the browser.

## 3. What the server enforces

The page hides buttons people can't use. The rules below are checked again on the server for every request, so typing an address or calling the API directly doesn't get around them.

| Area | Rule |
|---|---|
| Users & access, month tags | Admin, CEO, COO, CSO |
| Document links | Links only, no uploads. The CEO sees every link and the COO every link except the CEO Office's. Office documents stay with that office. "HOD only" links are for managers, and "Named members" links are for the people named. Members add links to their own departments. HODs (or the person who added a link) edit and remove it. |
| Partners | Only the departments and features Admin ticks, and only "Whole department" links |
| Leave | Line manager → COO → HR records it. Nobody approves their own request. |
| Expense claims | The claimant picks Finance, HR or the COO. Finance pays. A receipt is required on every line. |
| COO Office claims | Line manager → COO Office → COO → Finance → paid |
| IT Helpdesk | Anyone raises a ticket. Only IT admin (role Admin) changes status or assignee. The SLA clock pauses while a ticket is "Waiting". |
| Equipment requests | Go straight to HR, and HR approves or declines them |
| Clock-in | Only from the office network: the server checks the request's public IP against **Office network**. The exceptions are the person's weekly work-from-home day and official trips, which only HR sets. |
| Daily tracker | Staff submit, and the line manager approves or returns it with a note (the CEO and COO can act for anyone). HR is not involved. |
| Inventory | Finance (and IT admin) add, receive and issue stock. Anyone can request an item. |
| Content | News: Admin, or Brand, Marketing & Comms. Events: Admin, HR or BMC. How-to guides: Admin or any HOD. Product knowledge: Admin or Consumer Business. |

**Line manager.** If Admin sets one on the account (`line_manager_id`), that person is used. Otherwise it's the HOD of the person's first department. Office staff report to that office's executive, and anyone left over reports to the COO (the COO reports to the CEO).

## 4. API

All routes are under `/api`. Every route except the four sign-in routes needs a signed-in session.

| Method | Route | What it does |
|---|---|---|
| POST | auth/login · auth/logout | Sign in / out |
| GET, POST | auth/setup | Check a set-up link / create the password |
| POST | auth/reset-request | "Forgot password?" (alerts Admin) |
| POST | me/password | Change own password |
| PATCH | me · me/prefs | Phone and location · settings, training progress, tracker draft |
| GET | bootstrap | Everything this person may see, shaped for the page |
| POST, PUT | admin/users · admin/users/{id} | Add / edit an employee (role, status, departments) |
| POST | admin/users/{id}/setup-link · reset-password | New set-up link · reset password |
| PUT | admin/partners/{id}/access | Partner departments and features |
| PUT, DELETE | admin/month-tags · admin/month-tags/{year}/{month} | Month titles on the home page |
| POST · PUT, DELETE | departments/{key}/links · links/{id} | Document links |
| POST · PUT, DELETE | content/{news\|events\|guides\|products} · content/{type}/{id} | Publish content |
| POST | events/{id}/rsvp | RSVP on or off |
| POST | notifications/{id}/read · notifications/read-all | Notification bell |
| POST | leave · leave/{id}/decide | Apply · approve or reject |
| POST | expenses · coo-claims · claims/{ref}/decide | Claims (multipart, with receipts) · approve or reject |
| GET | receipts/{lineId} | Receipt download (claimant and approvers only) |
| GET | /staff-photos/{userId} (web route) | Staff photo (signed-in, active staff only). Photos are uploaded with `admin/users` (`photo`: data URL, `''` removes) |
| POST · PATCH | tickets · tickets/{ref} · tickets/{ref}/escalate | IT tickets |
| POST | equipment-requests · equipment-requests/{ref}/decide | Equipment requests to HR |
| POST | finance-enquiries · finance-enquiries/{ref}/reply | Finance Desk |
| GET, POST | attendance/network · attendance/clock-in · clock-out | Clock in / out |
| PUT, POST, DELETE | hr/wfh · hr/trips · hr/office-network · hr/work-start | HR planner |
| POST, DELETE | tracker · tracker/{id} · tracker/{id}/decide · tracker/{id}/comments · tracker/remind | Daily tracker |
| POST | inventory · inventory/{code}/move · inventory-requests · inventory-requests/{ref}/issue | Stock |

## 5. Going live

- Put it behind **HTTPS** and merge `.env.production.example` into `.env`: `APP_URL`, `SANCTUM_STATEFUL_DOMAINS`, `SESSION_SECURE_COOKIE=true`, `APP_DEBUG=false`.
- **Office network.** IT enters the office's public IP address(es) under *Time & attendance → Team view → Office network*. If a load balancer or proxy sits in front of Sabihub, list it in `TRUSTED_PROXIES`, or clock-in will see the proxy's address instead of the office's.
- **IT team names.** Assignees come from the `it_agents` setting. Change them with `php artisan tinker` → `App\Models\Setting::putValue('it_agents', ['Name 1','Name 2'])`.
- **Scheduler** (flags tickets that need escalating): add the cron entry `* * * * * cd /path/to/sabihub && php artisan schedule:run`.
- **Back up** `database/database.sqlite` and `storage/app/private` (receipts, attachments and staff photos) every night.
- SQLite suits one server and a few hundred staff. To move to MySQL or Oracle later, change `DB_*` and run the migrations. No code changes are needed (Oracle also needs the `yajra/laravel-oci8` package).

## 5a. Updating an existing install

Copy the changed files over the installed app, then run the new migration:

```bash
cp -R app bootstrap config database resources routes /path/to/sabihub/
cd /path/to/sabihub && php artisan migrate --force
```

**10 Dec 2026 update:** sign-in card shows the new LEBARA wordmark (no subtitle line); staff photos (Users & access → edit employee → Upload photo) shown in the directory, profile pages, the users table and the account menu; office-network help text updated. Changed: `resources/sabihub/index.html`, `app/Models/User.php`, `app/Http/Controllers/Api/AdminController.php`, `app/Http/Controllers/Api/BootstrapController.php`, `routes/web.php`; new: `database/migrations/2026_12_10_000100_add_photo_to_users_table.php`. Photos are re-encoded to JPEG with PHP's GD extension when it is installed. `install.sh` now rebuilds the database after copying Sabihub's files (`migrate:fresh`), so Sabihub's users table replaces Laravel's default one. On an install made with the older script, run `php artisan migrate:fresh --force && php artisan db:seed --force` once, before adding any data.

## 6. Testing every role

```bash
php artisan db:seed --class=DemoSeeder     # blocked when APP_ENV=production
```

This creates `demo.admin`, `demo.ceo`, `demo.coo`, `demo.cso`, `demo.hod.bi`, `demo.staff.bi`, `demo.hr`, `demo.finance` and `demo.coo.office` @lebara.ng accounts. They all use the password `Sabihub2026` (or `DEMO_PASSWORD`). Delete them before go-live.

## 7. Not built yet

- **Microsoft 365 sign-in and directory sync.** The button explains this. Sign-in uses Sabihub's own passwords for now.
- **Editor screens for news, events, guides and products.** The API is ready, but there are no forms in the page yet.
- **Leave balances and budget figures.** The page still shows `[n]` placeholders until HR and Finance supply the numbers.
- **Email notifications.** Notifications appear in the bell only.
- **Document requests.** These are switched off in the page, so they have no endpoints.
- **HR's "Mark as reviewed" on trackers.** Not stored, because HR isn't part of the tracker route.
