# FansAPI architecture

See [the incident comparison](README.md#queue-comparison) for measured
local results with a single Redis worker and synthetic upstream responses.

An operator tracks a public OnlyFans username, retrieves its complete public profile
without OnlyFans login or a paid service, and inspects the last accepted snapshot. Multiple
users can follow the same profile. They share the data, schedule and refresh work.

## System overview

```mermaid
flowchart TD
    Login["Local sign-in"] --> Dashboard["Private dashboard"]
    Dashboard -->|Add username| Due
    DB -->|Owned list and latest state| Dashboard
    Manual["Artisan: profiles:fetch"] --> Due["Resolve tracked profile and check due time"]
    Timer["Scheduler: profiles:schedule every minute"] --> Due
    Due -->|Due| Queue["Unique refresh job in Redis"]
    Queue --> Worker["Horizon worker"]
    Worker --> Lock{"Acquire profile lock"}
    Lock -->|Busy| Stop["Skip without fetching"]
    Lock -->|Acquired| Reserve["Recheck scope and due time, assign attempt UUID in MySQL"]
    Reserve --> Action["RefreshProfile calls ProfileProviderInterface"]
    Config["PROFILE_PROVIDER"] -.-> Action
    Action --> Live["ScraperProvider"]
    Action --> Sample["FixtureProvider"]
    Action --> Stub["PlaywrightProvider: unavailable"]
    Live --> Validate{"Valid likes and revision?"}
    Sample --> Validate
    Validate -->|No| Reject["Report failure and keep last snapshot"]
    Validate -->|Yes| Write["Check attempt UUID and upstream revision"]
    Write --> DB[("MySQL")]
    DB --> Show["Artisan: profiles:show"]
    DB --> View["Read-only Blade profile page"]
```

All paths that acquire the lock release it by owner on exit. The lease bounds its
lifetime. No database transaction stays open during a network call.

## Components and responsibilities

| Component | Purpose |
|---|---|
| PHP 8.4 and Laravel 13 | One application for commands, HTTP reads, scheduling and jobs |
| Artisan | Track a username, request a due refresh, inspect a snapshot or run a scan |
| Scheduler | Scan tracked profiles in batches of 100 once per minute |
| Redis | Store queued jobs, account rate counters and execution locks |
| Horizon | Run and supervise the local worker |
| RefreshProfileJob | Carry profile and account IDs, pace dispatch and release retryable jobs |
| RefreshProfile | Coordinate eligibility, locking, retrieval, validation and conditional persistence |
| Container and config/profiles.php | Select one registered implementation at worker runtime |
| MySQL 8 InnoDB and Eloquent | Store shared profiles, user links, schedule and ordering state |
| Scout database engine | Integrate search on username and display name without a search UI |
| Blade | Render an existing snapshot with escaped text, without triggering a refresh |
| PHPUnit and Pint | Check focused business behavior and PHP formatting |

## File layout

```text
app/
  Console/Commands/
    FetchProfile.php
    ScheduleProfiles.php
    ShowProfile.php
  Http/Controllers/{SessionController,DashboardController,ProfileController}.php
  Models/User.php
  Jobs/RefreshProfileJob.php
  Models/Profile.php
  Profiles/
    Contracts/
      ProfileProviderInterface.php
    Providers/
      ScraperProvider.php
      PlaywrightProvider.php
      FixtureProvider.php
    Actions/
      TrackProfile.php
      RefreshProfile.php
  Providers/AppServiceProvider.php
config/profiles.php
resources/views/auth/login.blade.php
resources/views/dashboard.blade.php
resources/views/profiles/show.blade.php
routes/console.php
routes/web.php
tests/Feature/
  ProfileValidationTest.php
  ProfileConcurrencyTest.php
  ProfileScheduleTest.php
tests/Fixtures/profile.json
```

Contracts defines the shared provider interface. Providers contains replaceable
adapters. Actions contains two use cases. TrackProfile links a user and requests
due work from either UI or CLI. RefreshProfile validates and stores the result.
Laravel service providers remain in app/Providers.

## Provider contract

Every adapter implements `ProfileProviderInterface::fetch(string $username): object`.
Return a decoded public object or report an explicit failure. Keep the provider name,
client objects, credentials and response bodies out of queue payloads.

| PROFILE_PROVIDER | Adapter | Intended behavior |
|---|---|---|
| scraper (default) | ScraperProvider | Primary live source selected for P1, [imperatrona/onlyfans-scraper](https://github.com/imperatrona/onlyfans-scraper). |
| playwright | PlaywrightProvider | Explicit unavailable error. No browser launch. |
| fixture | FixtureProvider | Read a local sample in a separate data scope. |

The selected scraper has a Node.js runtime dependency. Its resource cost remains
unmeasured here. Previous Chrome measurements cannot establish scraper performance.
Changing registered sources requires configuration reload and worker restart. Reject
unknown selections and queued work from a different scope. Never silently substitute
a fixture for a failed live request.

## Data ownership

```mermaid
erDiagram
    USERS ||--o{ PROFILE_USER : tracks
    PROFILES ||--o{ PROFILE_USER : shared
    USERS {
        bigint id PK
        string email UK
    }
    PROFILE_USER {
        bigint user_id FK
        bigint profile_id FK
    }
    PROFILES {
        bigint id PK
        string scope
        bigint external_id
        string username
        string display_name
        bigint likes
        json raw_payload
        string refresh_status
        string failure_summary
        uuid dispatch_id
        int fetch_attempts
        datetime retry_at
        datetime queued_at
        uuid attempt_id
        bigint revision
        datetime last_attempt_at
        datetime last_success_at
        datetime next_due_at
    }
```

Each Laravel user is a local account. Enforce unique user/profile pairs and
unique scoped usernames and known external IDs. Index scope and next_due_at.
New tracked rows may have no accepted snapshot. A null due time makes them eligible
immediately. A failed first fetch must never look like a profile with zero likes.

The live provider supplies reactedCount. The normalizer also accepts likes and
profile.likes. Counts must be nonnegative integers. The refresh action verifies the returned username, positive integer ID and any
previously accepted external ID. Preserve every public field in raw_payload, including
nested objects, unknown keys and explicit nulls. Name, avatar, media counts and
subscriber count are optional. Never interpret upstream HTML as trusted markup.

## Refresh lifecycle

1. Manual and scheduled requests use the same eligibility rule. A fresh profile
   reuses the saved result. A conditional MySQL update assigns one dispatch_id
   for all tracking users. An expired ID cannot reserve a new attempt.
2. Acquire a nonblocking Redis lock for that profile. Recheck scope and eligibility.
   Assign a new attempt_id UUID in a short row-locked transaction before calling the source.
3. Validate the response before replacing data. Reject errors,
   missing or invalid likes. Explicit zero is valid.
4. Lock the row and verify the tracked username, scope, running status, expiry and attempt_id.
   Save the snapshot and timestamps atomically. Once a revision has been accepted,
   reject missing, equal or lower revisions and preserve the last valid snapshot.
5. Calculate next_due_at from the successful commit time in UTC. Above 100000 likes
   use 24 hours. Exactly 100000 and below use 72 hours. The first eligible scan
   may occur up to one scan interval after that boundary under normal operation.

OnlyFans responses without a revision use attempt_id alone. A UUID identifies
the current attempt but cannot prove upstream freshness.

Initial local settings are one worker, a 25 s fetch deadline, a 35 s job timeout,
a 40 s Horizon timeout, a 50 s execution lease and a 60 s Redis retry_after.
The 128 MiB PHP limit excludes child processes. Measure their memory separately.
The 1 MiB response cap must cause an explicit failure on overflow, never truncation.

## Conditional status updates and expiry

Record last_attempt_at when assigning attempt_id. A superseded attempt cannot
update data or status, even if the newer attempt failed. Never accept an expired
completion.

Every minute the existing scheduler conditionally marks running attempts older
than 90 seconds failed. Preserve last valid data and timestamps. Do not redispatch
the expired row during the same pass. No additional service is required.

## Queue recovery

A manual request uses its initiator’s account. The scheduler uses the lowest
linked user ID. Laravel RateLimiter checks both dispatch and execution per account.
Throttled deliveries leave fetch_attempts unchanged. The job permits three actual
fetches within a 15-minute delivery window. The scheduler invalidates lost jobs
after 15 minutes past queued_at or retry_at, whichever is later. A new scan can
then reserve a fresh dispatch ID. HTTP 429 uses jitter. Transient server errors
use exponential backoff. Network failures and timeouts use increasing delays.
After exhaustion retry_at schedules a new cycle in one hour. HTTP 403 waits one
day. Other permanent 4xx responses require a manual request. Failed attempts
keep the previous snapshot and next_due_at.

## Operator experience

- `php artisan profiles:fetch madison420ivy --user=alice@example.test` tracks and requests work.
- `php artisan profiles:show madison420ivy --raw` inspects the complete accepted payload.
- `php artisan profiles:schedule` scans due profiles.
- `GET /profiles/madison420ivy` displays the saved snapshot in the active scope.

Sign in with a local Laravel user at /login. The private dashboard lists only
profiles tracked by the user. POST /profiles accepts a username and
queues the first fetch. A pending fetch is shared and a fresh snapshot is reused.
The dashboard shows queued, running, succeeded or failed on reload. These are
the latest shared outcomes for tracked profiles. Other users, their lists and
Horizon internals remain private. Logout invalidates the session.

The authenticated read-only detail page shows source, username, ID, optional name, likes, available
media counts, last success and next due time. Distinguish zero from unavailable data.
Show a clear empty state for a tracked profile without a snapshot and return 404 for
an unknown or untracked username. Read only the selected scope. Reloading must never enqueue work,
contact OnlyFans or download media. The local dashboard is optional in Goal.md and requested for this project.

## Verification and fit with Goal.md

| Assessment area | P1 coverage | Remaining evidence for the full assignment |
|---|---|---|
| Data retrieval (70%) | Complete public snapshot, manual live verification, shared scheduled refresh | Demonstrate a real fetch and compare all fields with that same response. Measure elapsed time and process-tree memory. |
| Queue recovery (15%) | Unique dispatch, execution lock, guarded writes and bounded timeouts | Verify sustained overload and real worker termination. |
| Operational evidence (15%) | Safe failure reporting, focused tests and setup guide | Document production response and scaling limits. |

Keep P1 automated tests focused on failed or malformed responses, valid zero,
duplicates, older results arriving last and scheduling boundaries. Verify the page
and live retrieval manually. A completed job alone never proves a successful refresh.

The 50 million jobs/day
scenario is a planning question. A local run cannot establish that capacity.

See the [P1 specification](specs/001-refresh-public-profiles/spec.md),
[plan](specs/001-refresh-public-profiles/plan.md) and
[tasks](specs/001-refresh-public-profiles/tasks.md).
