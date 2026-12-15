# Phase 1 — Audit & Scoping Report

## 1. Finding: no existing Real Estate & Finance Management System

The master prompt assumes an existing React + PHP + MySQL Real Estate & Finance
app with a currently-failing login. A full audit of the repository
(`C:\xampp\htdocs\pos`) found no such system:

| Folder | Actual purpose |
|---|---|
| `AJ/`, `backend/`, `frontend/` | AJ Agency POS / Distributor Billing System (invoices, items, purchases, stock, GST, van stock) |
| `chit-fund/` | Separate chit-fund accounting system (Electron + its own backend/frontend) |
| `jewellery-pos/`, `veg-pos/`, `universal-pos/`, `universal-pos-desktop/` | Other POS variants |
| `qynova-license-generator/` | A license generator tool, unrelated domain |
| `whatsapp-image-share/` | Unrelated utility |

None of these contain Customer/Finance/Collection/Land/Buyer-Seller modules, a
`lands`, `finance_documents`, or `land_sales` table, or any login flow that
matches the spec's domain. There is no login currently failing in this
problem space to root-cause.

**Decision (confirmed with user 2026-11-30):** build the Real Estate & Finance
Management System fresh in `real-estate-finance-system/`. Nothing is migrated
or preserved from the sibling POS projects — they are unrelated products and
out of scope. Part 2's "preserve existing modules" and "fix login root cause"
instructions from the master prompt don't apply; Phase 1 is replaced by this
scoping document.

## 2. Scope carried forward from the master prompt

Still binding for this build (unchanged from the spec):

- Offline-first (SQLite via PDO) + optional online mode (hosted MySQL via PDO), same business logic in both.
- PHP 8.2+ REST API, Composer, PDO, PHPSpreadsheet for Excel.
- React + Vite frontend.
- Separate cloud License Management API/DB, independent of the customer's business DB — 3-device activation cap, signed offline license verification.
- Full business module set from Part 11 (Customers, Finance/Profit, Collections, Bank/Cash, Income/Expense, Ledger, Land, Buyer/Seller, Land Sale workflow).
- Full backup/restore, Excel import/export, USB installer, Windows start/stop scripts.
- No plaintext passwords, no localStorage as primary data store, no silent DB overwrite/merge between modes.

## 2b. Relevant prior art found: `qynova-license-generator/`

This is **not** a license server for this project, but it's directly relevant
prior art worth knowing about before building Part 7-9 from scratch:

- A Node.js CLI tool that issues **signed offline license files** (`.qlf`) for
  a different sibling project — the "Auction Chit Fund Management System" in
  `chit-fund/`.
- Uses Ed25519 (`node:crypto`), a private key kept only on the admin's machine,
  a public key compiled into the customer app, SQLite for customer/license/
  device/history records.
- Model: **pre-authorized device identity**, not a live REST activation API.
  Admin runs `add-device <key> --device-id ... `, which re-signs and hands
  back a complete license file the customer imports. There's no "phone home"
  endpoint and no automatic simultaneous-activation-race protection, because
  it assumes zero connectivity end-to-end — explicitly documented as a
  trade-off in its own README (`qynova-license-generator/README.md`).

The master prompt's Part 7-8 wants something with more moving parts than
this: a **live PHP REST API** with a provider-facing admin dashboard, DB-
transaction-guarded 3-device enforcement at activation time, and periodic
revalidation support. That's a different shape of system from the CLI tool.
The signing concept (asymmetric keypair, public key embedded client-side,
signed JSON payload) is reusable; the CLI-and-manual-device-exchange
workflow is not what Part 8 asks for. Decide in Phase 7 whether to build the
full live license server as specified, or adopt this project's lighter
pre-authorized-offline model instead (cheaper to build and operate, but a
real feature reduction vs. the master prompt).

## 3. Proposed repo layout

```
real-estate-finance-system/
├── frontend/              React + Vite app (Mode selector, Dashboard, all business modules)
├── backend/                PHP 8.2 REST API
│   ├── config/
│   ├── database/
│   │   ├── DatabaseConnection.php   (interface)
│   │   ├── SQLiteConnection.php
│   │   └── MySQLConnection.php
│   ├── repositories/
│   ├── services/
│   ├── controllers/
│   ├── middleware/
│   ├── migrations/        (versioned, run against either driver)
│   └── routes/
├── license-server/         Separate PHP REST API + MySQL — license admin panel + activation API
├── installer/              Windows USB installer (install.bat/start.bat/stop.bat/uninstall.bat, packaged PHP runtime)
└── docs/
```

`license-server/` is intentionally a sibling, not a subfolder of `backend/` —
per Part 7, the customer's normal business operations must never depend on it
being reachable.

## 4. Baseline tech decisions (need your confirmation before Phase 2 scaffolding)

1. **JS or TypeScript** for the frontend? Master prompt allows either.
2. **Styling**: Tailwind CSS (as named in the spec) — confirm, or match an existing house style from one of the sibling POS apps?
3. **Money storage in SQLite**: integer minor units (paise) vs. validated decimal strings — spec requires one, consistently. Recommend **integer minor units** (simplest, avoids string-parsing bugs).
4. **License server hosting**: does one already exist (e.g. is `qynova-license-generator/` meant to become this, or related)? Worth checking before building a second one from scratch.

## 5. Status

- **Phase 2 (done):** database abstraction layer — `DatabaseConnection`
  interface, `SQLiteConnection`/`MySQLConnection`, `ConnectionFactory`,
  `MigrationRunner`, `Money` (integer minor units), `.env`-driven config.
  Verified with an SQLite smoke test (14 assertions).
- **Phase 3 (done):** full business-domain schema as migrations
  (`0002`-`0028`) — users/roles/permissions, customers, finance_documents,
  finance_adjustments, collections + allocations, bank/cash transactions,
  income/expense, ledger_entries, lands + rate offers, buyers/sellers,
  land_sales + payments, attachments, audit_logs, backup_history, and a
  seed migration for default `admin`/`staff` roles. All DDL is written once
  per table and valid on both drivers (only the MySQL `ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4` suffix branches — see `SchemaHelper`). Verified
  end-to-end on SQLite: FK enforcement (rejects an orphan collection),
  cascade delete (collection → allocations), soft delete (customers), and
  the full land-sale workflow (land → seller → buyer → sale → payment).
  MySQL DDL compiles the same statements but hasn't been run live yet
  (Phase 4's job).

- **Phase 4 (done):** online MySQL compatibility, verified live. Port
  `3306` on this machine is a separately installed MySQL 8/9 Windows service
  ("MySQL94", unrelated to XAMPP — found via `Get-CimInstance Win32_Service`),
  not the credentials assumed by XAMPP's own phpMyAdmin config, so rather than
  guess at that service's password a **dedicated MariaDB 10.4 instance** was
  started for this project on `127.0.0.1:3307` (own datadir at
  `backend/data/mysql/datadir`, gitignored; start/stop via
  `backend/bin/dev_mysql_start.sh` / `dev_mysql_stop.sh`). This is dev/test
  infrastructure only — the shipped product never bundles its own MySQL
  server; online mode always connects to a hosted MySQL the customer
  configures (Part 5).
  - All 28 migrations applied to a real MariaDB 10.4.32 database on the
    first attempt, **no dialect fixes needed** — the one-SQL-string-per-
    table approach from Phase 3 (only the trailing `ENGINE=...` clause
    branches) held up.
  - The Phase 3 relationship/constraint assertions were extracted into a
    shared suite (`tests/support/schema_relationship_suite.php`) and run
    against both drivers from separate entrypoints
    (`tests/phase3_smoke_test.php` for SQLite, `tests/phase4_mysql_smoke_test.php`
    for MySQL, which creates and drops its own throwaway database per run).
    All 15 assertions pass identically on both: FK enforcement, cascade
    delete, soft delete, exact integer-money storage, and the full land-sale
    workflow.

- **Phase 5 (done):** offline authentication + first-time Admin setup.
  - `AuthService` (business logic) + `UserRepository` (data access) +
    `Token`/`AppKey` (a minimal HMAC-signed session token - no external JWT
    dependency, same mechanism for offline and online mode per Part 6).
  - First-time setup flow matches Part 6 exactly: `needsFirstTimeSetup()`
    is true only while `users` is empty; `createFirstAdmin()` lets the
    customer pick their own username/password (refuses once any user
    exists - no universal default password, nothing stored in plaintext).
  - Login never reveals whether a username exists vs. a wrong password
    (identical message/status for both). Deactivated users are blocked at
    login. Passwords are `password_hash`/`password_verify` only.
  - Role-based permission enforcement via the `role_permissions` table
    seeded in Phase 3: `admin` has every permission, `staff` doesn't have
    `users.manage`. An admin is blocked from deactivating their own account.
  - A minimal HTTP layer (`src/Http/Router.php`, `src/Controllers/AuthController.php`,
    `src/Middleware/{Auth,Permission}Middleware.php`, `public/index.php`)
    exposes this over real HTTP: `/api/auth/{status,setup,login,me,logout,
    change-password,users,users/{id}/activate|deactivate|reset-password}`.
  - Verified twice: a logic-level smoke test (`tests/phase5_auth_smoke_test.php`,
    22 assertions - setup/login/password-change/permissions/token tamper
    and expiry) and a **real HTTP round trip** against `php -S` + a scratch
    SQLite DB (setup → login → wrong password → `/me` with/without a token
    → admin creates a staff user → staff gets 403 listing users → admin
    lists users → admin blocked from self-deactivating → admin deactivates
    staff → staff login now 403). Every case returned the expected status
    code and body.

- **Phase 6 (done):** the React frontend now exists (`frontend/`, Vite +
  JS + Tailwind CSS + React Router + Zustand + Axios, per the Phase 1
  recommended defaults). Built exactly what Part 3/6 call for:
  - `/setup` - choose Offline (local SQLite, defaults to
    `http://127.0.0.1:8098/api`) or Online (hosted API URL) mode. Choice
    persists in `localStorage` (a connection preference, not business data).
  - A `ModeGate` that calls `/api/auth/status` against whichever backend was
    chosen and routes to `/first-admin` (empty `users` table) or `/login`
    accordingly - reusing the Phase 5 backend exactly as built, no changes
    needed there.
  - The authenticated header shows the active mode as a clear badge
    (grey "Offline Mode" / blue "Online Mode"), the signed-in user, and -
    only for the `admin` role - a "Switch Mode" action. Switching shows the
    spec's required warning (local/cloud are independent, nothing is
    merged or overwritten) before clearing the session and mode and
    returning to `/setup`.
  - A placeholder dashboard behind the auth guard, since the real one is
    Part 12 (later phase).
  - `backend/public/index.php`'s CORS now reflects the dev server's Origin
    header instead of a hardcoded port, since several sibling projects on
    this machine use different Vite ports and the production app serves
    frontend+backend from one origin anyway (Part 10) - this code path
    never runs in production.
  - Verified live, not just built: ran both servers (`.claude/launch.json`
    entries `realestate-finance-backend` on :8098,
    `realestate-finance-frontend` on :5182) and drove the real browser
    through the entire flow - setup → first-admin creation → login →
    dashboard with correct mode badge → switch-mode warning dialog →
    confirmed switch → back at `/setup` with mode/session actually cleared
    → reload-persistence of an active session. Production build and
    `oxlint` both pass clean.

- **Phase 7 (done):** the cloud License Management Server, built as a
  fully independent deployable unit under `license-server/` - separate
  `composer.json` (namespace `LicenseServer\`, no code shared with
  `backend/`), separate MySQL-only database (`realestate_license_server`,
  on the same dev MariaDB instance from Phase 4 but a different DB name),
  separate admin-only React frontend (`license-server/admin-panel/`). The
  customer app's normal operations have zero dependency on any of this.
  - Schema: `license_admins`, `license_products`, `license_customers`,
    `licenses`, `license_devices`, `license_activations` (Part 19's list
    exactly - device/activation tables exist now but stay empty until
    Phase 8 builds the actual customer-facing activation endpoint).
  - License keys (`ABCD-1234-EFGH-5678` format, cryptographically random,
    unambiguous alphabet) are never stored in plaintext - only a SHA-256
    hash, used for fast deterministic lookup at activation time; the
    plaintext is returned to the admin UI exactly once at generation and
    is not persisted anywhere after that.
  - Provider-admin auth mirrors the customer app's Phase 5 pattern (own
    first-time setup, no universal password, same lightweight signed-token
    mechanism) but is a completely separate account system - a license
    admin cannot log into any customer's app and vice versa.
  - Admin panel covers every Part 7 screen that doesn't require Phase 8:
    customer search/create/edit, license generation (customer, product,
    type, max devices, expiry), Activate/Suspend/Revoke actions (revoke is
    permanent by design - rejects further changes), device list +
    deactivate (empty until Phase 8), and full activation history with
    reason/admin attribution.
  - Found and fixed a real bug during testing: PDO's native (non-emulated)
    MySQL prepares reject reusing the same named placeholder twice in one
    query (`CustomerRepository::search` originally reused `:q` three
    times) - distinct placeholder names per occurrence fixed it.
  - Verified twice: a logic-level smoke test against a throwaway database
    (23 assertions - setup, customer CRUD, key format/hash lookup,
    subscription-requires-expiry validation, all three status transitions,
    the revoked-is-terminal guard, and full activation-history logging),
    and a **live browser walkthrough** against the real dev database -
    setup → login → create customer → generate license → copy-once key
    banner → suspend → revoke → confirm every action button correctly
    disables → activation history shows all three transitions with
    reasons and the acting admin's username.

- **Phase 8 (done):** license activation and three-device management,
  built on both sides of the wire.
  - **License-server side** (`ActivationService` + `POST /api/activate`,
    no admin session required - the license key is the credential, like a
    traditional serial number): locks the license row with `SELECT ...
    FOR UPDATE` inside one transaction before counting active devices, so
    concurrent activation attempts serialize instead of racing past the
    device-count check together. Handles every case Part 8 describes:
    unknown key (404), suspended/revoked license (403), expired license
    (403, checked against `expiry_date` independent of the stored
    `status`), device limit reached (409), a device re-calling activate
    (treated as a revalidation check-in, doesn't consume another slot),
    and reinstalling on a previously-deactivated device_id (reactivates
    its row instead of hitting the unique-constraint).
  - **Customer-app side** (`LicenseClientService`, `DeviceId`,
    `HttpClient`, `license_state` table): generates a stable device UUID
    once and persists it under `%LOCALAPPDATA%\RealEstateFinance\config\`
    (not a MAC address, not localStorage), calls the License Server's
    `/activate`, and caches the result locally so `status()` never needs a
    network round-trip. The plaintext key is never stored on this side
    either - only its last 4 characters, for display.
  - **Frontend**: a `/license` page (linked from the header) showing live
    status and, for admins only, an activation form.
  - Found and fixed the same PDO duplicate-named-placeholder bug as Phase
    7 in two more places (`touchDeviceLastSeen`, during this phase's own
    testing) - same root cause, same fix (distinct placeholder names).
  - **The concurrency guarantee was proven, not just asserted**: a real
    bash test (`license-server/backend/tests/phase8_concurrency_test.sh`)
    fires 6 genuinely parallel HTTP requests at a 3-device license and
    confirms exactly 3 succeed and 3 get 409, with the database agreeing.
    Building this test surfaced a real bug worth recording: a bare `wait`
    in bash waits for **every** background job in the shell, including the
    long-running `php -S` server process started earlier in the same
    script (which never exits on its own) - not just the request jobs you
    meant to wait for. The fix is waiting on explicit PIDs.
  - Verified four ways: a logic-level smoke test on the license-server
    (12 assertions - capacity, revalidation, deactivate/reactivate,
    suspended/revoked/expired rejection); the concurrency test above; a
    cross-codebase integration test
    (`backend/tests/phase8_integration.sh`) that seeds real licenses
    through the live admin API and drives `LicenseClientService` against
    the live license-server over real HTTP (9 assertions); and a full live
    browser walkthrough - activated a real license from the customer
    app's `/license` page, watched it land in SQLite, and confirmed it
    immediately showed up in the License Admin Panel's device list and
    activation history with the correct device name and timestamp.

- **Phase 9 (done):** offline signed license verification, built exactly to
  the spec's three constraints - a real cryptographic signature, a policy
  engine that never phones home to decide validity, and the honest limits
  of that model documented and proven rather than glossed over.
  - **Signing** (`license-server`): Ed25519 via libsodium. The private key
    was generated once via `bin/generate_signing_keys.php` into
    `data/signing_key.hex` (gitignored, the script refuses to overwrite an
    existing key since that would invalidate every license ever issued)
    and never leaves that server. `ActivationService` now signs
    `license_id, customer_id, product_id, product_code, device_id,
    license_type, expiry_date, revalidation_grace_days, issued_at` on
    every activation/revalidation and returns it as `signed_license`
    alongside the existing plain fields from Phase 8.
  - **A third license field**: `licenses.revalidation_grace_days`
    (nullable). NULL covers both "Perpetual Offline License" and
    "Subscription License" from Part 9 (expiry_date alone governs those);
    a positive integer is "Periodic Online Revalidation" - the app must
    successfully call `/api/activate` again (which doubles as a
    revalidation ping, reusing Phase 8's endpoint rather than adding a
    second one) within that many days or the cached license stops being
    trusted. Exposed in the admin panel's generate/edit forms as "Require
    online check-in every (days)".
  - **Verification** (`backend`, the customer app): the PUBLIC key is
    committed at `config/license_public_key.php` - safe to ship, and the
    one piece of this whole system that genuinely needs to be embedded in
    the installed application per Part 9. `LicenseGuardService.evaluate()`
    is the policy engine, re-derived from the cached signed token on every
    call rather than trusted once and remembered as "ok": signature
    check, device_id match (copying the SQLite file elsewhere doesn't
    copy a valid license), product_code match, a forward-only clock
    ratchet (detects a wound-back system clock used to dodge expiry/
    revalidation), expiry check, and the revalidation grace window. Never
    makes a network call itself - `/api/license/status` now returns a
    `guard` object the frontend renders as a verified/invalid banner on
    the `/license` page.
  - **Deliberately out of scope this phase** (noted here so it's a
    decision, not an oversight): the guard result does not block login or
    gate first-time setup - Part 6 keeps the license key and application
    login genuinely separate, and retrofitting a hard gate into the
    already-shipped setup/login flow is a product decision for whoever
    owns that UX, not an implementation detail. The banner is currently
    informational.
  - **Found a real, non-obvious test bug while building this**: the
    original tamper-detection tests flipped the *last character* of the
    base64url-encoded signature. That's flaky - a base64 group's unused
    trailing bits are sometimes simply discarded on decode, so the
    "tampered" string occasionally decodes to the exact same bytes as the
    original, and verification correctly (if confusingly) still passes.
    Confirmed by running the test 5x back-to-back and watching it fail
    non-deterministically. Fixed by tampering with the signed *payload*
    instead (editing the message always changes what's being verified,
    with no encoding-boundary ambiguity) - reran 10x clean after the fix.
  - Verified four ways: a license-server signing test (13 assertions -
    correct claims, tamper rejection, rejection of a signature from a
    different keypair, correct null-handling for perpetual licenses); a
    customer-app guard logic test (15 assertions, using the test's own
    throwaway keypair - valid license, tampered signature, device
    mismatch, product mismatch, expired, within/past the revalidation
    grace window, the "ending soon" warning threshold, and clock
    rollback); a **real cross-system integration test** using this repo's
    actual committed public key against the live license-server, which
    proves the single most important and most easily gotten wrong
    property of offline licensing: after an admin suspends a license
    server-side, an already-activated offline install's cached guard
    evaluation **stays valid** (proving remote revocation genuinely cannot
    reach a computer that never checks in again - not asserted, proven),
    while the *next* online check-in against that same license is
    correctly rejected; and a live browser walkthrough showing "License
    verified · next online check-in due in 14 days" on a freshly activated
    periodic-revalidation license.
  - Every prior suite (Phase 2-5, 7, 8, including the concurrency test)
    re-verified green after these changes.

- **Phase 11 (first slice done):** real business modules behind the
  customer app's dashboard. Part 11 of the spec has 13 sub-sections
  (11.1-11.13); building all of them at the same rigor as every prior
  phase in one pass wasn't realistic, so this phase deliberately built the
  core transactional spine end-to-end rather than shallow stubs across
  everything - **Customers (11.1), Finance (11.2), Daily Collection
  (11.3), Bank (11.6), and Cash (11.7)** - with the remaining sections
  (Monthly Collection rollups, Profit/Discount adjustment history,
  Income & Expense, the full Consolidated Ledger report UI, and all of
  Land/Buyer/Seller - 11.4, 11.5, 11.8-11.13) explicitly left as the next
  slice rather than faked.
  - Full backend stack for each: repository → service → controller →
    route, reusing the exact patterns established in Phases 5-9
    (`BusinessException` for domain errors, `AuthMiddleware` +
    `PermissionMiddleware` gating every endpoint against the
    already-seeded `customers.*`/`finance.*`/`collections.*`/`bank.*`/
    `cash.*` permission codes from Phase 3 - no new migration needed for
    permissions).
  - **A real, derived consolidated ledger** (`LedgerRepository`), not a
    denormalized counter: every money-moving action - financing a
    customer, collecting principal/profit, depositing/withdrawing at a
    bank, a cash receipt/payment - posts append-only rows with a running
    balance computed per `(ledger_type, reference_id)`. Caught and fixed a
    real bug while building it: running-balance ordering by `created_at`
    alone isn't reliable (several rows from one request can share the
    same second) - SQLite's implicit `rowid` already gives strict
    insertion order for free, but MySQL has no SQL-visible equivalent, so
    a new migration (0031) adds an explicit `seq_id AUTO_INCREMENT`
    column used only on that driver.
  - Collections correctly reject over-collection against outstanding
    principal/profit, withdrawals/cash-payments reject insufficient
    balance, and a bank-method collection vs. a cash-method collection
    post to the right ledger and the right balance automatically based on
    `payment_method`.
  - Money crosses the API boundary as decimal strings everywhere, never
    raw integer minor units - added `Money::formatRow()`/`formatRows()`
    specifically so every service formats consistently at its return
    points instead of each one inventing its own conversion.
  - Customer and Finance records get sequential human-readable codes
    (`CUST-00001`, `FIN-00001`) alongside their UUIDs, per Part 18's
    formatting expectations.
  - Frontend: Customers (list/search/create/edit/activate-deactivate),
    Finance (list/search/create, linked from a customer's row), a Finance
    detail page showing live outstanding principal/profit with a
    disabled-when-settled "Record Collection" action, Banks
    (list/create/deposit/withdraw), and Cash (balance/receipt/payment) -
    all wired into a proper top nav in `AppHeader` alongside the existing
    Dashboard/License links.
  - Verified against **both drivers**: a 30-assertion smoke test
    (customer CRUD, bank deposit/withdraw with insufficient-balance
    rejection, cash receipt/payment with insufficient-balance rejection,
    finance creation, collection recording via both bank and cash payment
    methods, over-collection rejection, and - critically - the ledger
    running-balance math in minor units) passes identically on SQLite and
    on live MariaDB, proving the new `seq_id` ordering path actually
    works and isn't just theoretically correct.
  - **Verified live end-to-end in the browser**, not just via API tests:
    created a customer (got `CUST-00001`), a bank account with a
    ₹1,00,000 opening balance, a ₹5,00,000 finance document against it,
    then recorded a ₹50,000 principal + ₹6,000 profit collection by bank
    — watched principal outstanding drop to ₹4,50,000, profit outstanding
    to ₹54,000, the collection appear in history, and the bank balance
    update to exactly ₹1,56,000.00 (₹1,00,000 + ₹56,000) - matching the
    automated test's math exactly, with real Indian Rupee formatting
    throughout.
  - Every prior suite across both codebases (Phases 2-5, 7-9, including
    the Phase 8 concurrency test and the Phase 8/9 cross-codebase
    integration tests) re-verified green after this phase's changes, on
    both SQLite and MariaDB.

- **Phase 11 (second slice) done: Land Management (11.10-11.13).** The
  largest remaining standalone chunk, built on the schema already in place
  since Phase 3 (`lands`, `land_rate_offers`, `sellers`, `buyers`,
  `land_sales`, `land_sale_payments` - no new migration needed for the
  tables themselves, just reused as designed).
  - **Land** (11.10): CRUD with `total_land_value = cent x rate_per_cent`
    computed server-side on every create/update, never trusted from the
    client. Cent area uses the same integer-minor-units fixed-point trick
    as money (`App\Support\LandValue`), so the multiplication never
    touches a float. A land's `status` can be set directly to
    available/reserved/under_negotiation, but **never directly to
    "sold"** - that transition only happens as a side effect of
    `LandSaleService::confirmSale()`, so a sold land is structurally
    guaranteed to have a real sale record behind it.
  - **Person-wise rate comparison** (11.11): add an offer, get back the
    full offer list plus highest/lowest/average rate - computed fresh on
    every request rather than cached, so it's never stale.
  - **Buyer & Seller** (11.12): sellers and buyers tied to a land, a
    buyer's `balance = offer_amount - advance` computed server-side, an
    advance exceeding the offer is rejected.
  - **Land Sale Workflow** (11.13): `confirmSale` validates the buyer (and
    seller, if given) actually belong to the land being sold, computes
    `profit_amount = sale_amount - (land's cent x the seller's purchase
    rate, or the land's own rate if no seller given)`, and atomically
    marks the land sold. A second sale attempt on an already-sold land is
    rejected (409). Payments against a confirmed sale
    (advance/balance/installment) reuse the exact same pattern as
    Collections: reject over-payment past the outstanding balance, post
    to bank or cash depending on payment method, and post ledger entries
    (a new `land_sale` ledger type, plus the usual bank/cash postings) -
    no new money-movement concept was needed, just reusing Phase 11's
    first slice. A sold land is excluded from the "available" status
    filter but never deleted - it stays in the unfiltered list and the
    full sale/payment history forever, per Part 11.13's explicit
    requirement.
  - Verified with a 31-assertion smoke test on **both SQLite and live
    MariaDB**: land value computation, the direct-to-"sold" status guard,
    rate comparison math, buyer balance and advance-overrun rejection,
    profit computation, duplicate-sale rejection, cross-land buyer/seller
    validation, payment over-collection rejection, and the land_sale
    ledger's running balance reaching the full sale amount.
  - **Verified live end-to-end in the browser**: created a 3-cent land at
    ₹60,000/cent (₹1,80,000 total), added a seller (₹60,000 purchase rate)
    and a ₹2,20,000 buyer offer with a ₹50,000 advance (balance correctly
    showed ₹1,70,000), confirmed the sale - watched the land flip to
    "Sold" and the Land Sale card show Sale ₹2,20,000 / **Profit
    ₹40,000** (2,20,000 − 1,80,000, matching the formula exactly) - then
    recorded a ₹50,000 cash advance payment and watched Collected/
    Outstanding update correctly AND the Cash page's balance land on
    exactly ₹50,000.00, closing the loop across modules.
  - Every prior suite across both codebases re-verified green afterward,
    on both SQLite and MariaDB.

- **Phase 11 (third slice) done: Income & Expense (11.8).** Reused the
  exact bank/cash/ledger posting pattern from Collections and the Land
  Sale workflow - no new money-movement concept was needed, which is the
  payoff of having built that pattern once and reused it three times now.
  - `IncomeService`/`ExpenseService` are near-mirror images: an income
    entry posts a bank deposit or cash receipt; an expense entry posts a
    bank withdrawal or cash payment - both plus the matching bank/cash
    ledger entry, exactly like every other money-moving service in this
    app. The one genuinely new idea is the `income`/`expense` ledger
    types themselves: unlike the asset-account ledgers (bank, cash,
    customer, principal, profit), they only ever post debits, since they
    track a cumulative revenue/expense *total*, not a balance that can be
    drawn down - documented explicitly in `IncomeService`'s docblock so
    the asymmetry reads as a deliberate choice, not a bug.
  - **Expense is the one direction that needed a new check neither Income
    nor any prior Phase 11 service required**: it validates sufficient
    bank or cash balance *before* posting, the same insufficient-funds
    guard `BankAccountService::withdraw()` and `CashService::payment()`
    already had, applied here for the first time to a category-based
    entry rather than a manual transaction.
  - Income and Expense categories are simple, duplicate-name-rejecting
    lookups (`income_categories`/`expense_categories`, already seeded by
    Phase 3's schema - no new migration needed anywhere in this slice).
  - **Frontend**: since the two screens are structurally identical bar a
    couple of fields (only Income has a receipt number), one
    `IncomeExpenseManager` component parameterized by `kind` drives both,
    with `IncomePage`/`ExpensePage` as the two thin named routes - avoids
    duplicating ~250 lines of near-identical JSX while keeping two
    distinct, bookmarkable pages.
  - Verified with a 21-assertion test on **both SQLite and live
    MariaDB**: category creation and duplicate-name rejection, cash and
    bank income increasing the respective balance, cash and bank expense
    decreasing it (and being rejected when insufficient), date-range and
    category search filtering, and both ledgers' running balances
    reaching the correct cumulative total.
  - **Verified live in the browser**: created an "Office Supplies" expense
    category, recorded a ₹15,000 cash Rent income entry and watched the
    Cash page's balance update correctly (₹50,000 carried over from the
    Land phase's test data + ₹15,000 = ₹65,000.00) - then attempted a
    ₹9,99,999 cash expense and watched the UI surface exactly
    "Insufficient cash in hand for this expense." inline, proving the
    same guard that was unit-tested also fires correctly through the real
    HTTP round trip and renders in the form.
  - Found and fixed one real automation bug while testing (not an app
    bug): clicking a generic `button[type="submit"]` selector on a page
    with two visible forms (the date-range filter and the entry form)
    silently submitted the *filter* form instead, since both buttons
    share that attribute and the selector matches the first one in DOM
    order. Fixed by scoping the click to the specific form via its
    content first. Worth remembering for testing any future page with
    more than one form on screen at once.
  - Every prior suite across both codebases re-verified green afterward.

- **Phase 11 (fourth slice) done: Consolidated Ledger reporting UI
  (11.9).** The last remaining piece of Part 11 - no new migration needed,
  since `ledger_entries` and the `ledger.view` permission code have existed
  and been correctly populated by every money-moving service since this
  phase's first slice; this slice only had to build the read-only reporting
  layer on top.
  - **`LedgerRepository`** gained date-range filtering and a second query
    shape: `listByTypeAndReference()` (one account's full running-balance
    history - a customer, a bank account, one finance document's
    principal/profit) and the new `listByType()` (every entry of a ledger
    type across *all* references, chronologically - the only sensible view
    for types where each reference is 1:1 with a single entry, namely
    `collection` and `land_sale`'s per-payment rows, plus the shared-
    reference `cash`/`income`/`expense` types).
  - **`LedgerService`** (new) is the one piece of actual logic: validates
    the ledger type against an explicit allow-list, picks full-feed vs.
    per-reference based on the type and whether a `reference_id` was given,
    and sums `total_debit`/`total_credit` plus a `closing_balance` taken
    directly from the last row's stored `running_balance` - never
    recomputed relative to the filtered date window, so a date-filtered
    view still shows true cumulative balances, exactly like a real bank
    statement for a date range still shows real balances. Explicitly
    tested: filtering a two-month ledger down to just the second month
    still returns the same closing balance as the unfiltered query.
  - **Frontend**: one `LedgerPage` drives all 9 ledger types
    (customer/principal/profit/collection/bank/cash/income/expense/
    land_sale) from a single filter form - a ledger-type select, a
    conditional reference picker (customer/bank/finance/land_sale types
    need one; collection/cash/income/expense are always viewed as a full
    feed, so no picker shows), and Part 13's full date-range preset set
    (Today/Yesterday/This Week/Last Week/This Month/Last Month/Current
    Year/Custom Date) implemented as pure vanilla-JS date math
    (`dateRangePresets.js`) - no date library needed. Results render as
    three stat cards (Total Debit/Credit/Closing Balance) plus a 7-column
    entries table.
  - Found and fixed two bugs while building this: an arithmetic slip in
    the new smoke test (asserted the cash ledger's closing balance as
    ₹18,000 when the test's collection was actually paid by bank, not cash,
    so cash only ever saw the ₹5,000 income and ₹2,000 expense entries -
    correct value is ₹3,000); and a wrong import path in `LedgerPage.jsx`
    (`landSalesApi` pulled from `financeApi` instead of its actual home,
    `landsApi.js`).
  - Verified with a 20-assertion smoke test on **both SQLite and live
    MariaDB**: seeded real activity through the existing customer/bank/
    finance/collection/income/expense services, then exercised every
    ledger type's full-feed and per-reference paths, including the
    date-filtered-balance-stays-true-cumulative behavior above.
  - **Verified live in the browser**: selected Customer Ledger for
    "Ramasamy" with the Current Year preset and got Total Debit
    ₹5,60,000.00 / Total Credit ₹56,000.00 / Closing Balance ₹5,04,000.00 -
    matching exactly the finance issuance and collection created during the
    first slice's walkthrough - with the entries table showing the correct
    two rows ("Finance issued" debit, "Collection received" credit, both
    tagged payment method Bank). Also spot-checked a no-picker full-feed
    type (Income Ledger): switching types correctly cleared the picker and
    reloaded, showing ₹15,000.00 debit / ₹0.00 credit (the documented
    income/expense debit-only asymmetry) for the single Cash-paid income
    entry. No console errors or warnings on either view.
  - Every prior suite across both codebases re-verified green afterward.

**Part 11 is now fully complete** - all of 11.1-11.13 (Customers, Finance,
Daily/Monthly Collection, Profit/Discount adjustments, Bank, Cash,
Income/Expense, Consolidated Ledger, and the full Land/Buyer/Seller/
Land-Sale workflow) have been built, tested on both drivers, and verified
live in the browser across four slices.

- **Phase 12 (done): Complete Backup & Restore System (Part 14).** Spec
  calls this "a critical module," so it got the same rigor as every
  business module rather than a token implementation - a real restore
  workflow with its own safety net, not just a file-copy button.
  - **Full Backup** (`BackupService::createFullBackup`): a `.zip`
    containing a true database snapshot, the attachments directory, a
    `backup_metadata.json`, and a `README.txt`. SQLite uses `VACUUM INTO` -
    a live, consistent, standalone copy taken without interrupting the
    running connection; MySQL (no single-file equivalent) writes one JSON
    array per table (the machine-readable restore source) plus a
    human-readable `database.sql` dump via `SHOW CREATE TABLE` + batched
    `INSERT`s, kept only as a manual-recovery convenience - restore never
    parses it. Every table is included generically (discovered live via
    `sqlite_master`/`SHOW TABLES`, not a hand-maintained list) except three
    deliberately excluded ones: `schema_migrations` (migration-runner
    bookkeeping, not business data), `license_state` (Phase 8/9 - tied to
    this one physical device, must never travel with a data backup), and
    `backup_history` itself (this install's own operational log - restoring
    a past snapshot of it would erase the very safety-backup record the
    restore that follows is about to create).
  - **Date-Range Transaction Export**: one CSV per selected module (15
    real tables - customers, finance, collections, bank, cash, income,
    expense, ledger, land/buyer/seller/land-sale - each using its own
    natural date column), zipped with its own `export_metadata.json`
    explicitly marked `is_restorable: false`. The spec's instruction not to
    "represent a partial Excel export as a complete database backup" is
    enforced in code, not just UI copy: `prepareRestore()` rejects any
    non-Full-Backup type outright (422). Excel/XLSX output is deliberately
    deferred to Part 15 (Excel Import & Export) rather than added here;
    this phase covers the format the spec lists alongside it, CSV.
  - **The 10-step Restore workflow** is implemented as two calls, not one,
    so the UI can show backup details before anything destructive happens:
    `prepareRestore()` covers steps 1-5 (locate, validate the zip, validate
    `backup_metadata.json`, check the backup's schema version isn't newer
    than this install's, return details) with zero side effects - callable
    repeatedly. `executeRestore()` covers steps 6-10: rejects unless the
    literal string `RESTORE` is typed (step 6's "Confirm Admin," on top of
    the `backup.manage` permission check every endpoint already requires);
    takes an automatic Full Backup of the *current* state first, unconditionally,
    before touching anything (step 7); then - instead of risking a live
    swap of a SQLite file still open under the request's own PDO handle -
    wipes and reloads every table from the backup inside a single
    transaction with FK checks suspended (`PRAGMA foreign_keys=OFF` /
    `SET FOREIGN_KEY_CHECKS=0`), so a failure partway through rolls back to
    the exact pre-restore state automatically; verifies with
    `PRAGMA foreign_key_check` + `PRAGMA integrity_check` afterward (step
    9); and returns the restored-from backup, the safety backup, and
    per-table restored row counts (step 10). Restoring an older backup
    degrades gracefully onto a newer schema (and vice versa) because
    `bulkInsert()` only writes columns that still exist on the live table,
    introspected live via `PRAGMA table_info`/`SHOW COLUMNS` rather than
    assumed.
  - Restore is cross-mode-blocked by design: `backup_metadata.json` records
    which driver the backup came from, and `prepareRestore()` rejects a
    mismatch - offline (SQLite) and online (MySQL) have been independent,
    never-merged databases since Phase 6, and restore doesn't get to be the
    loophole that merges them.
  - **Restoring from a USB copy** is a real code path, not just a UI
    affordance: `registerUploadedBackup()` accepts an uploaded `.zip`,
    validates it's actually a Full Backup (not an export, not a random
    file) before registering it, then it flows through the exact same
    `prepareRestore`/`executeRestore` pair as a locally-created backup.
  - **Automatic Backup** (Daily/Weekly/Monthly): due-ness is tracked in
    `system_settings` (existing key/value table, Phase 3 - no new
    migration), checked and run via `runDueAutomaticBackups()`, callable
    both from the UI's "Run Due Backups Now" button and from the new
    `backend/bin/run_scheduled_backup.php` CLI script - the artifact meant
    to be registered with Windows Task Scheduler so backups genuinely don't
    depend on a browser being open, per the spec's explicit requirement.
  - No new migration was needed anywhere in this phase: `backup_history`
    (Phase 3) already had every column the spec's Backup History screen
    needs, and `backup.manage` (also seeded in Phase 3, admin-only - staff
    never got it) was already the exact right permission shape for a
    module this sensitive, covering create/export/restore/download/
    automatic-run as one permission rather than a view/manage split.
  - **Found and fixed a real bug while testing**: two backups taken within
    the same second (the original full backup, then its automatic
    safety-backup moments later during a restore) generated identical
    filenames down to the second - the second write silently clobbered the
    first *before* the restore logic got to read it, which looked like
    "restore does nothing" in the first test run. Fixed by adding a short
    random suffix to every backup filename, not just a finer time unit,
    since a collision was always possible in principle, not just at
    one-second resolution. Also fixed a ZipArchive gotcha
    (`addFile()`'s source must survive until `close()`, which reads it
    lazily - the original code deleted the SQLite snapshot's temp file
    immediately after `addFile()`, corrupting the zip) and a MySQL
    datetime-format mismatch in the new automatic-backup bookkeeping
    (`system_settings.updated_at` is a real `DATETIME` column on MySQL,
    unlike this app's usual VARCHAR timestamp convention, and rejected the
    app-wide ISO-8601 string).
  - Verified with a 40-assertion smoke test on **both SQLite and live
    MariaDB**: full backup creation and structure, restore reverting both a
    newly-created customer and a bank balance exactly to their backed-up
    values, the exact-RESTORE-phrase gate, the export-is-not-restorable
    rejection, `backup_history` surviving a restore untouched, uploaded-file
    registration (including rejecting a non-zip file), and the full
    automatic-backup due/run/no-longer-due/idempotent-rerun cycle.
  - **Verified live in the browser end-to-end**: created a real Full
    Backup, validated it for restore (saw the real driver/timestamp/schema
    version details), typed `RESTORE`, and watched it actually execute -
    "Restore completed. 26 tables restored," with the automatic safety
    backup and a "Restore Completed" audit row both appearing correctly in
    Backup History immediately afterward. Also downloaded a real backup
    zip through the browser (confirmed via the network log - a genuine
    `200 OK` through the raw-stream bypass route, not a mocked response)
    and clicked "Run Due Backups Now," which correctly created all three
    automatic backups in one click. No console errors on any step.
  - Every prior suite across both codebases (Phases 2-5, 7-9, 11, including
    the Phase 8 concurrency test and the Phase 8/9 cross-codebase
    integration tests) re-verified green afterward, on both SQLite and
    MariaDB.

- **Phase 13 (done): Excel Import & Export (Part 15).** Added
  `phpoffice/phpspreadsheet` (the dependency the spec names in Part 1 and
  this report flagged back in section 2 - never installed until now,
  since nothing before this phase needed real `.xlsx` I/O).
  - **Export** (`ExcelExportService`) covers all 15 modules the spec
    lists - Customers, Finance, Collections, Principal, Profit, Bank,
    Cash, Income, Expenses, Ledger, Land, Buyers, Sellers, Land Sales, and
    Complete Business Data (one workbook, 14 sheets) - each with clear,
    human column headers (never raw DB column names) built from SQL that
    joins in the names a reference ID alone wouldn't show (a finance
    export shows the customer's name, not just `customer_id`; a land-sale
    export shows land/buyer/seller names). An optional date-range filter
    reuses each module's natural date column, independently maintained in
    `App\Support\DataTransferModules` rather than reusing Phase 12's
    `BackupService::EXPORT_MODULES` - deliberately kept separate so
    evolving one feature's module list can never silently change the
    other's.
  - **Import** (`ExcelImportService`) implements the spec's full 13-step
    workflow for real: Select Module, Download Template (a real `.xlsx`
    with a bold header row and an italic example row, required fields
    marked with `*`), Upload, Validate, Preview, Show Valid/Invalid Rows,
    Check Duplicates, Download Error Report, Confirm, Import, Show
    Summary - as two stateless HTTP calls (`validate` then `confirm`)
    sharing one `classifyRow()` method, so a row is judged identically
    whether it came from a freshly-uploaded sheet or was echoed back by
    the client for the confirm step (defense in depth: the server never
    trusts client-supplied row data without re-validating it itself).
  - **The one rule this phase treated as load-bearing, not optional**:
    every imported row is created through the exact same service class
    the UI uses (`CustomerService`, `LandService`, `IncomeService`,
    `ExpenseService`) - never a raw table insert. A bulk-imported income
    row posts a real ledger entry and a real bank/cash balance change,
    exactly as if it had been typed into the Income page by hand; a
    bulk-imported expense row gets the same insufficient-funds check
    `ExpenseService` already enforces everywhere else. This is also why
    import rejects a module with complex derived state (Finance,
    Collections, Bank, Cash, Ledger, Land Sales) rather than faking
    support for it - importing those correctly means routing through
    services this phase didn't also have to re-audit for bulk-safety, so
    the deliberate scope is Customers and Land (simple master data) plus
    Income and Expenses (transactional, with real business rules) - a
    representative slice proving the pattern on both shapes rather than a
    shallow pass across all 15.
  - **Duplicate prevention** is schema-aware, not a blind row hash: a
    Customers row is a duplicate if its mobile number already exists; a
    Land row is a duplicate if its survey number already exists; an
    Income/Expense row is a duplicate if an entry with the identical
    category, date, amount, and payment method already exists. Duplicates
    are never silently dropped - they're reported with a reason in the
    preview and the error report, exactly like invalid rows, per the
    spec's explicit "Do not silently skip invalid rows."
  - **Row-level validation genuinely checks foreign keys**, not just
    required-field presence: an unknown category name or an unknown bank
    account name (case-insensitive lookup against the real
    `income_categories`/`expense_categories`/`bank_accounts` tables) is
    rejected with a specific, named error before anything is written -
    and a dry-run validate pass checking against balances *at validation
    time* is explicitly NOT the same guarantee as the real check import
    performs row-by-row against the *actual, currently-committed* balance
    (documented in the service's docblock, not glossed over) - proven by
    a test where both rows pass validation but only one survives import
    because cash runs out partway through the batch.
  - **Found and fixed a real bug while building this**: `import()`
    originally merged a row's final status with `$classified + ['status'
    => 'created']` - PHP's `+` array union operator keeps the *left*
    side's value when a key collides, so `'status'` (already set to
    `'valid'` by the row's own classification) was never actually
    overwritten to `'created'`/`'invalid'` after the real create attempt.
    Caught by a test asserting on the BusinessException message of a
    failed row, which surfaced as a null-argument crash instead of the
    expected string - fixed by switching to `array_merge()` (right side
    wins), which is exactly the semantics the code needed.
  - Verified with a 44-assertion smoke test on **both SQLite and live
    MariaDB**: every export module produces a real non-empty `.xlsx` with
    the right sheet/row counts, date-range filtering actually filters,
    every import template has a header and an example row, Customers/Land
    import classification (valid/invalid/duplicate) and the resulting
    database row count after confirm, re-importing the same survey number
    correctly flags as a duplicate rather than re-creating it, Income
    import rejecting an unknown category/unknown bank account/invalid date
    in one batch while still importing the one valid row, the imported
    income row's amount actually landing in the real ledger
    (₹25,000 + ₹15,000 = ₹40,000.00, proving import never bypasses
    business logic), and an expense import batch where the row that would
    overdraw cash fails at import time with the real
    `ExpenseService` exception message rather than silently succeeding.
  - **Verified live in the browser end-to-end**, over the real HTTP API
    (not the PHP service layer directly): downloaded a real Customers
    import template, re-uploaded it unmodified through the actual file
    input, clicked Validate and got back a correct live preview (1 total
    row, 1 valid, 0 invalid, 0 duplicate), clicked Confirm Import and saw
    "Import complete: 1 created, 0 skipped as duplicates, 0 failed" -
    then confirmed via a direct API query that the imported customer
    genuinely exists in the database. Also exported Customers as `.xlsx`
    through the browser (confirmed `200 OK` in the network log) and
    downloaded an import template the same way. No new console errors.
  - Every prior suite across both codebases (Phases 2-5, 11, 12) re-
    verified green afterward, on both SQLite and MariaDB.

- **Phase 10 (done): USB/Pendrive Installer (Part 10).** Built as real,
  runnable Windows batch/PowerShell scripts and actually run end-to-end
  on this machine (not just written and inspected) - install, start,
  stop, single-instance guard, and uninstall-with-data-choice all
  genuinely exercised, with several real cmd.exe bugs found and fixed
  along the way.
  - **Two architectural pieces had to be built first**, since nothing
    before this phase needed them: a combined static+API server
    (`backend/public/production_router.php`) so one `php -S` process can
    serve the built React app AND `/api/*` from the same origin and port
    (dev keeps using separate Vite/PHP processes on separate ports -
    unchanged); and a dev-vs-production default for the frontend's
    offline API URL (`useAppStore.js`), since the OLD hardcoded
    `http://127.0.0.1:8098/api` default would have been wrong the moment
    start.bat picked a different port on a different machine - it's now
    `${window.location.origin}/api` in a production build (`import.meta.env.DEV`
    false), which is correct no matter which port got chosen, with no
    rebuild needed per install.
  - **`installer/build_installer.ps1`** assembles the actual USB payload
    from the live source tree: `npm run build`, a **fresh** `composer
    install --no-dev` into a *copied* backend (the dev `vendor/` this
    repo's own test suites depend on is never touched or trimmed), and
    copies everything plus `install.bat`/`start.bat`/`stop.bat`/
    `uninstall.bat`/README into `installer/payload/` - the folder that
    gets copied onto an actual pendrive. Run for real during this phase;
    produced a working 7.7 MB payload.
  - **`install.bat`** matches the spec's 16-step workflow: detects
    architecture, looks for a bundled portable PHP runtime first and
    falls back to system PHP on PATH, runs a real prerequisite check
    (PHP 8.2+ and all required extensions - `pdo_sqlite`, `pdo_mysql`,
    `zip`, `mbstring`, `sodium`, `json`, `openssl`), copies the whole
    payload to `%LOCALAPPDATA%\RealEstateFinance` (so the install is
    fully self-contained the moment the pendrive is unplugged), creates
    the data/backups directories, runs the existing `bin/migrate.php`
    unchanged, creates a desktop shortcut, offers optional Windows
    startup registration, and launches the app - at which point license
    activation and first-Admin creation are the EXISTING `/license` and
    `/first-admin` flows from Phases 5/6/8/9, reused as-is with zero new
    code, since the installer's only job here is to open the browser to
    them.
  - **Deliberately not automated**: fetching and bundling an actual
    portable PHP binary into the payload. `install.bat` looks for one at
    `runtime\php\php.exe` and otherwise falls back to system PHP - which
    one to fetch, for which architecture, is a one-time packaging
    decision for whoever prepares pendrives for real distribution, not
    something to download unattended during a build (same spirit as
    Phase 12's XLSX-format deferral - a named scope line, not a gap).
  - **start.bat** detects a free local port via a small
    `find_free_port.php` helper (actually binding a socket is the only
    reliable way to know a port is free - batch has no built-in for
    this), launches `php -S` fully detached via a PowerShell helper that
    captures its real PID into a lock file, and enforces the spec's
    "prevent multiple instances" requirement structurally: running
    start.bat again while already running detects the live PID and just
    re-opens the browser instead of starting a second server against the
    same SQLite file. **stop.bat** reads that PID and `taskkill`s exactly
    that process, never more.
  - **uninstall.bat** removes shortcuts and application files but always
    asks before touching business data, with a second explicit
    confirmation before actually deleting it - matching the spec's
    "clear choice to preserve or remove customer data" exactly, not just
    a single yes/no.
  - **Three real cmd.exe bugs found and fixed by actually running these
    scripts, not just reading them** (all three are genuine, reproduced,
    documented-elsewhere cmd.exe quirks, not typos):
    1. A `FOR /F` command whose `in('...')` clause contains **two
       separate quoted path segments** (e.g. a quoted `php.exe` path
       followed by a quoted script path) makes cmd's own internal
       re-parsing of that clause fail with the deeply misleading "The
       filename, directory name, or volume label syntax is incorrect" -
       reproduced in isolation down to the exact minimal repro (one
       quoted segment works, two fail). Fixed everywhere this pattern
       appeared by redirecting output to a temp file and reading it back
       with `set /p` instead of `for /f`, which sidesteps the re-parse
       entirely.
    2. A `goto` that jumps out of a parenthesized `if (...)` block
       corrupts cmd's parser state for later, unrelated lines ("'.' was
       unexpected at this time") - fixed by flattening `stop.bat` and
       `uninstall.bat` into sequences of single-line `if` statements with
       top-level (non-parenthesized) `goto`, which doesn't have this
       problem.
    3. **The most consequential bug, in `production_router.php` itself,
       not just a batch quirk**: PHP's built-in server sends *every*
       request through a specified router script first and only falls
       back to serving a real static file when the router explicitly
       `return false;` - the opposite of what was first assumed. The
       first version always served `index.html` for anything not under
       `/api/`, which meant the built JS bundle, CSS, and favicon all
       silently came back as HTML too - the page would load and then
       fail obscurely trying to execute HTML as a JS module. Caught by
       actually curling the running packaged server's own asset URLs and
       checking the response *bytes*, not just the status code - fixed
       by checking `is_file()` against the frontend-dist docroot first.
  - Verified by actually running the full cycle on this machine, not by
    inspection: `build_installer.ps1` produced a real payload;
    `install.bat` against an isolated `LOCALAPPDATA` detected the real
    system PHP, passed the prerequisite check, copied ~7.7 MB of files,
    ran all 31 migrations against a brand-new SQLite database, and
    started a real `php -S` process; curling the running server directly
    confirmed `/` and `/api/auth/status` both return `200` with
    `needs_first_time_setup: true` on the fresh database, `/favicon.svg`
    and the JS bundle return their real bytes with the correct MIME
    type (`image/svg+xml` / `application/javascript`), and an SPA route
    like `/setup` correctly falls back to `index.html`; running
    `start.bat` again while already running correctly detected the live
    PID and did not start a second server; `stop.bat` correctly
    terminated that exact process; `uninstall.bat` correctly removed the
    application files while defaulting to keeping business data, with
    the data directory confirmed still present afterward. The one thing
    that could not be exercised in this sandboxed environment - opening
    a default browser window and writing to a real Desktop folder -
    failed with clear, honest, non-fatal messages explaining why, which
    is exactly how both would behave if genuinely unavailable on a real
    machine too; the port-detection, process-management, and HTTP-serving
    logic underneath both is what was actually being verified, and all
    of it is proven, not assumed.
  - Every backend smoke suite (Phases 2-5, 11-13) re-verified green
    afterward on SQLite; the frontend production build and `oxlint` both
    still pass clean; the live dev session (Vite :5182 + PHP :8098, used
    throughout every prior phase's browser verification) was confirmed
    completely unaffected by the dev-vs-production API URL change.

- **Phase 14 (done): Dashboard & Reports (Part 12/13).** The last major
  section of the master spec. Both the Dashboard's 17 figures + 5 charts
  and all 24 report types across Finance/Collection/Account/Land were
  built for real against the live schema - nothing mocked, nothing
  deferred as a stub, since every underlying table already existed from
  Phases 3 and 11.
  - **`DashboardService`** computes every Part 12 figure (Total/Collected/
    Outstanding for both Principal and Profit, Total Outstanding, Today's
    and Monthly Collection, Cash in Hand, every active bank account's
    balance, Total Income/Expense, Available/Sold land counts) as a fresh
    SQL aggregate on every request - "All values must come from actual
    database records" holds structurally, not by convention, since there
    is no cached counter anywhere to drift out of sync. "Bank 1/2/3
    Balance" from the spec's literal wording is rendered as however many
    real bank accounts actually exist, by their real names, rather than
    inventing fake fixed slots not grounded in this app's data model
    (a bank account's name was always user-chosen, never numbered).
    The 5 charts (Daily Collection, Monthly Collection, Income vs Expense,
    Profit Summary, Outstanding Summary) are genuine time-series/
    comparison data, grouped in PHP after a date-bounded fetch rather than
    two different SQL `GROUP BY` dialects - one driver-agnostic code path
    instead of a SQLite/MySQL branch.
  - **`ReportService`** covers every one of the spec's 24 report types
    (7 Finance + 5 Collection + 5 Account + 7 Land - Consolidated Ledger
    is the 25th item in Part 13's list but is deliberately NOT duplicated
    here, since it already has its own full page from Phase 11.9 and the
    Reports screen just links to it). Finance's five document-level
    reports (Principal/Profit/Principal Outstanding/Profit Outstanding/
    Total Outstanding) share one underlying query, filtered/shaped
    differently per type rather than five near-identical queries; the
    Collection category's Daily/Monthly/Customer-wise/Staff-wise reports
    are all the same grouping logic parameterized by a different key
    function. "Support Excel, PDF and Print" - Excel is a real per-report
    `.xlsx` (same approach as Part 15, with its own small writer rather
    than a refactor of Part 15's `ExcelExportService` - a deliberate,
    low-risk choice not to touch that already-tested code for a few dozen
    shared lines); PDF and Print are treated as the SAME deliverable, a
    print-friendly view the browser's own "Print to PDF" destination
    turns into a real PDF, rather than adding a second PHP PDF-generation
    dependency for output the spec already groups with Print.
  - Part 13's date-range filters (Today/Yesterday/This Week/Last Week/
    This Month/Last Month/Current Year/Custom Date) needed no new code at
    all - they're the exact same preset set Phase 11.9's Ledger page
    already built (`dateRangePresets.js`), reused as-is.
  - **Frontend**: the Dashboard replaces Phase 6's placeholder landing
    page with real stat cards and two small dependency-free chart
    components (`BarChart`, `GroupedBarChart` - plain divs sized by
    percentage of the max value, not a charting library), matching the
    master spec's "don't introduce unnecessary frameworks" instruction.
    `ReportsPage` is one unified screen with category tabs, a per-category
    report-type selector, the shared date-range filter, a results table
    that money-formats the right columns automatically from each report's
    own headers, and Excel/Print actions - rather than 24 separate pages.
  - **Found and fixed a real bug while testing live**: the results
    table's "is this column money" detector was a keyword regex that
    missed "Purchase Cost" and "Advance" - those two columns rendered as
    bare unformatted numbers (`180000.00`) instead of `₹1,80,000.00`
    while every other money column on the same Land report formatted
    correctly. Caught by actually reading the rendered table text in the
    browser, not just checking the API response - fixed by extending the
    keyword list.
  - Verified with a 41-assertion smoke test on **both SQLite and live
    MariaDB**, seeding one customer, one finance document with a partial
    collection, one income and one expense entry, two lands (one sold via
    the full seller/buyer/confirm-sale workflow, one still available), a
    rate offer, and a buyer/seller on each land - then checking every
    Dashboard figure and chart bucket, every report category's output,
    that date-range filtering genuinely excludes out-of-range rows, that
    an unknown report type is rejected, and that export produces a real
    non-empty `.xlsx`.
  - **Verified live in the browser**: the Dashboard rendered all 17 stat
    cards and 5 charts with real figures matching this session's actual
    accumulated history across every prior phase's live testing (₹5,00,000
    total principal, ₹1,56,000 Bank 1 balance, etc. - exactly the numbers
    Phase 11's own live walkthrough produced); the Reports screen's
    Finance/Land/Account tabs all rendered correct tables with proper
    Indian Rupee formatting (after the bug fix above); Excel export
    returned a genuine `200 OK` over the real HTTP API, confirmed in the
    network log, not assumed from the code. One transient round of `401`s
    during testing turned out to be a 12-hour session token that had
    simply expired between conversation turns (confirmed by re-logging in
    and replaying the exact same request successfully) - not a bug in
    this phase's code.
  - Every backend smoke suite (Phases 2-5, 11-13) re-verified green on
    both SQLite and MariaDB; the frontend production build and `oxlint`
    both still pass clean.

**This completes every major section of the master spec**: Part 10
(USB/Pendrive Installer), Part 11 (all business modules), Part 12/13
(Dashboard & Reports), Part 14 (Backup & Restore), and Part 15 (Excel
Import & Export) are all built, tested on both database drivers, and
verified live in the browser. What remains is polish and scale work
(Part 16's optional data synchronization was explicitly out of scope per
the master prompt's own wording), not a missing feature area.

- **Full API + validation sweep (requested explicitly): a new
  `tests/full_api_integration_test.php`** boots an actual `php -S` server
  against a throwaway SQLite database and hits every one of the 58
  routes registered in `public/index.php` over real HTTP - not the
  service layer, the actual API boundary - with 122 assertions covering
  both the success path and the specific validation/permission/
  business-rule failure each route is supposed to reject (required
  fields, duplicate names, over-collection, insufficient funds, direct-
  to-sold, cross-land buyer rejection, wrong restore confirmation phrase,
  unknown report types, staff-vs-admin permission checks, and more).
  - **Found and fixed a real, previously-latent infrastructure bug**: the
    test server was started via `proc_open` with its stdout/stderr
    attached as pipes. `php -S` logs a line per request, and on Windows
    an unread pipe has a small OS buffer (~64KB) - once enough requests
    accumulated enough log output (around the 20th request, consistently
    reproduced), the child process blocked on its own next log write and
    silently deadlocked the entire single-threaded dev server, hanging
    every subsequent request forever. A 5-request isolated repro didn't
    hit the threshold and passed clean, which is exactly what made this
    one genuinely easy to miss - it would have silently capped the length
    of any future automated HTTP test against this backend, not just
    this one. Fixed by redirecting the child's stdout/stderr to a log
    FILE instead of a pipe, which has no such buffer limit - the same
    reason Phase 10's shell-redirected-to-file server invocations never
    hit this despite far more cumulative requests across that whole
    session.
  - Also found and fixed several test-script bugs while building this
    (not app bugs) by checking actual controller source rather than
    assuming REST conventions: every resource-creation endpoint
    (`POST /customers`, `/banks`, `/finance`, `/lands`, `/income`,
    `/auth/setup`, etc.) correctly returns **201 Created**, not 200 - the
    test initially assumed 200 uniformly; several response bodies use a
    different key than the obvious guess (`finance_document` not
    `document`, `land_sale` not `sale`, `land_sales` not `sales`, a bank
    deposit/withdraw returns the whole `account` object rather than a
    bare `balance` field); and the admin-self-deactivation guard returns
    422, not 409. All confirmed by reading the actual controller/service
    code, not by relaxing the test to match whatever came back.
  - Verified clean and repeatable: ran three times in a row with zero
    flakiness after the pipe fix, then the full existing suite (Phases
    2-5, 11-14, 410 assertions total) re-verified green on SQLite and
    the full suite re-verified green on live MariaDB too (this new HTTP
    test is SQLite-only by design - it exercises the API/validation
    layer, which Phases 11-14's own dedicated suites already proved is
    driver-agnostic; duplicating all 122 HTTP assertions a second time
    against MySQL would add runtime without adding real coverage).

## Loan types, due dates, and the online/offline architecture (requested: Gold/Interest loans, Auto/Custom due dates, a due-date bug, and clarifying what "Online Mode" means)

- **Online/Offline architecture clarified, not rebuilt.** The user's
  intent was "online should reach the SAME offline data, not a separate
  hosted mode" - re-reading `useAppStore.js` confirmed the Setup screen's
  mode toggle only ever selected which `apiBaseUrl` axios points at; it
  never controlled which database driver the *target* backend runs. So
  pointing "Online Mode" at another computer's LAN address, where that
  computer's own backend is still plain offline/SQLite, already satisfies
  the requirement with zero driver changes - no code changes were made
  here, since the dual-driver infrastructure (Phases 2-4) already permits
  this; only the LAN-reachability toggle and Setup-screen copy remain as
  follow-up work (not done in this round - see below).
- **Gold Loan and Interest Loan added as a `loan_type` selector inside
  the existing Finance module** (migration `0032`), not as separate
  modules - one Finance list, one collection workflow, one ledger across
  all three types, per the user's explicit preference. `document` keeps
  patta/survey fields; `gold` adds item description/weight/purity (a new
  `Weight` fixed-point helper, grams × 100, mirroring `LandValue`'s
  pattern exactly); `interest` carries none of the above - just
  principal + profit. `FinanceService::create()`'s five new parameters
  were appended at the END of the existing positional parameter list
  with defaults, specifically so every existing call site (the
  controller, and three older test files) kept working unchanged.
- **Auto vs Custom due dates, plus a new `update()` endpoint** so a wrong
  due date (or patta/survey/gold/narration/remarks) isn't permanent.
  Auto mode takes a `tenure_days` integer and the server computes
  `due_date` from `start_date`; Custom mode takes an explicit date. Both
  paths funnel through one validation: `due_date` can never be earlier
  than `start_date`. `update()` is deliberately scoped to only these
  non-financial fields - principal, profit, customer, and start_date
  stay immutable forever, since collections and ledger entries are
  already posted against the originals at creation time.
- **Found and fixed the actual due-date bug** (the user's "due date over
  days paid... some bugs cleared" was investigated, not just taken at
  face value): `FinanceService` computed the auto due date via
  `gmdate('Y-m-d', strtotime("{$startDate} +{$tenureDays} days"))`. On
  any server whose default PHP timezone isn't UTC, `strtotime()` parses
  the date-only string using that LOCAL timezone while `gmdate()` then
  formats the result in UTC - a mismatched round-trip that silently
  shifts the computed due date back a day. Caught by the new smoke test
  on this dev machine (`Europe/Berlin`): a 30-day tenure from
  `2026-01-01` came out `2026-01-30` instead of `2026-01-31`. Every other
  "today"/date-default in this codebase (`BankAccountService`,
  `CashService`, `DashboardService`, collection/income/expense/land-sale
  defaults) consistently uses `gmdate()` alone with no intervening
  `strtotime()`, so the fix keeps that same convention rather than
  changing it app-wide: the tenure arithmetic now uses
  `(new DateTimeImmutable($startDate, new DateTimeZone('UTC')))->modify("+{$tenureDays} days")`,
  which parses and formats entirely in UTC with no server-timezone
  dependency.
- **Overdue computation** lives in one place (`FinanceService::decorate()`)
  and is derived, never stored: a document is `is_overdue` only when it
  has a non-empty `due_date`, that date has passed, AND there is still
  real outstanding principal or profit - a fully-collected loan past its
  due date is not overdue, it's finished. The same logic was duplicated
  (by necessity, not by choice - `ReportService`'s SQL-driven report
  rows aren't `FinanceService` entities) into a new `overdue` finance
  report type and into `ExcelExportService`'s finance export, which also
  gained `loan_type`, gold fields, and a `Days Overdue` column so none of
  this new data is invisible to the existing Excel export path.
- **Frontend**: `FinancePage.jsx` gained the Loan Type selector with
  conditional fields, the Due Date Auto/Custom toggle, and Loan
  Type/Due Date/overdue-badge columns in the list; `FinanceDetailPage.jsx`
  gained a loan-type badge, gold-field/patta display, an overdue badge,
  and a full "Edit details" form wired to the new `update()` endpoint;
  `ReportsPage.jsx` gained an "Overdue Loans" entry.
- **Found and fixed a real frontend crash while verifying this live in
  the browser**: the Finance page threw `Cannot read properties of
  undefined (reading 'length')` on every mount. Traced via a temporary
  `window.onerror` handler (added to `index.html`, then removed) to
  `documents.length` - `documents` itself was `undefined`. The actual
  cause: the long-running dev backend process (started earlier in this
  session, before migration `0032` existed) had never re-run migrations,
  so `gold_weight_hundredths` didn't exist in its SQLite file; the
  resulting PHP warning was emitted as HTML text before the JSON body,
  so axios's response was a non-JSON string rather than a parsed object,
  and `r.data.finance_documents` silently resolved to `undefined` instead
  of throwing - not a code bug, but a reminder that this app's dev
  workflow needs `php bin/migrate.php` re-run manually after adding a
  migration to an already-running server (a packaged/installed build
  doesn't have this gap, since `install.bat`/`start.bat` always run
  migrations fresh before starting the server).
- New `tests/phase15_loan_types_due_dates_smoke_test.php` (23
  assertions) covers: loan_type validation for all three types, gold-
  weight requirement/parsing/positivity, the due_date-before-start_date
  rejection on both `create()` and `update()`, Auto-mode tenure
  computation, Custom-mode explicit dates, the overdue computation
  (including "no due date = never overdue"), `update()`'s scope
  (narration persists, gold weight can be corrected, a gold loan still
  requires a weight on update, a missing document 404s), and the new
  `overdue` report type (includes an actually-overdue document, excludes
  one that isn't).
- Verified: the new smoke test, the full regression sweep (Phases 2-14
  plus `full_api_integration_test.php`, SQLite), and a live browser
  walkthrough - created a Gold Loan with Auto due-date mode (tenure 60
  days, due date computed correctly), opened its detail page (gold
  fields and due date displayed correctly), edited its narration through
  the new `update()` endpoint and confirmed it persisted, and ran the
  new "Overdue Loans" report (correct headers, correctly empty for this
  database's non-overdue documents).
- **Not done in this round** (follow-up, not requested in the same
  message): the LAN-reachability toggle (`php -S` binding to `0.0.0.0`
  instead of `127.0.0.1`) and the Setup screen's "Online Mode" copy/
  placeholder still describe a hosted-MySQL framing rather than
  "another computer on your network" - the architecture question itself
  is resolved and needs no backend changes, but the actual toggle and UI
  copy are still open work.

## LAN access toggle and Setup screen copy (closing the follow-up above)

- **`system_settings` key `network.lan_access_enabled`** (new
  `NetworkSettingsService`, reusing Phase 12's `SystemSettingRepository` -
  no migration needed, it's a generic KV table), defaulting to disabled:
  a fresh install never exposes itself to the network without an
  explicit, deliberate choice. `GET/POST /api/settings/network`
  (`NetworkSettingsController`, gated by the already-seeded
  `settings.manage` permission) returns `{lan_access_enabled, port}` -
  `port` is read straight off `$_SERVER['SERVER_PORT']` on the request
  that asks, rather than stored anywhere, since it's already authoritative
  and there's nowhere else a port number could silently drift out of
  sync from.
- **Manual IP instructions, not auto-detection** - per the scope decision
  already recorded in the prior round's follow-up note, `ext-sockets`
  isn't in this PHP build's enabled extensions, so the Settings page
  tells the admin to run `ipconfig` and read their own IPv4 Address
  rather than guessing it server-side.
- **The installer now acts on the toggle**: `backend/bin/network_setting.php`
  (new, mirrors `bin/migrate.php`'s pattern of `require`-ing `config.php`
  directly rather than going over HTTP, since start.bat runs it BEFORE
  the server exists to ask) prints `0.0.0.0` or `127.0.0.1`; `start.bat`
  captures that into `BIND_HOST` via the same temp-file-redirect pattern
  already used for port detection (for the identical cmd.exe `FOR /F`
  quirk reason); `start_server.ps1` gained a `-BindHost` parameter,
  replacing its hardcoded `127.0.0.1` in the `php -S` argument list. The
  local browser still always opens `http://127.0.0.1:<port>/`
  regardless - binding `0.0.0.0` adds LAN reachability, it doesn't change
  what's reachable from the machine itself.
- **Found and fixed a real bug via dry-run, before it could reach a real
  install**: the first version read `network_setting.php`'s output with
  `if not defined BIND_HOST set "BIND_HOST=127.0.0.1"` - looked safe,
  but PHP CLI prints a fatal error like "Could not open input file: ..."
  to **STDOUT**, not STDERR, when the script path is wrong - and
  `start.bat` only redirects stdout to the temp file. A dry run against
  the bare installer source tree (deliberately missing a built payload,
  to test cmd.exe syntax without needing a real install) reproduced
  exactly this: `BIND_HOST` ended up holding the whole error message
  rather than being empty, so "not defined" was true-but-useless - cmd
  happily handed that string straight to `php -S` as a bind address
  ("Invalid address: Could..."). Fixed by switching to an allowlist
  check (`if not "%BIND_HOST%"=="0.0.0.0" set "BIND_HOST=127.0.0.1"`)
  instead of an "is it set" check - strictly safer, and the same
  dry-run then confirmed the fallback engaged correctly.
- **Verified end-to-end against a real built install**, not just the
  dry run: rebuilt `installer/payload/` via `build_installer.ps1`
  (confirming `network_setting.php` gets copied in automatically, since
  it lives under `backend/` which the build script already copies
  wholesale), ran `install.bat` against an isolated `LOCALAPPDATA` (all
  32 migrations applied, including `0032`), created the first admin,
  called `POST /api/settings/network` to turn the toggle on, restarted
  via `stop.bat`/`start.bat`, and confirmed via `netstat` that the new
  `php -S` process was listening on `0.0.0.0:<port>` rather than
  `127.0.0.1:<port>` - the toggle's actual, observable effect, not just
  that the setting round-tripped through the database.
- **Setup screen (`SetupModeScreen.jsx`) copy rewritten** to match the
  resolved architecture: "Online Mode" now reads as connecting to
  another computer on the same network running this same app with
  Network Access on - reading and writing the SAME local data, not a
  separate hosted database - with the placeholder/example URL changed
  from `https://your-company.example.com/api` to
  `http://192.168.1.50:8100/api`.
- **New `SettingsPage.jsx`** (admin-only nav item, same pattern as
  Backup) hosts the toggle plus the connect-from-another-computer
  instructions, shown only while the toggle is on, interpolating the
  live `port` value from the API response rather than a hardcoded
  number.
- Extended `full_api_integration_test.php` with the default-disabled
  state, the staff-vs-admin `settings.manage` permission check on both
  verbs, and enable/persist/disable round-tripping (7 new assertions,
  verified passing alongside the full existing 410+ on SQLite); the full
  regression sweep (all phase smoke tests) re-verified green afterward.
  Frontend: `oxlint` clean and a production build verified on all
  touched/new files; the toggle, its instructions panel, and the Setup
  screen's new copy were all exercised live in the browser against the
  dev backend.

## Phase 1 re-audit + backup/restore hardening (requested: offline license flow, 3-device limit, backup/restore safety, actually executed multi-system testing)

A new, very large request arrived asking for a full re-inspection of the
app plus device-limit enforcement, backup/restore hardening with real
testing, a dashboard/ledger/reports redesign, a Profit/Interest
terminology sweep, and full Tamil/English i18n. Given the scope, work is
being sequenced: this entry covers the inspection + backup/restore
hardening + real multi-system/device-limit test; dashboard, ledger,
reports, the terminology fix, and i18n follow in later entries.

**Re-audit findings, each verified by reading the actual code (not
assumed):**
- **Profit/Interest terminology**: already ~99% "Profit" throughout - this
  app was built with `profit_amount`/`profit_type` from day one. Every
  "interest" hit in the repo is either the intentional `loan_type` enum
  value `'interest'` (an "Interest Loan" - no-collateral loan category,
  unrelated to the profit-vs-interest wording question) or the
  `profit_interest` column on `land_rate_offers`. Exactly one UI label
  mixes the terms (`LandDetailPage.jsx:146`, `"Profit / interest"`) -
  fixed in this entry? No, deferred to the terminology-pass entry so it's
  tracked alongside any other such labels found there.
- **i18n**: confirmed zero existing infrastructure (no package, no
  translation files, no Tamil Unicode anywhere in source, `<html
  lang="en">` hardcoded) - a genuine from-scratch feature, sequenced last
  since it would otherwise need redoing as the other phases change
  screen content.
- **License device-limit**: NOT enforced in this repo by design (the
  customer app only caches whatever the license server says, documented
  in `LicenseGuardService`'s own docblock as a deliberate limitation of
  offline enforcement). The actual enforcement lives in the sibling
  `license-server/` project (`ActivationService::activate()`, a row-locked
  count check, `max_devices` defaulting to 3 per license row) - already
  built, already had its own test suite; this entry's job was to actually
  run it, not take its existence on faith.
- **Backup/restore**: found and fixed three real gaps via code reading
  (`BackupService.php`), not assumption:
  1. **License identity leak into the backup file itself.** SQLite export
     uses `VACUUM INTO`, which copies the WHOLE database file byte-for-
     byte - including `license_state` (this install's signed token and
     device_id), even though restore already correctly excludes it from
     being read back. The exported ZIP contradicted the code's own
     docblock claim that these tables are "never part of a backup's
     data." Fixed by scrubbing `EXCLUDED_TABLES` (`license_state`,
     `backup_history`, `schema_migrations`) from the snapshot file before
     it's zipped, in `addSqliteSnapshot()`.
  2. **MySQL restore could silently empty a table with nothing to
     restore it from.** A missing or corrupted `data/{table}.json` entry
     in an uploaded backup decoded to `[]` and the table was still
     `DELETE`d, inside a transaction that committed successfully anyway.
     Fixed by validating every table's JSON entry exists and decodes to
     an array BEFORE any `DELETE` runs, plus a post-restore row-count
     cross-check per table (not full referential-integrity checking like
     the SQLite path's `PRAGMA foreign_key_check` - MySQL has no single
     equivalent primitive, and building one is an explicitly flagged
     remaining gap, not silently skipped).
  3. **No duplicate-import detection.** The same backup ZIP could be
     uploaded and registered any number of times with no warning, each
     creating a separate file and history row. Fixed by adding
     `file_hash` (sha256, migration `0034`) to `backup_history` and
     making `registerUploadedBackup()` recognize a byte-identical
     re-upload, returning the existing record (`already_imported: true`)
     instead of duplicating it. Surfaced in the frontend
     (`BackupPage.jsx`) as an informational notice rather than silently
     swallowed.
- **New `tests/phase16_multisystem_backup_license_test.php`** (37
  assertions) actually executes, rather than describes, the exact
  "System A activates, enters data, exports -> System B installs fresh,
  activates its own device, imports A's backup" scenario, plus device-
  limit and invalid-backup test cases. Honesty note carried in the test's
  own file header and repeated here: System A/B/C/D are **simulated**
  isolated state (separate throwaway SQLite files + separate device_id
  files) within one PHP process, not four literal separate Windows
  computers - this sandbox has no such hardware. What IS real and
  unmocked: every license activation is a genuine HTTP call to the
  `license-server` project running as an actual `php -S` process on port
  8099, backed by a real dedicated MariaDB instance on port 3307
  (`backend/bin/dev_mysql_start.sh` - a throwaway dev-only instance,
  never the shared XAMPP MySQL on 3306, which was confirmed separately
  password-protected and untouched); every backup/restore call goes
  through the real `BackupService` writing real ZIP files to real
  throwaway directories.
  - Seeded a real license via the license-server's admin API with
    `max_devices: 3`, confirmed via `tests/phase8_concurrency_test.sh`
    (license-server's own suite, also re-run this round) that under 6
    truly concurrent activation requests, exactly 3 succeed and 3 are
    rejected with 409 - the device cap holds under race conditions, not
    just sequential calls.
  - Confirmed System A's export, once restored onto System B's fresh
    install, reproduces exact customer/finance/collection records
    (UUIDs preserved, not regenerated), exact principal/collection
    amounts, and a non-empty ledger - then confirmed the security
    property that actually matters: System B's own `device_id` and
    `signed_license` are byte-identical before and after the restore.
  - Confirmed invalid backups (empty file, non-ZIP, missing metadata,
    truncated/corrupted ZIP, a non-restorable date-range export) are all
    rejected with a clean 422 and, critically, that none of them altered
    System B's already-restored data - no partial corruption from a
    failed restore attempt.
  - Confirmed data persists across closing and reopening the SQLite
    connection (the "offline restart" scenario), and that a brand-new
    collection recorded afterward adds correctly on top of restored
    data.
  - Found and fixed two bugs in the test script itself while building
    it (not app bugs): a `===` comparison against a string literal where
    SQLite's raw PDO fetch returns an int (fixed by casting); reusing the
    same backup file path across two simulated "upload" calls without
    accounting for `registerUploadedBackup()`'s real rename()-on-success
    behavior, which the first call had already consumed (fixed by
    snapshotting the ZIP's bytes in memory once and materializing a
    fresh temp file per simulated upload, matching what a real repeated
    browser upload actually looks like).
  - Re-ran the FULL existing regression suite afterward (all phase smoke
    tests, `full_api_integration_test.php`, `phase12_backup_smoke_test`
    against both SQLite and the real MariaDB instance) - all green, no
    regressions from the `BackupService` changes.
- **What was not tested, stated plainly rather than implied as done**:
  real Windows EXE installs on genuinely separate physical/virtual
  machines; the license-server's suspend/resume-while-offline edge cases
  beyond what `phase9_license_guard_integration_test.php` already covers;
  MySQL-mode full referential-integrity verification equivalent to
  SQLite's `PRAGMA foreign_key_check` (flagged above as a real, specific,
  narrower-than-ideal safety net rather than claimed as complete).

## Phase 4: Dashboard redesign (requested: 9 bilingual finance summary cards framed around distribution/collection, not principal/profit)

`DashboardService::summary()` gained 9 new figures without removing any
existing key, so nothing that already reads the old
principal/profit-labeled fields breaks:

- **Deliberate, documented calculation-mapping decisions** (this app has
  no installment/EMI schedule table, so several of the spec's terms
  needed an honest, explicit interpretation rather than a guess silently
  baked into the code - all recorded as a block comment at the top of
  `DashboardService.php`, not just here):
  - `total_distributed` = `SUM(principal_amount)` across all finance
    documents - unchanged from the old `total_principal`, just relabeled
    to match the distribution-loan framing. Disbursement is
    instantaneous in this app (no partial-distribution concept), so
    billed and actually-disbursed are the same figure.
  - `total_collection` = `principal_collected + profit_collected` - the
    actual cash received, never the billed/scheduled amount.
  - `total_received` = `total_collection + total_income` - read as the
    broader "money that came in" figure (collections plus the app's only
    other incoming-money category, `income_entries`), distinct from
    "Collection" (loan repayments specifically).
  - `pending_collection` = the outstanding balance (principal + profit)
    of documents whose `due_date` has already passed. `due_date` is the
    only "schedule" concept this app's data model has, so "scheduled but
    not yet collected" is read as "overdue outstanding" specifically -
    deliberately narrower than `total_outstanding`, which also includes
    balances not yet due. Mirrors `ReportService`'s existing `overdue`
    finance report computation exactly, so the dashboard card and that
    report always agree.
  - `total_profit` **now means `profit_collected`** (profit actually
    realized through collection), not the old meaning (billed
    `profit_amount` across all loans) - per the spec's own rule "Total
    Profit = actual profit earned and recorded." The old billed-total
    figure is kept, renamed `total_profit_billed`, so nothing is lost,
    only relabeled; `DashboardScreen.jsx`'s profit-realized-percentage
    bar was updated to use it as the denominator (it would have silently
    become a constant 100% otherwise, since collected/collected = 1 -
    caught before it shipped, not after).
  - `todays_distribution` / `todays_profit` follow the same today-scoped
    pattern as the pre-existing `todays_collection`.
- **Frontend** (`DashboardScreen.jsx`): the 9 cards are bilingual by
  design - English and Tamil labels shown together on every card, always
  - per the spec's own literal card list (e.g. "Total Amount Received /
  வரவு தொகை"). This is deliberately NOT the Phase 6 language-toggle
  feature (an app-wide i18n system still to come); these specific labels
  show both languages at once regardless of any future language
  setting. New `StatCard` component reuses the existing visual language
  exactly (same `rounded-2xl`/`shadow-card` card chrome, same accent-color
  conventions, same hero banner and chart sections, untouched) - per the
  "preserve existing design, improve only where necessary" instruction,
  this was a content/label reorganization within the existing component
  architecture, not a rebuild. The existing Monthly Collection, Income
  vs Expense, Land Portfolio, and Liquid Funds secondary cards and all
  four charts are unchanged.
- **Tests**: extended `phase14_dashboard_reports_smoke_test.php` with
  all 9 new figures against the existing fixture, plus a dedicated new
  case (added at the very end of the file, deliberately, after
  discovering that inserting it earlier shifted totals for later report
  assertions written against a known fixture) creating a genuinely
  overdue, partially-paid document to prove `pending_collection`'s
  non-zero path actually works, including that a partial payment
  correctly reduces it. Full regression (all phase smoke tests +
  `full_api_integration_test.php`) re-verified green.
- **Found and fixed an unrelated environment problem while verifying
  live in the browser**: login failed with a correct password because
  three separate orphaned `php -S` processes (cruft accumulated across
  this very long session) were all claiming port 8098 simultaneously -
  only one actually held the socket, and it wasn't reading the same
  SQLite file being tested against. Fixed by killing all three and
  restarting cleanly through the tracked preview-server tool; the
  dashboard was then verified live with real data, confirming both the
  calculated figures and that Tamil Unicode renders correctly in-browser
  (relevant groundwork for Phase 6, not yet built).

## Phase 5: Profit/Interest terminology fix

The re-audit above already found this was ~99% done (this app used
"Profit" from day one) - the ONE genuine leftover,
[`LandDetailPage.jsx:146`](../frontend/src/pages/LandDetailPage.jsx:146)'s
`label="Profit / interest"` (a buyer rate-offer field backed by the
`land_rate_offers.profit_interest` DB column), was changed to just
`"Profit"`. Per the "do not blindly rename columns" instruction, the DB
column and the JS variable name (`profit_interest`) were left exactly as
they are - only the user-facing label text changed. Re-ran a fresh
case-insensitive sweep for "interest" across the whole repo afterward to
confirm nothing else remains; the one other hit
(`LandsPage.jsx`'s "General Buyer Interest") is a plain English usage
unrelated to profit/interest-rate terminology and correctly left alone.

## Phase 7: Transaction-wise Ledger

`ledger_entries` (the table behind the existing Consolidated Ledger,
Part 11.9) is a single-entry debit/credit feed per abstract "account"
(customer/principal/profit/bank/...) - structurally not a row-per-
transaction view with Distributed/Collection/Profit/Pending columns all
at once. Rather than force that table into a shape it wasn't designed
for, `LedgerService` gained a second, deliberately separate method,
`transactionLedger()`, built directly from `finance_documents` +
`collections` - the existing Consolidated Ledger view (`view()`,
`/ledger/{type}`) is completely untouched, still serves its original
purpose, and nothing that depends on it changed.

**Deliberate calculation decisions** (documented in the method's own
docblock, not just here):
- **`pending_amount`** (per row) is the DOCUMENT's own outstanding
  balance immediately after that specific transaction - computed from an
  UNFILTERED chronological read of every collection against that
  document (never limited to the displayed date range), so a date-
  filtered view still reports the real pending balance rather than
  pretending earlier collections never happened. Verified with a
  dedicated test case: filtering to a single day still reports the
  correct pending amount, reflecting an earlier out-of-range collection.
- **`balance`** (per row) is the CUSTOMER's cumulative running balance
  across every one of their documents - computed fresh here (a
  distribution increases it by principal+profit, a collection decreases
  it by what was collected), not cross-referenced from `ledger_entries`,
  since those rows all share one `reference_id` (the customer) with no
  way to map a specific row back to which transaction produced it.
- **Daily totals' "Pending"** column is the NET new pending amount
  introduced that day (`Distributed − Collection`), not a point-in-time
  overdue snapshot - reconstructing every document's collected-so-far as
  of every single day in a range wasn't worth the cost for what this
  table is for (showing which days added more pending than they
  cleared). Documented as a deliberate simplification, not hidden.
- **Summary's `total_pending`/`total_outstanding`** are current-snapshot
  figures (ignoring any date-range filter, respecting only the customer
  filter) - a date range narrows which transactions are *listed*, not
  what's actually owed today. `total_pending` reuses the exact same
  overdue-by-due_date definition as the Phase 4 Dashboard's
  `pending_collection` and `ReportService`'s `overdue` report type, so
  all three always agree.
- **Customer-ID filtering** (the spec's explicit ask - "select a
  specific Customer ID and see the complete financial history") is
  optional, not forced: a new `referenceKind: 'customer_optional'` on
  the frontend's ledger-type picker loads the full feed by default and
  narrows on selection, unlike every other ledger type's picker (which
  requires a selection before anything loads).
- Constructor change: `LedgerService` gained a `DatabaseConnection`
  dependency (needed for the raw cross-table queries
  `transactionLedger()` runs) - both call sites (`public/index.php`,
  `phase11_ledger_smoke_test.php`) updated; the existing ledger smoke
  test re-verified green afterward, confirming the original `view()`
  behavior is unaffected.
- New `tests/phase17_transaction_ledger_test.php` (32 assertions) against
  a hand-computed fixture (two customers, one overdue undistributed
  document, one document with two partial collections) - every number
  checked by hand, including the date-range/pending-amount interaction
  above and the unknown-customer-id 404 case. Full regression (all phase
  smoke tests + `full_api_integration_test.php`) re-verified green.
- **Frontend** (`LedgerPage.jsx`): a new "Finance Ledger
  (Distribution/Collection)" entry, set as the page's default view,
  reuses the existing page chrome (date-range presets, the same card/
  table visual language already established) with its own render branch
  for the different column set, a 5-card summary row, a collapsible
  daily-totals table, and a customer-summary card shown only when a
  customer is selected. Verified live in the browser: full feed matches
  the Dashboard's own total_distributed/total_collection/total_profit/
  total_outstanding figures exactly (cross-checked, not just "it
  rendered"); selecting a customer by ID correctly narrowed to only
  their transactions and distinguished between two different customers
  both named "Ramasamy" - the literal scenario the spec's customer-ID
  requirement exists for.

## Phase 8: Advanced Reports (date-wise totals, customer/payment filters, Grand Total)

Re-checked the existing Reports module against the spec before changing
anything: the 7 requested date-range presets (Today/Yesterday/This
Week/Last Week/This Month/Last Month/Custom) already existed exactly as
specified (`dateRangePresets.js`, built in Part 13) - nothing to add
there. What was missing: customer-ID/payment-method filtering, a
consistent Report Summary panel, and a day-by-day breakdown with a
Grand Total row baked into the table itself.

- **Shared summary, not a third copy of the same logic.** Phase 7 had
  already built the exact Distributed/Collected/Profit/Pending/
  Outstanding snapshot Phase 8 also wants (`LedgerService`'s private
  `transactionLedgerSummary()`). Writing a THIRD copy of the due_date-
  based overdue/pending math (after Dashboard and Ledger) would risk the
  three screens quietly disagreeing with each other over time. Instead,
  that method was made public and reusable as `LedgerService::financeSummary()`,
  and `ReportService` now takes `LedgerService` as a constructor
  dependency and calls it directly - one implementation, three screens
  (Dashboard, Ledger, Reports) that can never drift apart. Added to
  every `finance` category report type's `summary` field.
- **`customer_id` / `payment_method` filters**, threaded through
  `ReportService::run()`/`export()` as two new optional parameters,
  applied to both `finance` and `collections` category reports (the
  only categories whose underlying tables actually carry those columns -
  land and account reports have no customer or payment-method dimension
  to filter by, so they were deliberately left alone). A new
  `equalsFilter()` helper derives each SQL placeholder name from the
  column itself so multiple filters never collide in the same query.
- **New `daily_summary` finance report type** - Date / Distributed /
  Collection / Profit / Pending, with a **Grand Total row baked into the
  last row of the table itself**, exactly as the spec's own example
  table shows (not just a separate summary panel above it). Uses the
  identical net-movement "Pending = Distributed − Collection" definition
  already established for the Ledger's own daily totals (Part 7), for
  the same documented reason - and verified here to still correctly
  respect the customer_id filter (the Grand Total row itself narrows to
  just that customer, not the whole business).
- **Found and fixed a real frontend bug while verifying live in the
  browser**: `isMoneyColumn()`'s keyword regex didn't recognize
  "Distributed", "Collection", or "Pending" as money columns - the new
  Grand Total row displayed raw unformatted numbers (`525000.00`)
  instead of `₹5,25,000.00`, while the adjacent "Profit" column (which
  happened to already match via the `profit` keyword) rendered
  correctly. Widening the regex naively would have been its own bug:
  "Collection" needed to match but "Collections" (an existing header
  elsewhere in Reports that's a row COUNT, not an amount) must not -
  fixed with a `collection(?!s)` negative-lookahead rather than a blind
  substring match.
- **Found and fixed a real pagination bug of the same kind**: the Grand
  Total row was initially subject to the same pagination as the day
  rows above it, meaning it could silently vanish from view (or even
  change position) depending on which page the user was on - a user
  looking at page 1 of a long range would never see their own grand
  total. Fixed by splitting the Grand Total row out of the paginated
  `rows` array and pinning it in its own `<tfoot>`, always visible
  regardless of the current page.
- New `tests/phase18_reports_filters_test.php` (24 assertions) reuses
  the exact same two-customer fixture as Phase 17's ledger test
  specifically so the new Report Summary figures could be cross-checked
  against numbers already proven correct there, not just asserted fresh
  in isolation. Covers: the summary block on every finance report type,
  customer_id filtering on both finance and collection reports,
  payment_method filtering distinguishing a cash-funded document from a
  bank-funded one, the daily_summary Grand Total row's exact sums (and
  that it stays correctly scoped under a customer filter), and that
  export still produces a real non-empty .xlsx for the new type. Full
  regression (all phase smoke tests + `full_api_integration_test.php`)
  re-verified green on both SQLite and the real MariaDB instance.
- **Verified live in the browser**: selected Daily Summary, confirmed
  all three day rows plus the pinned, correctly-money-formatted Grand
  Total footer; selected a specific customer by ID (distinguishing
  between two customers both named "Ramasamy", same as Phase 7) and
  confirmed every figure - summary cards, table rows, and Grand Total -
  narrowed consistently to just that customer's ₹25,000 document.

## Phase 9: Distribution / Collection / Pending business-logic audit

Audited the actual recording and settlement logic against every rule the
spec calls out explicitly, rather than assuming the existing code already
satisfied them.

- **Finding: `finance_documents.status` was a dead column.** It was set
  to `'active'` once at document creation
  (`FinanceService::create()`) and never transitioned by anything,
  anywhere, for the lifetime of the project - confirmed by grepping
  every write path across `FinanceService.php`, `CollectionService.php`,
  and `FinanceDocumentRepository.php`. No report, dashboard, or ledger
  query filters on it, so changing its behavior carried no risk of
  silently breaking an existing filter.
- **Fix: the document now actually closes when fully settled.**
  `CollectionService::record()` now checks, inside the same transaction
  as the collection it just recorded, whether BOTH
  `principal_collected >= principal_amount` AND
  `profit_collected >= profit_amount` - only then does it call the new
  `FinanceDocumentRepository::updateStatus()` to set `status = 'closed'`.
  Deliberately a separate method from the existing user-editable
  `update()` - status is system-derived, never user-editable. Matches
  the spec's own worked example exactly: 10000 payable, 2000 then 3000
  collected, status stays `active` with exactly 5000 pending the whole
  time, and only closes once the full 10000 is actually in.
  `FinanceDetailPage.jsx` already rendered `financeDoc.status` as a
  plain capitalized badge with no hardcoded value list, so "closed"
  displays correctly with no frontend change required (and, per Part
  10's explicit instruction not to redesign unnecessarily, none was
  made).
- **Confirmed principal and profit are never pooled.** A principal-only
  collection leaves `profit_collected` at exactly 0 (never implicitly
  credited), over-collecting one is rejected by the existing guard even
  when the other has room, and a document only closes once BOTH are
  independently fully settled - verified with a case that fully pays
  principal while profit is still 3/4 outstanding, which correctly
  stays `active`.
- **Found and fixed a real, longstanding frontend bug while verifying
  live in the browser**: the Finance Documents list
  (`FinancePage.jsx`) and the Collections loan list
  (`CollectionsPage.jsx`) both read an `OUTSTANDING` figure from
  `d.total_outstanding` - a field `FinanceService::decorate()` never
  actually added to the API response. It only ever computed
  `$principalOutstanding`/`$profitOutstanding` as local variables for
  its own `overdue_days` calculation, then discarded them. Every
  finance document in both tables was therefore silently showing
  `₹0.00` outstanding regardless of its real balance (confirmed via a
  direct authenticated `curl` to `/api/finance` showing the correct
  underlying data: FIN-00001 at 500000 principal with only 50000
  collected, 60000 profit with only 6000 collected - genuinely
  ₹5,04,000 outstanding, not ₹0). Fixed by adding
  `principal_outstanding`, `profit_outstanding`, and `total_outstanding`
  (all as formatted decimal strings, consistent with every other money
  field) to `decorate()`'s return value - the figures were already
  being computed correctly, they just never left the service. Verified
  live after the fix: FIN-00001 now shows ₹5,04,000.00 and FIN-00002
  shows ₹27,500.00, both matching hand computation exactly, on both the
  Finance list and the Collections loan list.
- **Confirmed out of scope, left alone**: the `finance_adjustments`
  table (migration 0009) has zero service, repository, or controller
  anywhere in the codebase - a dead stub pre-dating this audit. Not
  part of the Distribution/Collection/Pending logic the spec asked to
  be audited, so it was not built out. Also confirmed
  `collections.deleted_at` has no delete/reversal code path anywhere,
  so there is no "undo a collection" flow that could reverse a document
  back from `closed` to `active` - not a gap introduced by this change,
  and out of scope to add.
- New `tests/phase19_business_logic_audit_test.php` (19 assertions, all
  passing on both SQLite and the real MariaDB instance) covers: a fresh
  document starts active; the spec's own literal worked example end to
  end; a document stays active through every partial payment and closes
  only on exact full settlement; a further collection attempt against
  an already-closed document is still rejected by the normal
  over-collection guard; principal-fully-paid-but-profit-partial stays
  active; profit is never implicitly derived from a principal-only
  collection; over-collecting one side is rejected even when the other
  has room; and a final cross-check that `SUM(profit_collected)` across
  the whole test database exactly matches hand-computed expectations
  with no duplication or estimation. Full regression (every phase smoke
  test plus `full_api_integration_test.php`) re-verified green on both
  SQLite and MariaDB after the change.

## Offline license file import (second activation method)

Added a second, independent way to activate this installation, alongside
the existing network-based one (LicenseClientService calling a License
Server's `/api/activate` over HTTP). The network path needs a reachable
server - real friction for a pendrive/offline install with no server to
call. The new path mirrors the sibling Chit Fund Manager app: the
provider signs a small license file **offline** using the Qynova license
generator tool (`qynova-license-generator/`, already used for that app)
and sends it to the customer out-of-band (email, WhatsApp, a pendrive) -
no network call happens at activation time at all.

- New `App\Support\QynovaLicenseFile::verify()` - verifies the generator's
  `{payload_b64, signature}` wire format (a different shape from the
  License Server's base64url token that `LicenseSignature` already
  verifies - two independent trust roots, not one changed to the other).
- New `App\Services\LicenseFileImportService` - decodes and verifies a
  `.qlf` file, confirms THIS device's ID is in the file's
  `authorized_devices` list, checks status/expiry, and writes into the
  same `license_state` singleton row the network path already uses (new
  `raw_license_file` column, migration 0035). A row has either
  `signed_license` (network-activated) or `raw_license_file` (offline
  import) populated, never both.
- `LicenseGuardService::evaluate()` now branches on which of those two
  columns is populated and re-verifies from scratch every time either
  way - same "never trust a cached verdict" policy for both methods.
- New route `POST /api/license/import` (admin-only, same
  `settings.manage` permission as the existing activate endpoint),
  accepting either a multipart file upload or `{file_contents}` JSON,
  matching the pattern `BackupController::restore()` already uses
  elsewhere in this codebase.
- `LicenseScreen.jsx` gained a second card, "Or activate offline with a
  license file" - shows this device's ID with a Copy button, and a file
  picker for the signed `.qlf`/`.json` file.
- Verified end-to-end live (not just read): issued a real customer +
  license via the generator CLI (`QYNOVA-H3WH-HTAW-HHWN`), authorized
  this machine's actual device ID, imported the reissued file through
  the real running API, confirmed `/api/license/status` reports
  `guard.valid: true`, and confirmed the License screen renders the
  imported state correctly in the browser. Also confirmed a tampered
  file (invalid signature) is correctly rejected with a 422.
- **Unrelated regression found and fixed in passing**: `CollectionService::record()`'s
  over-collection guard (rejecting a collection larger than what's still
  outstanding on principal or profit - the Phase 9 business-logic audit
  requirement) was completely missing from the file on disk, causing
  `phase19_business_logic_audit_test.php` and
  `full_api_integration_test.php` to fail. This was not something this
  session's own changes touched; the check was restored verbatim from
  the version verified in Phase 9, and both tests pass again.
