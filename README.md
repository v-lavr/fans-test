# FansAPI · P1

Laravel 13 tracks public profiles for local users. Each profile has one shared
schedule and one accepted snapshot per source scope. The operator UI uses Blade.
No frontend build is required.

The live scraper runs @imperatrona/onlyfans-scraper in a Node.js process.
Playwright remains a placeholder. The fixture provider uses its own scope.

## Local setup

Use PHP 8.4 with pdo_mysql, pcntl, posix and curl, Composer, Node.js with npm and Docker Compose.
From a fresh checkout run the following. Preserve any existing .env.

```sh
composer install
npm ci --omit=dev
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

- PHPUnit passed 11 tests and 146 assertions, including the existing health check.
  Coverage includes invalid responses, failed requests, valid zero, the 100000
  boundary, deduplication, stale snapshot and status writes, and running expiry.
  Ordering uses a controlled second MySQL connection, not a destructive worker crash.
- Two HTTP sessions and real Horizon with the fixture produced two tracking links,
  one profile and one matching full JSON snapshot.
  The repeat run recorded 49.67 ms for the job. Checked sign-in, ownership, direct
  link denial, invalid input, pending and fresh submissions, detail view and logout.
- Historical direct HTTP attempt before the Node adapter, one PHP worker sample: HTTP 400, failed, no accepted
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
timeout, 50 s lease and 60 s retry_after. The job has three total deliveries.
Redis retains a released job until its delay expires. A delivery after a committed
write skips fresh data. The scheduler waits one hour after terminal failure
before a new scheduled cycle. Manual requests may start one earlier.

| Failure | First retry | Second retry |
|---|---:|---:|
| HTTP 429 without Retry-After | random 10–25 s | random 20–50 s in 2 s increments |
| HTTP 500, 502, 503, 504 | 5 s | 10 s |
| Fetch process timeout or HTTP 408 | 10 s | 20 s |
| Invalid data, permanent 4xx, other unclassified failures | none | none |

Each account gets up to PROFILE_JOBS_PER_SECOND new dispatch slots per
calendar second (default 3). Redis serializes slot assignment. Excess jobs
enter the delayed queue and leave other accounts eligible. A manual request
uses its initiator. Scheduled work uses the lowest linked user ID. One shared
profile still gets one job. This is burst pacing, with no guaranteed share
under sustained overload. Retries follow their own backoff. After deployment
reload configuration and restart long-lived workers.

## Reproduce the incident

Run from the project root after setup. Run tests serially with disposable
fansapi_test (schema rebuilt) and Redis DBs 12 and 13. Clear cached config
with `php artisan config:clear`. PHPUnit runs the Laravel worker in process.
Node responses are local fixtures. No live request or Horizon is needed.

### Data regression

```sh
sh tests/Incident/broken.sh tests/Feature/ProfileIncidentTest.php
```

Expect exit 1 with an assertion diff for a_nested, the rate limits and the
server error. The shell helper patches temporary copies of the action and
job for this PHP process only. The old handler reads top-level likes, falls
back to zero and advances last_success_at even on errors.

```sh
INCIDENT_REPORT=1 vendor/bin/phpunit tests/Feature/ProfileIncidentTest.php
```

Expect exit 0. Compare the first six deliveries [before](evidence/before.txt)
and [after](evidence/after.txt). The fixed test then exhausts the retries,
checks the scheduler cooldown and verifies that the next cycle can start.

### Queue comparison

```sh
sh tests/Incident/broken.sh
vendor/bin/phpunit tests/Incident/QueueIncidentTest.php
```

Both runs should pass. The first asserts the defects and the second asserts
recovery. They share the same test, MySQL, one Redis worker and input order.
Each profile starts with 120000 likes. A sends ten 429s without Retry-After
(250 ms latency each), one empty 500 and one nested 200. B sends three valid
old-format 200s behind A. The test stops after 15 deliveries, switches the
fixture to a valid revision 11, advances Laravel time 61 s, scans the schedule
and drains the released jobs. The replay and ordering probes are separate.

| Metric | [Broken](evidence/broken-queue.txt) | [Fixed](evidence/fixed-queue.txt) |
|---|---:|---:|
| Valid refreshes after first 15 deliveries | 3 | 4 |
| Wrong zero writes | 12 | 0 |
| First B wait | 3100.4 ms | 925.7 ms |
| Peak oldest pending age during initial burst | 3 s | 3 s |
| Jobs awaiting retry when limits clear | 0 | 11 |
| Total fetch attempts including recovery | 15 | 26 |
| Final valid refreshes A / B | 0 / 3 | 12 / 3 |
| Fetch attempts per valid refresh | 5.00 | 1.73 |
| Remaining jobs | 0 | 0 |

A valid refresh requires HTTP 200, the expected stored likes and revision
and succeeded status. JobProcessed includes releases. First wait measures
dispatch request to JobProcessing with a monotonic clock, including setup.
Pending age samples the Redis ready-list head after each initial delivery,
using its original creation timestamp with one-second precision. Delayed jobs
are excluded until promoted. The peak did not improve. This is one local run.
The clock jump lets all retry delays expire together. It verifies recovery
but does not measure real recovery latency or continuous throughput.

The broken handler postponed 12 invalid snapshots by 72 hours. Fixed jobs
kept the last valid data until the retries succeeded. The trace links account,
profile, job UUID, delivery, attempt UUID, status and retry delay.

- Overlap uses an in-memory lease and a 51 s clock advance. A late revision 10
  overwrote revision 11 in the broken run. The fixed row kept 121000 likes and
  revision 11 in both JSON and columns.
- Replay reserves a real Redis job, runs the refresh action to commit the
  MySQL write and withholds ACK. After a simulated 61 s, the same job UUID
  returns. The old one-try worker rejects it. The fixed worker acknowledges
  the fresh snapshot without a second fetch. Both rows stay unchanged.
  This exercises redelivery without killing a process or testing Horizon restart.

See [architecture](architecture.md) for the application layout.
