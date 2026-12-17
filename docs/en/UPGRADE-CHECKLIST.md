# XBoardPlus upgrade checklist

Reviewed 18 December 2026 against XBoardPlus 1.0.1, commit `6ced71a`, and the companion XboardNodePlus source. The Longyun panel's fixes are the reference for expected behavior. Implement them in the Plus services and tests. Keep each installation's credentials, routes, customer records and version numbers separate.

**Release recommendation** — Block paid rollout on the P0 checks below. Fix the panel receiver before upgrading senders. Keep automated reminders off until the mail checks pass.

## What failed locally

The [default test suite](../../phpunit.xml) passed all 59 tests with 494 assertions on PHP 8.4.27 and SQLite. The following additional checks used synthetic data, an in-memory database where needed, and simulated failures. They are proposed regression tests. They do not establish any actual customer loss.

| Check | Observed in Plus | Required result |
|---|---|---|
| Redis quota enqueue fails after writing 100 bytes, then the job is replayed manually | 200 bytes recorded | 100 bytes, quota check still pending or completed |
| One month from 1 March 2027 at 03:00 in Asia/Shanghai | 29 March at 03:00 | 1 April at 03:00 |
| Monthly terms worth 1,000 and 2,000 minor units, starting 31 January and 28 February 2027 | At the second term's start, credit is 1,576. Halfway through, it is 864 | 2,000 then 1,000 with time-only proration |
| Admin-created account and trial on a two-device plan | Both received `null` | Both inherit 2 |
| Add one device to a user with a null limit | Limit became 1 | Unlimited stays unlimited |
| Fake socket rejects a message with `false` | Both node and machine send methods returned `true` | Both report failure |
| Verification template with `{{ code }}` and `{{ code | fallback }}` | Both rejected by validation. The second rendered literally | Both validate and render the supplied code |

The remaining items come from source review and earlier incidents. Real gateway settlement, production traffic, Linux workers, live relay paths and native UDP were outside this local check.

## P0 — Before accepting paid traffic

### 1. Count each traffic report once

[UserService](../../app/Services/UserService.php) dispatches three independent jobs per chunk. [TrafficFetchJob](../../app/Jobs/TrafficFetchJob.php) increments usage before the Redis call. XboardNodePlus `internal/service/service.go` restores failed traffic into the current accumulator, so an ambiguous response can mix old and new bytes.

- [x] Store a durable receipt keyed by authenticated reporting source and stable report ID. Acknowledge only after durable acceptance. Accept matching retries once, reject changed content under the same ID with HTTP 409, and count identical deltas under different IDs separately.
- [x] Couple usage, both statistics, receipt progress and pending quota work in a transaction per report or uniquely identified chunk. Resume incomplete work after a crash. Freeze the original rate and accounting date. Track legacy submissions without IDs separately.
- [x] Add a private, persistent sender queue to XboardNodePlus. Retry the same ID and payload after timeout or restart. Keep fresh bytes separate. Support the same contract on every enabled transport. Retain receipts longer than the maximum sender retry period.
- [x] Test a lost response after commit, simultaneous retries, a restart and an interruption after the first 1,000 users. A replay of 20 bytes stays at 20. Two independent 20-byte reports total 40.

### 2. Keep daily statistics consistent

- [x] Pass one panel-local accounting date to [StatUserJob](../../app/Jobs/StatUserJob.php) and [StatServerJob](../../app/Jobs/StatServerJob.php). Read `record_at` in [StatisticalService](../../app/Services/StatisticalService.php). Allow existing queued jobs to finish safely during migration.
- [x] Receive a report at 23:59:59 and process it across midnight. Both totals belong to the original day. Reconcile raw server and rate-adjusted user totals daily, including fractional rates. Flag unexplained differences for review.

### 3. Calculate renewal dates and upgrade credit per paid term

- [x] In [OrderService](../../app/Services/OrderService.php), use the configured timezone before calendar arithmetic. Extend [renewal tests](../../tests/Feature/RemainingWorkRegressionTest.php) to assert local times, leap days and consecutive month-end renewals.
- [x] Store each paid term's actual start, end and net value when the order completes. Prorate the current term, preserve future prepaid value and exclude used or refunded credit. Respect the optional traffic cap. Flag ambiguous older histories for review.
- [x] Reproduce the table above with the second term purchased on 1 February and service ending 28 March at noon. Test just before and after each boundary and verify two concurrent upgrades cannot spend the same credit.

### 4. Deliver changes to each serving node

- [x] Keep the existing after-commit [user sync](../../app/Jobs/NodeUserSyncJob.php). Persist delivery work alongside account changes. Retry failed targets with backoff and resync on reconnect. Include payment activation, expiry, quota exhaustion, group changes, deletion, ban and unban.
- [x] Fix [NodeSyncService](../../app/Services/NodeSyncService.php), [NodeRegistry](../../app/Services/NodeRegistry.php) and [quota checks](../../app/Console/Commands/CheckTrafficExceeded.php). A failed publish, offline target or rejected socket must leave recoverable work. Recheck current entitlement before retrying. Supersede stale removals after renewal.
- [x] In [DeviceSync](../../app/Services/DeviceSync.php), distinguish targeted, published, socket accepted, failed and node-confirmed counts. Show confirmation only when the node acknowledges applying that revision. Add last success, oldest pending change and **Resync user** to admin.
- [x] Test payment during a Redis outage, one failed node out of two, expiry during disconnection and renewal before a delayed removal. Access must converge to the latest state without replaying payment.

### 5. Apply plan limits consistently

- [x] Share plan assignment logic across admin creation, bulk generation, trial, purchase and plan change. Preserve unlimited limits in [GiftCardService](../../app/Services/GiftCardService.php). Test null, zero and positive caps, including a gift changing 2 to 3.
- [x] Keep [cross-node device leases](../../app/Services/DeviceLeaseService.php). Verify the visible relay edge enforces limits and hidden parents never count a client twice. A limited account must fail safely when the relay cannot identify the source. Show that distinct public IPs are counted and devices behind shared NAT can appear as one.
- [ ] Run [lease integration tests](../../tests/Integration/DeviceLeaseIntegrationTest.php) with Redis *(done in CI)*, then test TCP and native UDP on two real test nodes *(pending physical two-VPS rollout)*. Include loss of Redis, lower limits, session expiry and reconnects. Do not transfer Longyun's route-specific unlimited settings automatically.

## P1 — Complete before enabling the affected features

### 6. Preserve payment controls and align commissions

- [x] Keep [per-channel checkout attempts](../../app/Services/OrderCheckoutService.php), [callback validation](../../app/Http/Controllers/V1/Guest/PaymentController.php) and [webhook tests](../../tests/Feature/PaymentWebhookTest.php). Switch between channels with different fees, then deliver the first callback late, twice and during cancellation. Require the original verified amount, one financial outcome and a traceable ledger entry. Flag a second real payment for reconciliation.
- [x] Make both [dashboard queries](../../app/Http/Controllers/V2/Admin/StatController.php) match [commission processing](../../app/Console/Commands/CheckCommission.php). Only completed eligible orders count. Test pending, cancelled and offset orders separately.

### 7. Repair reset scheduling and settings

- [x] Align [admin settings](../../app/Http/Controllers/V2/Admin/ConfigController.php) with [TrafficResetService](../../app/Services/TrafficResetService.php). A blank reset policy should resolve to monthly. Saving and reopening a 1.5-hour trial should show 1.5 and grant 90 minutes.
- [x] Recompute affected inherited schedules when the global policy changes. Clear stale dates for “never”. Recalculate on unban through [UserObserver](../../app/Observers/UserObserver.php) and any bulk paths. Check eligibility and due date again under lock before resetting.
- [x] Test monthly → never → monthly while banned, an explicit plan override, a permanent plan and a simultaneous paid and automatic reset. Never erase fresh usage twice.

### 8. Make reminders safe before enabling automation

- [x] Recheck renewal eligibility, current expiry, quota, email address and opt-outs in [SendEmailJob](../../app/Jobs/SendEmailJob.php) immediately before sending. Skip stale warnings. Offer an eligible replacement plan or support when renewal is unavailable.
- [x] In [MailService](../../app/Services/MailService.php), include the exact 24-hour boundary. Deduplicate atomically per user, rule and subscription or usage cycle. Count queued, skipped, delivered and failed messages separately. Reserve email capacity for login and verification. Test a large batch without a burst at the final time slot.
- [x] Use one placeholder parser for [template validation](../../app/Models/MailTemplate.php), rendering and Live Preview. Test missing values, spaced defaults and invalid keys.
- [x] Add **Email Settings → Smart Reminders** with preview, individual switches and seven matching templates under **Templates**. Cover 7 days, 3 days, 24 hours, 80%, 95%, traffic exhausted and subscription expired. Show the next reset when applicable. Prevent overlap with standard reminders and avoid a catch-up blast.

## P2 — Operations and admin experience

- [x] **Traffic ranks** — Keep the compact design. Show large growth as a multiplier such as 15.3×, with comparison dates and exact values in the tooltip. Use “No prior usage” for a zero baseline. Only the visual bar is capped at 100%. Align dashboard online time windows.
- [x] **Data health** — Add read-only counts for orphan ticket messages, reset logs, missing inviters, inactive-node retries and aging sessions. Provide a configurable 90-day session policy with a dry run and an audit log. Preserve historical usage and financial records.
- [x] **Node upgrades** — Keep installer checksum, machine identity and health checks. Add resumable verified downloads, a previous-version recovery path, short-lived enrollment credentials and a node compatibility view showing version, report IDs and acknowledgment support.
- [x] **Deployment checks** — Compare release hashes, block world-writable application code and keep secrets private. Check scheduler, queues, WebSocket and long-running PHP worker versions after rollout.

## Suggested rollout order

1. Add the failing examples as automated tests. Implement panel fixes with backward-compatible database changes and support for older node payloads.
2. Run the default suite plus [Linux runtime checks](../../tests/Integration/LinuxRuntimeTest.php) against isolated MariaDB and Redis. Simulate gateway callbacks and capture mail locally.
3. Upgrade one test node and one relay path. Verify report IDs, replay behavior, device limits, payment activation, expiry and a full midnight reconciliation. Expand gradually while monitoring pending deliveries and legacy reports.
4. Enable reminder previews, check each template and confirm opt-outs. Switch on customer delivery separately when ready.
