# FansAPI · P1

Laravel 13 tracks public profiles for local users. Each profile has one shared
schedule and one accepted snapshot per source scope. The operator UI uses Blade.
No frontend build is required.

**Live acceptance is open.** The default scraper is a direct anonymous HTTP
adapter. It returned HTTP 400 during verification. The planned imperatrona
integration is absent. Playwright is an explicit placeholder. The fixture
path works independently and is never a fallback for live work.

## Local setup

Use PHP 8.4 with pdo_mysql, pcntl, posix and curl, Composer and Docker Compose.
From a fresh checkout run the following. Preserve any existing .env.

```sh
composer install
cp -n .env.example .env
php artisan key:generate
```

Generate a local password with `openssl rand -hex 24` and set DB_PASSWORD in
.env before starting the database. Keep that value for the lifetime of the volume.
Set PROFILE_PROVIDER=fixture for the local demo. The example uses MySQL on
127.0.0.1:13306 and Redis on 127.0.0.1:16379 with Predis. These settings are
for isolated local development only.

```sh
docker compose up -d
docker compose exec -T mysql sh -c 'until MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -e "SELECT 1" >/dev/null 2>&1; do sleep 2; done; MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -e "CREATE DATABASE IF NOT EXISTS fansapi_test"'
php artisan config:clear
php artisan migrate
php artisan db:seed --class=LocalUserSeeder
```

The seeder prompts for email and password (12+ characters). Run it once per user.
Use alice@example.test and bob@example.test to follow the examples. The Laravel
login is local. No OnlyFans credentials are used.

## Run

Start each long-running process in its own terminal using the same environment.

```sh
php artisan horizon
php artisan schedule:work
php artisan serve
```

Open [the login page](http://127.0.0.1:8000/login), sign in and add
`madison420ivy`. Refresh the list to see the latest state. A second user must
track the same name before viewing it. This reuses pending work or a fresh result.
The local fixture contains only this username. Other names fail explicitly.

Equivalent CLI operations:

```sh
php artisan profiles:fetch madison420ivy --user=alice@example.test
php artisan profiles:fetch madison420ivy --user=bob@example.test
php artisan profiles:schedule
php artisan profiles:show madison420ivy --raw
```

A queue receipt does not establish a successful refresh. Check the source label,
refresh_status and last_success_at. The raw option prints personal profile data
to the terminal. Do not copy it into logs.

To switch providers, drain and stop the scheduler and workers, edit PROFILE_PROVIDER,
run `php artisan config:clear` and restart the processes. Keep the fixture and
live checks separate. To make a single live check, leave the scheduler stopped,
select scraper, enqueue the target once and run
`/usr/bin/time -l php artisan queue:work redis --once` on macOS. Inspect the
result with profiles:show. If a valid response is available, compare all public
fields including nested and null values against the same response, verify
madison420ivy / 5140520 and check likes against reactedCount.
Switch back explicitly for fixture work. Stop containers with `docker compose stop`.

## Checks and results

Run `php artisan test --compact` against the dedicated local fansapi_test database.
The suite rebuilds that database. Never point it at a shared DB. Redis test keys
use a separate prefix and logical databases 12 and 13. Run the suite serially.

Local observations on 2026-12-20:

- PHPUnit passed 5 tests and 58 assertions, including the existing health check.
  Coverage includes invalid responses, failed requests, valid zero, the 100000
  boundary, deduplication, stale snapshot and status writes, and running expiry.
  Ordering uses a controlled second MySQL connection, not a destructive worker crash.
- Two HTTP sessions and real Horizon with the fixture produced two tracking links,
  one profile and one matching full JSON snapshot.
  The repeat run recorded 49.67 ms for the job. Checked sign-in, ownership, direct
  link denial, invalid input, pending and fresh submissions, detail view and logout.
- Separate direct live fetch, one PHP worker sample: HTTP 400, failed, no accepted
  snapshot. Job 525.51 ms, process wall time 0.81 s, peak RSS 61,652,992 bytes.
  These measure a failed request. No successful live performance claim is made.
- A separate clean Chrome page check returned HTTP 200, 87 fields, target ID
  5140520 and reactedCount 617431. This browser observation was outside the app
  and did not verify live persistence. The count is time-dependent.

## Design limits

MySQL stores full JSON. Redis protects unique dispatch and execution. Each refresh
gets an attempt_id UUID. Only the current running attempt may save a result.
After the first upstream revision, subsequent responses must carry a strictly
higher revision. Unversioned live profiles keep revision null.
A successful update is due again after 24 hours above 100000 likes or 72 hours
otherwise. The minute scheduler expires running attempts older than 90 seconds.
The single local worker uses a 25 s HTTP deadline, 35 s job timeout, 40 s supervisor
timeout, 50 s lease and 60 s retry_after. Each job attempts once. Failed due profiles
can be selected on the next scan. Keep automatic scheduling off for unavailable live
sources. P1 does not implement incident replay, account fairness or retry policy.

See [architecture](architecture.md) and the [P1 specification](specs/001-refresh-public-profiles/spec.md).

## Reproduce the incident

Run from the project root after local setup. Start MySQL and Redis with
`docker compose up -d` and run `php artisan config:clear`. Use a disposable
`fansapi_test` database because PHPUnit refreshes its schema. The test uses
Redis DB 12 with a unique queue. It runs the worker in the PHPUnit process
and mocks the Node process using `tests/Fixtures/incident.json`. No Horizon,
scheduler, login or external requests are needed.

### 1. Reproduce the broken handler

On macOS or Linux, load a patched copy of RefreshProfile for one test process.
The patch models the specified bug and leaves the application files intact.

```sh
tmp=$(mktemp -d) &&
patch -s -o "$tmp/RefreshProfile.php" app/Profiles/Actions/RefreshProfile.php < evidence/incident.patch &&
INCIDENT_REPORT=1 php -d auto_prepend_file="$tmp/RefreshProfile.php" vendor/bin/phpunit tests/Feature/ProfileIncidentTest.php
```

Expect one assertion failure (exit 1). Check that a_nested stores 0 instead of
121000 and the 429 and 500 rows show succeeded with 0. A setup error or a
patch failure does not reproduce the incident.

### 2. Repeat against the current handler

```sh
INCIDENT_REPORT=1 vendor/bin/phpunit tests/Feature/ProfileIncidentTest.php
```

Expect exit 0. The worker processes six FIFO jobs for two accounts. Each
profile starts with 120000 likes. Account A submits the old format, the
nested format, two 429s without Retry-After and an empty 500. Account B
submits one valid nested response. The test reads MySQL after each job.
`success_advanced=1` means last_success_at moved forward.

| Observed metric | [Broken](evidence/before.txt) | [Current](evidence/after.txt) |
|---|---:|---:|
| Jobs processed | 6 | 6 |
| Valid refreshes | 1 | 3 |
| Fetch attempts per valid refresh | 6 | 2 |
| Incorrect zero writes | 5 | 0 |
| Maximum pending age (simulated seconds) | 5 | 5 |

The broken handler defaults missing top-level likes to zero and advances the
success timestamp even on errors. The current handler accepts nested likes
and preserves 120000, revision 10 and the previous success time on errors.
The clock advances one simulated second per job. B still waits behind A.
This test covers data integrity. It does not measure real latency or
demonstrate retries, recovery from rate limits, fairness or a worker crash.

### 3. Broken queue baseline

Use the disposable MySQL database and Redis setup above. Run separately from
other tests because DatabaseMigrations rebuilds fansapi_test. From the project root:

```sh
tmp=$(mktemp -d) &&
patch -s -o "$tmp/RefreshProfile.php" app/Profiles/Actions/RefreshProfile.php < evidence/incident.patch &&
php -d auto_prepend_file="$tmp/RefreshProfile.php" vendor/bin/phpunit tests/Incident/BrokenQueueIncidentTest.php
```

These three diagnostic tests pass when the defects are observed. They are
outside the default suite. The temporary handler is the same as in step 1.
The [recorded run](evidence/broken-queue.txt) contains individual job and
attempt IDs, HTTP outcomes, wait times and values read back from MySQL.

One Laravel worker drains a private Redis FIFO queue. A submits ten 429s
without Retry-After (250 ms of simulated upstream latency each), one empty
500 and one nested 200. B submits three valid old-format 200s behind A.
All rows start at 120000 likes. The delay models slow upstream responses,
not a retry or a production latency estimate. Only the Node call is faked.

| Burst metric | Broken |
|---|---:|
| Jobs processed / fetch attempts | 15 / 15 |
| Valid refreshes A / B | 0 / 3 |
| Fetch attempts per valid refresh | 5.00 |
| False successes writing zero | 12 |
| First B job wait | 2920.4 ms |
| Peak oldest pending age | 3 s |

Wait uses a monotonic clock from dispatch request to JobProcessing. Pending
age uses Redis head creation time sampled after each completion at one-second
resolution. Timing varies. The worker starts after all submissions, so wait
includes setup. The burst metrics exclude the following probes.

- After removing the simulated rate limit and advancing Laravel time by 61 s,
  a scheduler scan queued zero jobs. All 12 wrong zeros remained because the
  broken handler scheduled them 72 hours ahead. There were no retries.
- To force reverse completion, the first fetch pauses while a second fetch
  runs after advancing the in-memory lock clock by 51 s. Revision 11 writes
  zero. The late revision 10 replaces the payload with 120000 likes but the
  column stays zero. Eloquent sees 120000 as unchanged on the original model.
  This controlled interleaving does not require two OS processes.
- The replay probe interrupts a reserved job after the autocommitted MySQL
  update and before Redis acknowledgement. Advancing Laravel time 61 s past
  reservation triggers redelivery with the same UUID (retry_after 60 s).
  With tries=1 the worker rejects delivery 2 before fetching again. The row
  stays unchanged. This tests Redis redelivery and the attempt limit, not
  handler idempotence, a process kill or Horizon supervision.
