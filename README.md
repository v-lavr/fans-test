# test task

## How I got here

I spent **approx 7 h** on this, including setup and tests. Honestly, the first 15 minutes went into understanding the exercise =)

I went to onlyfans to check the page structure and where I can get the needed data.
Watching the page load, I spotted [the user endpoint](https://onlyfans.com/api2/v2/users/justinefitness). 
I tried Curl - failed, possibly because of Cloudflare. 
Playwright worked, but I knew from my previous experience it could use a lot of RAM.

After drafting the app flow, I spent about an hour trying to reproduce the HTTP request. The interesting headers were `app-token`, `x-bc`, `time` and `sign`. The client JavaScript calculates a signature using changing rules (I realized that this might take a long time)
Since packages were allowed =), I chose `@imperatrona/onlyfans-scraper` to handle that.

Five live fetches of `madison420ivy` returned 87 fields each, averaging **97 MiB peak RSS** for PHP and Node.js. One Playwright page load peaked at **721 MiB** for Node.js and Chrome (so I settled on a scraper)

## How it works

Users share one snapshot per profile, so following the same person twice costs one fetch. Horizon picks up a profile ID from Redis, calls Node.js and saves the validated JSON in MySQL. Refreshes run every 24 hours above 100,000 likes and every 72 hours otherwise.

The fetch (25s), job (35s) and Horizon (40s) timeouts expire before the Redis lock (50s) and redelivery (60s). MySQL checks the attempt ID and revision before accepting a write.

## What broke

In the simulation, `likes` moved to `profile.likes`. The [old handler](evidence/before.txt) replaced 120,000 likes with zero, logged success and postponed the next refresh for 72 hours. HTTP 429 and empty 500 responses caused the same damage.

The [fix](evidence/after.txt) accepts both formats plus live `reactedCount`. Zero is valid. Invalid responses preserve the snapshot and last success. Revision 11 keeps its 121,000 likes even when revision 10 arrives last.

## In production

- **First 15 minutes.** Compare queue age and last successful refreshes by account. Check 429s, 5xx errors and response shape. Pause suspect writes, throttle noisy accounts and preserve good snapshots.
- **Rollout.** Start with a few accounts, compare stored values with upstream responses and expand gradually. If invalid writes appear or failures spike, pause writes and revert to a known safe build.
- **Recovery.** Requeue affected profiles in small batches. Verify likes, revisions and success timestamps in MySQL. Check that queue age and retries return to baseline across accounts.

## What I'd measure next

50 million jobs a day averages 579 per second. I'd measure peak arrivals, p95 duration, concurrency, retries, upstream limits, MySQL writes, Redis latency and the busiest accounts. A shared queue can still get crowded. Starting Node.js per fetch is my first suspected bottleneck. I'd profile CPU and memory under load, then benchmark a small pool of reusable clients.

