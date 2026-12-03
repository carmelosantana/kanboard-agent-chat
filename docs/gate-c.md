# Gate C: chat on the switch build (Kanboard #7472)

**Status: not passed.** The wake target is missed, s7 is order-dependent, and the panel shots and Carmelo's sign-off
are still to come.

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
