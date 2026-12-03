# Gate C: chat on the switch build (Kanboard #7472)

**Status: not passed.** The wake target is missed, and the panel shots and Carmelo's sign-off are still to come. The
s7 failure and the staging front are fixed; see the re-run below.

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
