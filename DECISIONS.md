# Decisions

Short records of why the system is built the way it is. ADR-001 to ADR-007 are
in [docs/architecture.md](docs/architecture.md).

## ADR-008: Lock the invoice first, then the payment

**Context.** Ten simultaneous payments on one invoice lost 7 or 8 to deadlocks.
Inserting a payment makes PostgreSQL take a shared lock on its invoice (the
foreign key check). The balance update then needed the exclusive lock, so two
payments each held the shared lock and waited for the other.

**Decision.** `PaymentReconciler` is the only code that changes a payment and
its invoice. It locks the invoice, then the payment, before writing anything.

**Trade-offs.**
- Payments on the same invoice wait for each other. Different invoices do not.
- Retrying after a deadlock was rejected: it hides the cause and fails again
  under more load.
- New code that touches both rows must go through this class, or follow the
  same order.

**Evidence.** `backend/tests/Concurrency` races separate PHP processes against
PostgreSQL. The tests fail on the code before this change.

## ADR-009: Payments follow a fixed set of status changes

**Context.** Replaying a gateway callback turned a refunded payment back into a
completed one. A callback with the wrong amount turned a refund into `failed`.

**Decision.** Only these changes are allowed, and they are checked while the row
is locked:

| From | To |
|---|---|
| `pending` | `completed`, `failed` |
| `completed` | `refunded` |

**Trade-offs.**
- A repeated callback for a settled payment gets a 200, so the gateway stops
  retrying.
- A valid callback for a `failed` or `cancelled` payment is logged as critical
  and not credited. Someone has to review it. That is slower, but crediting
  money we cannot explain is worse.
- Partial refunds are not supported.

## ADR-010: PostgreSQL stays on Supabase

**Context.** The Render blueprint created a second, empty database and passed
its address as `DATABASE_URL`, a name Laravel does not read here (it reads
`DB_URL`). The deploy would have failed at the migration step.

**Decision.** Production uses the Supabase database, through its session pooler,
with TLS required. CI runs the same major version, 17.

**Trade-offs.**
- Session pooler, because
  [Render only supports IPv4](https://supabase.com/docs/guides/platform/ipv4-address)
  and Supabase's direct connection is IPv6. Transaction pooling was rejected: it
  does not support prepared statements, which Laravel uses.
- Supabase pauses free projects that are idle for a week. Production needs a
  paid plan.
- `sslmode=require` encrypts the connection but does not verify the server's
  certificate. `verify-full` is the next step.

**Before going live.**
1. Turn off the Supabase Data API. It exposes the `public` schema, and these
   tables have no row level security because Laravel enforces tenancy.
2. Set `DB_URL` in the Render dashboard. Never commit it.
3. Check existing data for repeated `payments.transaction_number` values. The
   new unique index cannot be created while there are any.

## ADR-011: Clear dependency advisories by upgrading, not by ignoring them

**Context.** The lock files had known vulnerabilities: 103 advisories in the
backend's production packages and 20 vulnerable packages in the frontend. The
CI audit fails on them.

**Decision.** Upgrade until both audits are clean, and keep the audit rules as
they are. Before a dependency that handles money or sign-in moves up a major
version, tests must cover how we use it.

**Trade-offs.**
- Guzzle moved from 7 to 8 with Laravel's own update. Pinning 7 would have
  changed less, but left a pin to maintain. `SSLCommerzDriverTest` sends real
  HTTP to a stand-in server instead of using `Http::fake()`, which skips the
  client being upgraded. It passed on both versions. It does not prove that
  SSLCommerz itself behaves like the stand-in.
- Zod 3 has no fix for its advisory, so the forms moved to Zod 4. The real risk
  was low, because Zod only checks input in the user's own browser. An ignore
  rule would have been quicker, but would also hide later advisories.
- Zod 4 rejects infinite numbers and words its built-in messages differently.
  Our own messages are unchanged.

## ADR-012: Account emails go through the queue

**Context.** Verification and reset emails were sent during the request. Any
mail failure returned a 500: sign-up created the account first, so trying again
said the email was taken. Production uses Amazon SES, whose library was not
installed, so every send would have failed.

**Decision.** The queue worker sends account emails, with up to five attempts
over about 20 minutes. Reset jobs are encrypted because they carry the token.
Asking for a reset gives the same answer whether or not the account exists.

**Trade-offs.**
- The user no longer sees a failed send. Someone has to watch `failed_jobs`,
  and no email goes out while the worker is down.
- Someone who mistypes their email is not told. Sign-up still reveals whether an
  email is taken; hiding that would need sign-up to finish by email.
- The AWS library adds about 80 MB. SMTP would avoid it, but needs its own
  credentials.
- A reset also signs out the browser it happens in. Otherwise the old session
  would make the next sign-in fail once.
- Reset links carry the token in the query string, so analytics drops query
  strings from every URL.
