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
| Expense claims and payment requests | One route for both: line manager → Finance review → COO → Finance payment → paid. The requester chooses which managers get it (one or more; the head of the chosen department is ticked first), and the manager who approves chooses who on the Finance request team gets it next. Only the Head of Finance approves the Finance review; if there is none, or it is their own request, the Finance people it was sent to decide. Finance staff who are not on the request team, or weren't chosen, can't see it. The head of a department skips the line manager step for it. The COO's own requests go to the CEO. Nobody can approve a request they raised, and a rejection needs a reason. Claims need a receipt on every line; payment requests need an invoice, and the agreement and supporting documents are optional. |
| Receipts and payment documents | Only the requester, the chosen department's head, Finance, the COO, the CEO and whoever the request is waiting for can open them |
| IT Helpdesk | Anyone raises a ticket. The requester chooses who on the IT team gets it, and the rest of the team is told. The IT team and role Admin change status or assignee. The SLA clock pauses while a ticket is "Waiting". |
| Equipment requests | Go straight to HR, and HR approves or declines them |
| Clock-in | Only from the office network: the server checks the request's public IP against **Office network**. The exceptions are the person's weekly work-from-home day and official trips, which only HR sets. |
| Daily tracker | Staff submit, and the line manager approves or returns it with a note (the CEO and COO can act for anyone). HR is not involved. |
| Inventory | Finance (and IT admin) add, receive and issue stock. Anyone can request an item: the Head of Finance approves it, then the Finance people it was sent to issue it. |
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
| POST | expenses | Expense claim (multipart: `title`, `dept`, `lines[]`, `receipts[]`, `confirm`) |
| POST | payments | Payment request (multipart: `title`, `dept`, `payee`, `amt`, `due`, `inv`, `bank`, `acct`, `why`, `invoice`, `agreement`, `supporting[]`) |
| POST | claims/{ref}/decide | Approve or reject either kind (`approve`, `stage` the approver was looking at, `comment`) |
| GET | /claim-files/receipts/{lineId} · /claim-files/documents/{id} (web routes) | Open a receipt or payment document |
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
- **Request teams.** Admin names the Finance and IT teams in Users & access → Request teams (`PUT admin/teams`). Rules are in `app/Support/Recipients.php`.
- **Scheduler** (flags tickets that need escalating): add the cron entry `* * * * * cd /path/to/sabihub && php artisan schedule:run`.
- **Back up** `database/database.sqlite` and `storage/app/private` (receipts, payment documents, attachments and staff photos) every night.
- SQLite suits one server and a few hundred staff. To move to MySQL or Oracle later, change `DB_*` and run the migrations. No code changes are needed (Oracle also needs the `yajra/laravel-oci8` package).

## 5a. Updating an existing install

```bash
bash ~/sabihub-backend/update.sh ~/sabihub                    # laptop
sudo bash ~/sabihub-backend/update.sh /var/www/sabihub        # server
```

`update.sh` pauses Sabihub, backs up the code, database, `.env` and files to `sabihub-backups/` beside the install, copies the new version in, runs the migrations and switches it back on. `restore.sh <backup> <install>` undoes it. `VERSION` holds the installed version: change it in every release. `install.sh` refuses to run on an existing install.

**10 Dec 2026 update:** sign-in card shows the new LEBARA wordmark (no subtitle line); staff photos (Users & access → edit employee → Upload photo) shown in the directory, profile pages, the users table and the account menu; office-network help text updated. Changed: `resources/sabihub/index.html`, `app/Models/User.php`, `app/Http/Controllers/Api/AdminController.php`, `app/Http/Controllers/Api/BootstrapController.php`, `routes/web.php`; new: `database/migrations/2026_12_10_000100_add_photo_to_users_table.php`. Photos are re-encoded to JPEG with PHP's GD extension when it is installed. `install.sh` now rebuilds the database after copying Sabihub's files (`migrate:fresh`), so Sabihub's users table replaces Laravel's default one. On an install made with the older script, run `php artisan migrate:fresh --force && php artisan db:seed --force` once, before adding any data.

**29 Dec 2026 update:** new Payment Request page with invoice, agreement and supporting document uploads; one Expense Claim for everyone (the COO Office version is gone); one approval route for both, with a department dropdown; request page with documents, decision and history. `migrate` converts existing claims: paid and rejected ones keep their result, and open ones restart at the line manager with their receipts kept. Raise the upload limits as shown in the PDF guide (10 MB a file, 64 MB a request). Changed: `resources/sabihub/index.html`, `ExpenseController`, `BootstrapController`, `Workflow`, `Access`, `Fmt`, `Refs`, `ExpenseClaim`, `routes/api.php`, `routes/web.php`; new: `ClaimDocument`, `ClaimData`, `database/migrations/2026_12_29_000100_add_payment_requests_and_single_claim_route.php`. To go back, restore the database backup and the previous files together.

**Automatic emails (29 Dec 2026):** sent through Microsoft 365 for requests waiting for someone, decisions (approved by the COO/CEO, rejected with the reason, paid, and the leave, equipment, stock, finance and ticket outcomes), tickets assigned to a person, new or changed policies, and announcements posted with `notify: true`. `Notify::EMAILED` lists the kinds that are emailed. Daily trackers stay in the bell (`email_skip` in `config/sabihub.php`). A policy email goes to staff who can open the link, when the link is added, its URL changes, or `tell_staff: true` is sent. Emails are queued and sent by the scheduler, up to five tries. Set `MAIL_*` in `.env`, then run `php artisan sabihub:mail-test you@lebara.ng`. See unsent mail with `php artisan queue:failed` and resend it with `php artisan queue:retry all`.

**30 Dec 2026, version 2026-12-30.1:** “Send to” starts again from the usual people when the department is changed. Page only, no database change.

**29 Dec 2026, version 2026-12-29.2:** every request has a “Send to” box (`to[]`, checked by `Recipients::pick`), request teams, Head of Finance approval, and separate approve and issue steps for stock (`POST inventory-requests/{ref}/decide`). New: `Recipients`, `2026_12_29_000200_add_sent_to_on_requests.php`. The page file `resources/sabihub/index.html` is now edited directly; it is the only copy.

## 6. Testing every role

```bash
php artisan db:seed --class=DemoSeeder     # blocked when APP_ENV=production
```

This creates `demo.admin`, `demo.ceo`, `demo.coo`, `demo.cso`, `demo.hod.bi`, `demo.staff.bi`, `demo.hr`, `demo.finance` and `demo.coo.office` @lebara.ng accounts. They all use the password `Sabihub2026` (or `DEMO_PASSWORD`). Delete them before go-live.

## 7. Not built yet

- **Microsoft 365 sign-in and directory sync.** The button explains this. Sign-in uses Sabihub's own passwords for now.
- **Editor screens for events, guides and products.** The API is ready, but there are no forms in the page yet. News has one: News → New announcement.
- **Leave balances and budget figures.** The page still shows `[n]` placeholders until HR and Finance supply the numbers.
- **Weekly news digest.** The Settings option is shown but nothing is sent yet.
- **Document requests.** These are switched off in the page, so they have no endpoints.
- **HR's "Mark as reviewed" on trackers.** Not stored, because HR isn't part of the tracker route.
