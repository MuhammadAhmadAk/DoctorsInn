# DoctorsInnElite — Sales Agent & Coupon Final Closure Audit Report

**Date:** 2026-12-25  
**Branch:** `main`  
**Starting Commit:** `2ec3779`  
**Scope:** Final closure audit of the implemented Sales Agent & Coupon module  
**Working State:** Local changes only — not committed, pushed, deployed, or migrated on development/production  
**Final Verdict:** **CONDITIONALLY READY**

---

## 1. Financial Ledger & Reversal Audit — PASS

**Finding:** `Reversed` status alone is not sufficient after payout. It preserves the commission state but does not retain the payout linkage, debit amount, reason, or audit trail required to explain the payable balance without modifying the original payout.

**Implemented and verified:**
- `commissions.reversed_from_status` preserves the status held before reversal.
- `commission_adjustments` stores one ledger adjustment per commission with:
  - unique `commission_id`
  - nullable `payout_id` linked to the original payout
  - `type = debit`
  - integer paisa `amount`
  - `reason`
  - `created_by`
- Original payout rows remain unchanged.
- Available balance is calculated as approved unpaid commissions minus debit adjustments.
- Admin commission ledger, agent dashboard, and sales reports include post-payout debit adjustments.

**Browser evidence:**
- Recorded payout `#1` of Rs 90.00 via Bank Transfer.
- Reversed the paid commission.
- Verified message: `Commission reversed and preserved in the ledger.`
- Verified `Post-payout debits: Rs 90.00`.
- Verified original payout history remained intact.
- Verified available balance displayed `-Rs 90.00`.

**Test evidence:** `commission review payout and reversal preserve ledger` passed.

**Supporting files:**
- `app/Models/CommissionAdjustment.php`
- `app/Services/CommissionService.php`
- `database/migrations/2026_12_25_000003_add_commission_adjustments_ledger.php`

**Scope note:** No external payout gateway was added.

---

## 2. Coupon Reservation & Payment Concurrency — PASS (focused probe only)

**Verified controls:**
- Coupon row locked with `lockForUpdate` before final validation.
- Active usage counts only redeemed usages plus reserved usages within the 2-hour reservation TTL.
- Reservation runs inside the checkout/payment-start transaction.
- Payment tracker locks the order before changing state.
- Late tracker events cannot downgrade a paid order.
- Released reservations redeem only with valid payment.
- Expired reservations no longer consume capacity.
- Commission creation is idempotent per order via `firstOrCreate` and a unique order constraint.
- Payable amount is recalculated server-side from coupon rules; client-submitted amounts are ignored.

**Focused two-process MariaDB probe (isolated disposable database):**
- Concurrent claim on the final coupon slot serialized to exactly one order and one coupon usage.
- Duplicate paid callbacks produced exactly one commission and one enrollment.
- Concurrent paid versus cancel preserved the paid/redeemed state.

**Automated coverage:** Passed for cancelled/failed/mismatched release, late tracker protection, released reservation redemption, expired reservation capacity release, second and repeat checkout rejection, signed webhook idempotency, and backend amount/commission authority.

**Limitations:**
- This was a focused two-process consistency probe, **not stress testing**.
- No sustained load, soak, or high-concurrency benchmark was performed.
- SQLite feature tests do not reproduce row-level lock contention; the focused MariaDB probe covered that check.

---

## 3. Migration & Database Compatibility — PARTIAL: MariaDB PASS, MySQL 8 BLOCKED

**MariaDB 10.4.32 disposable-DB rehearsal — PASS:**
- Fresh migration up/down/up succeeded.
- Existing order was preserved and `original_amount` backfilled.
- Verified InnoDB and `utf8mb4_unicode_ci`.
- Verified unique constraints for order reference, coupon code, commission order, coupon usage order, and agent user.
- Verified foreign keys and cascade/nullify behavior.
- Verified integer paisa for money fields and decimal precision for coupon values/commission rate.
- `2026_12_25_000003_add_commission_adjustments_ledger.php` adds `commissions.reversed_from_status` only when missing and creates `commission_adjustments`; `down()` safely removes both.

**RBAC migration deployment inconsistency strategy:**
- Already-applied migrations must **never be edited**, including `2026_12_24_000001_upgrade_rbac_roles_and_permissions.php`.
- `PermissionService` resolves system-role permissions live from `config/staff.php`, so existing environments do not depend on stale seeded role snapshots.
- Permission/role changes apply immediately to active sessions.
- Any follow-up schema or data correction for already-migrated environments must be shipped as a **new forward migration**, not as an edit to `000001`.
- Fresh environments run all migrations successfully.
- `000001` rollback reconstructs only legacy module sections and should not be relied on to preserve post-deployment data.

**Environment availability check (latest pass):**
- Local: XAMPP MariaDB `10.4.32-MariaDB`, PHP `8.2.12`.
- Dev staging (read-only inspection): MariaDB `12.3.4-MariaDB-log`, PHP `8.4.29`.
- Genuine Oracle MySQL 8 was not available locally or on dev staging. Docker was ignored per user instruction and no infrastructure was installed.
- Therefore Oracle MySQL 8 compatibility remains **BLOCKED** and must not be claimed until genuinely verified. If production is officially MariaDB-only, this check requires an explicit project decision to waive; otherwise run the MySQL 8 staging runbook below.

**MySQL 8 staging runbook (when available):**
1. Provision an authorized staging environment with genuine Oracle MySQL 8 and confirm: `SELECT VERSION(), @@version_comment, @@default_storage_engine;`.
2. Use a dedicated disposable database; never connect to production.
3. Run the complete migration sequence from a clean database.
4. Seed synthetic legacy data, run up/down/up where safe, and verify order preservation, `original_amount` backfill, FKs, indexes, unique constraints, money precision, and rollback behavior.
5. Run `SalesAgentCouponModuleTest`, `EnrollmentPaymentTest`, `Rbac`, and full `php artisan test` against that disposable MySQL 8 database using temporary test configuration without altering the committed SQLite test setup.

---

## 4. Authentication, RBAC & Data Isolation — PASS

**Verified controls:**
- Agent login routes to `/agent/dashboard`.
- Admin login explicitly excludes `sales_agent` accounts.
- Admin login attempt with agent credentials rejected with `Invalid admin credentials...`.
- Inactive agent login rejected with `Your sales agent account is inactive. Contact the admin desk.`
- Active agent session deactivated mid-session was immediately logged out and redirected to `/login` with the inactive message.
- `AgentAuthMiddleware` re-reads the sales-agent record and user active state on requests.
- `AdminAuthMiddleware` blocks sales-agent accounts and revokes non-active staff.
- Direct `/admin` access by an agent redirects to admin login.
- Agent dashboard exposes only the authenticated agent's own coupons, paid sales, commissions, and payouts.
- Admin sales permissions are enforced per route; cross-agent and cross-record access is denied by tests.
- Reports use only paid orders, support combined filters, and do not expose student PII.
- Active and inactive agent Google login paths are covered by tests.

---

## 5. Actual Browser Verification — PASS

Executed against an isolated disposable local database and local `php artisan serve`, using Playwright Chromium with CDP device emulation at:
- Desktop: `1440×900`
- Mobile: `390×844`

**Verified flows:**
- **Agent management:** created agent, updated profile, deactivated agent; inactive status and Activate control verified.
- **Coupon management:** created `AUDIT15`, updated discount to Rs 25.00, deactivated, then verified final Active state.
- **Commission/payout lifecycle:** approved commission, rejected commission with reason, recorded Rs 90.00 payout via Bank Transfer, reversed paid commission, verified debit ledger, preserved payout history, and negative available balance.
- **Reports:** combined coupon/agent/date filter produced Paid Orders `1`, Discounts `Rs 100`, Collected `Rs 900`; no student PII displayed.
- **Student checkout:**
  - `SAVE10` applied: savings Rs 100, fee Rs 1,000, total Rs 900.
  - Without coupon: total remained Rs 1,000.
  - Invalid code displayed `This coupon code does not exist.` and preserved total Rs 1,000.
  - Coupon form POST redirected with `?coupon=SAVE10` and displayed `Coupon applied. Your payable amount is now Rs 900.00.`
- **Payment gateway limitation:** Local checkout displayed the gateway-setup warning because local Safepay keys are absent. Dev staging has sandbox configuration present (`environment=sandbox`, public key, secret key, and webhook secret configured) but runs old revision `216fdbf` without the Sales Agent & Coupon module, and deployment is prohibited. Actual hosted Safepay redirect was therefore **not browser-verified**; signed webhook and tracker logic are covered by tests and the focused concurrency probe.
- **UI fixes rechecked:** desktop admin sales headers and filters, mobile agent topbar, mobile checkout banner readability, and icon rendering all verified visually.

**Hosted checkout closing action:** On an authorized disposable staging/test environment with sandbox keys and a publicly reachable HTTPS callback/webhook URL, use synthetic course, agent, coupon, student, and order data. Complete a sandbox payment and verify redirect, signed callback, exactly-once order/enrollment/coupon redemption/commission, repeated-callback idempotency, and cancelled/failed payment behavior with no commission or enrollment.

---

## 6. Defects & Exact Fixes

**Audit-driven functional fixes present in the working tree and verified:**

1. **Post-payout reversal lacked traceability**
   - Added `commission_adjustments` ledger, `reversed_from_status`, payout-linked debit records, balance subtraction, and admin/agent display.
2. **Late payment tracker could downgrade a paid order**
   - Added order row locking and paid-state protection; verified by `late tracker events never downgrade paid order`.
3. **Released/expired coupon reservation handling**
   - Redemption now occurs only with valid payment; expired reservations release capacity; verified by reservation tests.
4. **Agent portal/auth isolation gaps**
   - Added `AgentAuthMiddleware`, excluded sales agents from admin login, handled active/inactive agent login routing, and enforced mid-session revocation.
5. **Duplicate paid callbacks/commissions**
   - Added locked idempotent order handling and order-unique commission creation; verified by duplicate callback tests.

**UI defects found and fixed during this closure pass:**

6. **Missing icon glyphs rendered as tofu boxes** because `fa-ticket`, `fa-coins`, `fa-money-bill-transfer`, and `fa-chart-column` were absent from the local Font Awesome subset.
   - Mapped to subset-supported icons across admin sales and agent views.
7. **Coupons and Reports desktop filter layout stacked vertically** due to Bootstrap full-width controls combined with `flex-wrap`.
   - Removed form `flex-wrap`, added scoped `.page-header.sales-page-header` wrapping/alignment rules in `public/backend/css/admin.css`, and added `sales-page-header` to sales page headers.
8. **Mobile agent dashboard topbar was cramped/clipped.**
   - Added topbar flex wrapping, `flex-shrink: 0` for logo/link elements, and a full-width second row below `575.98px`.
9. **Mobile checkout banner text was unreadable over the course image.**
   - Added a checkout-scoped translucent white overlay at `max-width: 991.98px`.

No verified backend logic defect remains open after these checks.

---

## 7. Exact Files Changed

### UI fixes applied in final audit pass (uncommitted)

- `public/backend/css/admin.css`
- `resources/views/backend/sales/_tabs.blade.php`
- `resources/views/backend/sales/agent-show.blade.php`
- `resources/views/backend/sales/agents.blade.php`
- `resources/views/backend/sales/commissions.blade.php`
- `resources/views/backend/sales/coupons.blade.php`
- `resources/views/backend/sales/reports.blade.php`
- `resources/views/agent/dashboard.blade.php`
- `resources/views/agent/layout.blade.php`
- `resources/views/frontend/pages/courses/checkout.blade.php`

### Sales Agent & Coupon/RBAC implementation present in working tree and audited (not rewritten in final pass)

- **Services:** `app/Services/PaymentService.php`, `app/Services/CouponService.php`, `app/Services/CommissionService.php`
- **Models:** `app/Models/Commission.php`, `app/Models/CommissionAdjustment.php`, `app/Models/Coupon.php`, `app/Models/CouponUsage.php`, `app/Models/SalesAgent.php`, `app/Models/SalesPayout.php`
- **Controllers/middleware:** `app/Http/Controllers/AgentDashboardController.php`, `app/Http/Controllers/Backend/AdminSalesController.php`, `app/Http/Controllers/CheckoutController.php`, `app/Http/Controllers/Backend/AdminController.php`, `app/Http/Controllers/Auth/StudentAuthController.php`, `app/Http/Middleware/AgentAuthMiddleware.php`, `app/Http/Middleware/AdminAuthMiddleware.php`, `app/Http/Kernel.php`
- **Migrations:**
  - `database/migrations/2026_12_24_000001_upgrade_rbac_roles_and_permissions.php`
  - `database/migrations/2026_12_24_000002_create_sales_agent_and_coupon_tables.php`
  - `database/migrations/2026_12_25_000003_add_commission_adjustments_ledger.php`
- **Routes/tests:** `routes/web.php`, `tests/Feature/SalesAgentCouponModuleTest.php`
- **Views:** `resources/views/backend/sales/` and `resources/views/agent/` (also received UI fixes listed above)

Unrelated working-tree files, including `public/uploads/`, `vibe_images/`, and existing closure documentation, were left untouched.

---

## 8. Exact Test Commands & Results

| Command | Result |
|---|---|
| `php artisan test` | **112 passed (1,235 assertions)** — 13.24s |
| `php artisan test --filter=SalesAgentCouponModuleTest` | **19 passed (409 assertions)** — 3.20s |
| `php artisan test --filter=EnrollmentPaymentTest` | **10 passed (31 assertions)** — 1.68s |
| `php artisan test --filter=Rbac` | **58 passed (699 assertions)** — 7.61s |
| PHP syntax lint across `app/`, `config/`, `database/`, `routes/`, `tests/` | **No syntax errors** |

**Regression comparison:**
- Baseline: 106 tests / 1,143 assertions
- Final: 112 tests / 1,235 assertions
- Change: **+6 tests, +92 assertions**
- Existing tests were not removed, skipped, or weakened.
- Latest rerun matched the established baseline exactly: **112 passed / 1,235 assertions**.

**Additional verification executed:**
- Disposable MariaDB migration up/down/up, schema constraints, backfill, and preservation checks: PASS.
- Focused two-process MariaDB concurrency probe: final-coupon race produced one order/usage; duplicate paid callbacks produced one commission/enrollment; paid versus cancel preserved paid state.
- Browser verification at `1440×900` and `390×844`: PASS after UI fixes.

---

## 9. Remaining OPEN / BLOCKED Issues

| Item | Classification | Detail |
|---|---|---|
| Oracle MySQL 8 compatibility | **BLOCKED** | Not tested; only MariaDB 10.4.32 was available. Requires genuine MySQL 8 migration and test run before claiming compatibility. |
| Hosted Safepay redirect verification | **BLOCKED** | Local Safepay keys are absent, so local checkout shows setup warning. Signed webhook/tracker logic and idempotency are tested, but hosted redirect requires configured staging verification. |
| Stress/load testing | **LIMITATION** | Only focused two-process concurrency probing and feature tests were performed. No sustained load, soak, or stress testing was claimed. |
| RBAC migration history operational advisory | **OPEN (ops)** | Never edit already-applied `2026_12_24_000001_upgrade_rbac_roles_and_permissions.php`. Ship follow-ups as forward migrations; `PermissionService` live-resolves system permissions. Apply pending `000002` and `000003` forward during deployment. |
| Commit / push / deployment | **NOT PERFORMED** | All changes remain local and uncommitted by instruction. |

---

## 9A. Environment & Staging Readiness Verification (Latest Pass)

| Verification | Status |
|---|---|
| Oracle MySQL 8 migrations | **BLOCKED** — genuine Oracle MySQL 8 unavailable locally and on dev staging |
| Oracle MySQL 8 relevant tests | **BLOCKED** — same environment limitation |
| Safepay sandbox hosted redirect | **BLOCKED** — local keys absent; dev has sandbox config but lacks this module and deployment is prohibited |
| Signed callback and payment lifecycle | **PASS** — automated signed webhook, tracker, idempotency, cancellation and mismatch tests pass locally; live sandbox callback delivery not executed |
| Deployment migration readiness | **READY** — safe forward order verified; deploy not executed |
| Regression suite | **112 passed / 1,235 assertions** — exact baseline match |

**Environment evidence:**
- Local database: XAMPP MariaDB `10.4.32-MariaDB`, port `3306`; local Safepay keys absent.
- Dev staging inspected read-only: app revision `216fdbf`; database `12.3.4-MariaDB-log`; Safepay `environment=sandbox` with public key, secret key, and webhook secret present (values not read or printed).
- Oracle MySQL 8: unavailable; Docker ignored and no infrastructure installed.
- Production: not accessed or modified.

**Migration status and forward-order evidence:**
- Local existing DB: `2026_12_24_000001_upgrade_rbac_roles_and_permissions` **Ran**; `2026_12_24_000002_create_sales_agent_and_coupon_tables` and `2026_12_25_000003_add_commission_adjustments_ledger` **Pending**.
- Dev staging: old revision with no December RBAC/sales migrations present.
- Safe order: `000001` → `000002` → `000003`.
- `000002` adds nullable/defaulted order attribution columns and backfills `original_amount = amount`; creates new tables without deleting existing rows.
- `000003` adds nullable `reversed_from_status` and creates the adjustments ledger without deleting existing rows.
- Rollback after real production use is unsafe: `000002` drops sales/coupon/commission data and order attribution; `000003` drops the reversal ledger; `000001` drops roles/custom role data and converts `super_admin` to `admin`.
- Deployment checklist: commit/review when approved → back up DB → run `php artisan migrate --force` forward only → verify permissions assigned → smoke-test module flows. Never edit already-applied `000001`; use new forward migrations for corrections.

**Defects and changes in this verification pass:** none; no files changed.

---

## 10. Final Verdict

# CONDITIONALLY READY

The Sales Agent & Coupon module passes financial ledger/reversal, coupon-payment consistency, MariaDB migration compatibility, RBAC/auth isolation, browser verification, and full regression testing with no verified open code defect.

It is not marked `PRODUCTION READY` only because:
- Oracle MySQL 8 compatibility is untested/BLOCKED. XAMPP MariaDB can be used for local/MariaDB verification but does not prove Oracle MySQL 8 compatibility; if production is officially MariaDB-only, this must be an explicit project decision.
- Actual hosted Safepay redirect was not locally verifiable without configured keys, and dev staging cannot run the coupon hosted checkout without deploying the module.
- No stress testing was performed.

Once those environment-level checks pass (or MySQL 8 is formally waived for a MariaDB-only target) and migrations are deployed forward without editing already-applied migrations, the module can be treated as production ready.
