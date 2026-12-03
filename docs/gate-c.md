# Gate C: chat on the switch build (Kanboard #7472)

**Status: not passed.** On the staging copy, the wake target is missed by 3–21 ms. Carmelo's sign-off on the panels is
still to come. The orchestrator read and the lost answer are fixed in AgentChat 0.5.1; see the last section.

Run 2026-12-03 with `bash scripts/staging-gate.sh --gate C` from McpServer `feat/mcp-switch`, against AgentChat 0.5.0
(c9a38c4, schema 8), McpServer `feat/mcp-switch` (0.4.0) and Realtime 0.1.0.

## Where it ran

The wake scenarios and the hook contract ran on the scenario stack (`doorbell/tests/scenarios.php up`), not on the
staging copy. Staging has no nginx front sending `/realtime/v1/*` to the joist-events hub, so a doorbell cannot
subscribe there.

Chat on the staging copy's real data is covered by gate B (`docs/gate-b.md` in McpServer). Claude Code and Codex
each claimed a parent slot, sent a project-room message, read the inbox, met a lease held in the project and
reserved and released their own.

## Results

| Check | Result |
|---|---|
| s1 wake, Claude-shaped hook | **FAIL on the target**: p50 108 ms, p95 137 ms. The doorbell's own answer took p50 92 ms. |
| s1 wake, Codex-shaped hook | **FAIL on the target**: p50 120 ms, p95 221 ms. The doorbell's own answer took p50 81 ms. |
| s2 re-rings | PASS. First wake 103 ms; re-rings at 14.4, 29.4 and 44.4 s. |
| s3 leases | PASS. Reserve p50 20.7 ms; lease-guard `GET /leases` p50 51.0 ms. |
| s4 parent slot, Codex claim | PASS |
| s5 idle | PASS. 0 Kanboard requests in 600 s. |
| s6 60 s board outage, stopped and hung | PASS. Nothing lost or duplicated; the longest loop stall was 34 ms. |
| s7 sleep and kill | **FAIL after s1–s6 on the same stack.** PASS 2 of 2 when run alone. In the full run the doorbell did not hold the messages while the session slept, so s7a delivered only `LOST2`. |
| Hook contract | PASS (ALL PASS) |

## Still to do

- **The 100 ms wake target.** Carmelo's open ruling is whether to drop the per-wake orchestrator read, which would
  save about 50 ms. Until then the miss is reported, not tuned.
- **The s7 order-dependence.** Something left by s6's board outage changes s7's outcome; it reproduces only in
  sequence. Fix the scenario's isolation, or the doorbell state it exposes, before the switch.
- **Staging.** Add the `/realtime/v1` front to staging so the wake path can run on the copy's real data.
- **Panel shots.** Switch, Make orchestrator as admin and non-admin, leases, presence and team, tasks, skills
  autocomplete: shoot them on staging with `kanboard:e2e`. Staging needs a staging-only admin login, because the
  scrub replaces every password.
- **Sign-off.** Carmelo signs off on the panels in the #7472 comments. Gate C passes only with that.

## Re-run on the staging copy, 2026-12-03

`AGENTCHAT=<this checkout> bash scripts/staging-gate.sh --gate C` from McpServer `feat/mcp-switch` (ba46085, 3c2bd36),
with the scenarios at AgentChat `feat/mcp-switch` (11b456c, 1d00235). Staging restored the raw kb-suite SQLite copy
(`KB_STAGING_ENGINE=sqlite`) and served AgentChat 0.5.0 (c9a38c4), McpServer `feat/mcp-switch` (0.4.0) and Realtime
0.1.0. Panel shots and the sign-off were not part of this run.

### Where it ran

On the staging copy. `staging-up.sh` now starts an nginx front that holds the only published port. It sends
`/realtime/v1/` to the hub's stream socket and everything else to Kanboard, which now sits on the internal network
only. `scenarios.php attach` seeds throwaway users there through a fresh API token for the copy's first active
administrator, and starts the three doorbells against the front. s6 stops and pauses the staging app container.

| Check | Result |
|---|---|
| s1 wake, Claude-shaped hook | **FAIL on the target**: p50 133 ms, p95 144 ms. The doorbell's own answer took p50 105 ms. |
| s1 wake, Codex-shaped hook | **FAIL on the target**: p50 134 ms, p95 154 ms. The doorbell's own answer took p50 100 ms. |
| s2 re-rings | PASS. First wake 148 ms; re-rings at 14.2, 29.2 and 44.2 s. |
| s3 leases | PASS. Reserve p50 17.5 ms; lease-guard `GET /leases` p50 44.9 ms. |
| s4 parent slot, Codex claim | PASS |
| s5 idle | PASS. 0 Kanboard requests in 600 s. |
| s6 60 s board outage, stopped and hung | PASS. Nothing lost or duplicated; the longest loop stall was 30 ms. |
| s7 sleep and kill | PASS. s7a took the one-read-per-wake path: `LOST` reached the sleeping session and `LOST2` waited unread on the board. |
| Hook contract | PASS (21 checks) |

The first staging run also failed s5 (19 requests in 600 s) and the hook contract. The front reuses the Kanboard
image, whose healthcheck polled `/healthcheck.php` through it every 30 s; the front now runs with no healthcheck. The
hook contract looked for the access log in the scenario stack's work dir; it now reads `SCENARIO_LOGS`.

### The s7 failure

It was timing, not state left by s6. Runs of s6 then s7 at full timing, and of s1–s7 in order, passed. Under fsync
load on the host, s7 alone failed the same way as the gate run.

- s7a slept 60 s *after* both posts and a 5 s "inbox empty" check. When the second post rang after the doorbell
  had already answered the armed hook (one read per wake: likely on a slow host), that check waited its full 5 s.
  The hook's curl then stayed stopped past its `--max-time` of `CHAT_DOORBELL_WAIT` + 10 = 65 s. On SIGCONT curl
  timed out and the hook dropped the doorbell's buffered answer (`LOST`), then polled again and got only `LOST2`.
  `S7_SECONDS=70` reproduces this on an idle host every time.
- s7 also stopped the hook after a fixed 0.8 s. On a slow start that left the doorbell with no waiter, so it only
  peeked.

The scenario now stops the hook once the doorbell has read its request (from `/proc/net/tcp`). It counts the sleep
from the SIGSTOP, and accepts a second post left unread for the next wake. Under the same fsync load, s7 then passed
4 of 4.

### Found on the way (not fixed)

- **A session asleep longer than `CHAT_DOORBELL_WAIT` + 10 s loses the doorbell's answer.** The doorbell has already
  acknowledged the batch on the board. A person's ask comes back as an open task; an agent's message is found only
  by paging `chat_read room`. The hook could use no curl `--max-time` once the doorbell has answered, or the
  doorbell could hold an answer until its client reads it.
- **Ring mode may drop guard-filtered messages it acknowledged** (read in the code, not yet shown by a test). When a
  wake has a delivery, `checkForWake` replaces the
  acknowledged batch with the guard-filtered one. The messages filtered out are neither returned nor deferred
  (`Doorbell.php`, the `$waiter['ring']` branch).
- **SQLite lock errors on the scenario stack.** Under load, Kanboard core's `SessionHandler::write` raises "database
  is locked" at `session_write_close` (29 in one s1–s7 run). The response has already been sent, and the request
  times showed waits of up to 3.6 s.

### Still to do

- **The 100 ms wake target**: Carmelo's ruling on the per-wake orchestrator read.
- **Panel shots** on staging with `kanboard:e2e`, and **Carmelo's sign-off** in the #7472 comments.

## AgentChat 0.5.1 on a fresh staging copy, 2026-12-03

Carmelo's rulings on #7472:
- Cut the per-wake orchestrator read.
- Fix the lost answer before the switch.
- Shoot the panels on staging.
- Delete the raw copy, and take a fresh one for each re-run.

The run used a fresh scrubbed copy of kb-suite (integrity ok; 86 users, 34 projects, 1,178 tasks), which was deleted
after the run.

### What changed

- **One request per wake** (e3a982b). A hint now reads the inbox first. The doorbell checks the board's orchestrator
  selection only after the wake is answered. If the board moved both the selection and the parent slot, the old
  session's read finds nothing to acknowledge. The selection read then supersedes its hook, and the new session's arm
  delivers.
- **No lost answers** (55bed1b, ef2f532, 3859ed0). The doorbell keeps an acknowledged answer, waiting for the client to
  close the connection. It half-closes the connection, so clients that read until EOF still finish. If the client closes
  with the answer unread (a TCP reset), or the write times out, the doorbell gives the whole answer to the session's next
  acknowledging read. That covers a hook armed with `wait`, and a plain read.
  - At most 8 answers are held at once. When a ninth arrives, the oldest is returned to its session instead of
    dropped, so its client may see it twice.
  - Returned answers are kept whole. When they pass 32 sessions or 64 MiB, the doorbell drops the longest-idle other
    session's answers and logs it. Those messages stay readable through `chat_read room`.

### Results

| Check | Scenario stack | Staging, 55bed1b + fixes (mixed run) | Staging, release commit 508988c |
|---|---|---|---|
| s1 wake, Claude-shaped | **PASS** p50 96 ms (doorbell 59) | FAIL p50 107 ms (doorbell 71) | FAIL p50 111 ms (doorbell 81) |
| s1 wake, Codex-shaped | **PASS** p50 85 ms (doorbell 59) | FAIL p50 103 ms (doorbell 77) | FAIL p50 121 ms (doorbell 76) |
| s2–s6 | — | PASS (s5: 0 requests; s6 stall max 32 ms) | PASS (s5: 0 requests; s6 stall max 32 ms) |
| s7 | PASS at S7_SECONDS 60, 70 and 90 | PASS | PASS |
| Hook contract | — | PASS | PASS |

Before this change, staging measured 133 and 134 ms. The rest of the staging miss is `send_message` itself: 45–50 ms
on the staging copy behind the front, against 22–26 ms on the scenario stack. After the send returns, the wake takes
58–68 ms on both. The release-commit run was also slower because the host was loaded (load average 4.7).

At S7_SECONDS=70, s7a used to lose `LOST` on every run. It now delivers both messages at 70 s and 90 s, and s7b
redelivers to the next doorbell after the kill.

### Tests and review

- **Tests** on the release tree (508988c):
  - AgentChat unit suite: 440 tests OK.
  - Schema smoke: MariaDB and Postgres pass. The full AgentChat suite does not run on real databases yet.
  - Doorbell suite: passed 8 of 8 traced runs. One earlier untraced run failed once with an unexpected 409 that did
    not come back.
  - The new doorbell tests failed before each fix.
- **codex-security**: Sol 5.6 was requested with Daybreak Blue; the log confirms `gpt-5.6-sol`, and the request raised
  no access error.
  - 55bed1b: two highs and two mediums, all fixed in ef2f532.
  - ef2f532: blocked on one new high (a 200-item cap truncated batches), fixed in 3859ed0.
  - 508988c: **pass with follow-ups**:
    - The 64 MiB budget does not bound one session's own merged answers.
    - Waiter generations within a session can mix (pre-existing).
    - Telling a read answer from an unread one relies on a reset versus a clean close.

### Panels

Shot on the staging copy as the staging-only admin and as a non-admin project manager (`Test/e2e/gate-c-panels.mjs`).
The shots and captions are in the session notes (`mcp-gate-c-panels.md`), outside the repo. Two things seen in them:
- Dark mode leaves the room page light, and message text is unreadable on it.
- Tasks shows no re-ring time.

### Still to do

- **Carmelo's sign-off** on the panels, in the #7472 comments.
- **The staging wake target**: decide whether a 3–21 ms miss caused by `send_message`'s cost on staging is acceptable,
  or set a target for after the send returns.

## Release commit 267104c, 2026-12-03

### Staging wake target accepted

Carmelo accepted the staging wake time "for now" on 2026-12-03, with laptop tests later. The numbers:
- Scenario stack: s1 passes at p50 96 ms (Claude-shaped hook) and 85 ms (Codex-shaped hook).
- Staging copy: s1 misses at 111 and 121 ms on 508988c, and 115 and 119 ms on 267104c. The cause is `send_message`'s
  cost on staging (p50 48–50 ms). After the send returns, the wake takes 63 and 72 ms; the doorbell's bare long-poll
  answers in 78 and 84 ms.

### Gate C on a fresh staging copy

Copy of kb-suite taken, checked (`integrity_check` ok), scrubbed by `staging-up.sh`, then removed with `-shm`/`-wal`
after `staging-down.sh`.

| Check | Result |
|---|---|
| s1 wake | miss, accepted (above) |
| s2, s3, s4, s5, s7 | pass |
| s6 stopped (60 s) | pass: every post landed once, each woke once |
| s6 hung (30 s) | the check fails, but the doorbell lost and repeated nothing. `postRetry` resends every 5 s with no idempotency key, so all three attempts queued while the board was paused and Kanboard stored M2 and M3 three times each (counted on the copy: 3 rows each in the hung project, 1 each in the stopped one). The hook woke once per stored message. The check counts wakes per body, not per stored message. |
| hook contract | pass |

### Security gate

- codex-security, nine rounds in all; the last four:
  - 91ffd61: the deferred list's 200-item cap and concurrent acknowledging reads. Fixed in 5bbaabb.
  - 5bbaabb: an acknowledging response aborted over the budget, and held answers left out of the budget. Fixed in
    9913e72 and 267104c.
  - 267104c: one item remains. Like the board-bounded size of acknowledging reads, it is rated Low with evidence and
    recorded as a residual. Carmelo chose receiving acknowledging reads whole over losing them on 2026-12-03.
- Built-in security review: no findings.
- Pentest: 30 of 30 cases pass on 267104c. An adversarial pass found nothing that worked. The document is in the
  session notes, outside the repo.
- On the release tree: unit suite 440 tests OK; schema smoke passes on MariaDB and Postgres; doorbell suite clean
  in 3 of 3 runs.

### Follow-ups

- s6 should count wakes per stored message, or `postRetry` should send an idempotency key.
- `send_message` has no idempotency key, so an agent that retries a timed-out send posts twice.
- A board-side `read_inbox` limit, or acknowledgement by ID, so the doorbell can bound an acknowledging read without
  losing it.
