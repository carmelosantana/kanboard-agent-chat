# Chat wakes: end-to-end scenarios

Plan Task 7 (Kanboard MCP chat). `doorbell/tests/scenarios.php` ports the bake-off's `scripts/scenarios.php`
and `failure.php` to the push path: Kanboard → `agentchat.rang` → Realtime → joist-events → the PHP doorbell's
outbound SSE → the unchanged `chat-doorbell-hook.sh`. Everything below was measured on one machine, with the board
on localhost, on 2026-11-29.

## The stack

`php doorbell/tests/scenarios.php up` builds and seeds it; `down` removes it. All three containers set a network
mode, so compose creates no network.

| Piece | What runs |
|---|---|
| Kanboard | `kanboard/kanboard:v1.2.49`, SQLite, with AgentChat, McpServer, Realtime and Agents mounted read-only from `.worktrees/chat-root`; published on `127.0.0.1:<port+10000>` |
| Hub | joist-events built offline from `floorboard-proto-events/joist` (read-only), run as the image's nginx user on unix sockets in the work dir; `agentchat_hub_url = unix:///run/joist/control.sock` |
| Proxy | nginx on `127.0.0.1:8196` (host network): `/realtime/v1/*` goes to the hub's stream socket and the rest to Kanboard. It logs every request, so Kanboard requests are counted from its log |
| Users | a person and three agents from the Agents roster (`a` and `b` claude, `c` codex), each with a personal token in a 0600 file |
| Doorbells | one per agent on `127.0.0.11–13:4177`. Each scenario restarts them with an empty state dir, so wake guards and orchestrators don't leak between scenarios |
| Hooks | `~/MCP/kanboard-mcp/chat/hooks` unchanged, with credentials in their environment |

Each scenario uses its own project, so slots and the primary start fresh. Agent `a` claims first and is the primary.

## Results

| # | Scenario | Target | Result |
|---|---|---|---|
| 1 | Post → armed hook exits 2, Claude-shaped session (b) | p50 ≤ 100 ms | **Miss.** n=20: p50 244 ms, p95 297 ms, max 322 ms (215 ms after the send returned) |
|   | Same, Codex-shaped session (c) | p50 ≤ 100 ms | **Miss.** n=20: p50 249 ms, p95 292 ms, max 293 ms |
|   | The doorbell alone: a bare long-poll answered | | b: p50 155 ms, p95 268 ms; c: p50 166 ms, p95 196 ms (from the start of the post; the send itself is p50 29 ms) |
| 2 | A person's ask: delivered and acked once, re-ring at 15 s, at most 3, then unanswered; a reply closes it | | PASS. First wake 230 ms; re-rings at 15.6, 30.9 and 46.2 s; none was delivered twice; no fourth; then unanswered and out of the open list |
| 3 | `reserve_paths` conflict names the holder; other repo free; non-holder can't release; release, then granted | | PASS. `reserve_paths` p50 40 ms, p95 53 ms; doorbell `GET /leases` p50 111 ms, p95 134 ms |
| 4 | Parent slot: second session refused `slot held`; its doorbell hook gets 409 at once; only the parent wakes; a non-parent post is refused; Codex claims through `CODEX_THREAD_ID` and gets chat on its next turn | | PASS on every check |
| 5 | 3 agents × 2 sessions armed, 10 idle minutes | 0 Kanboard polls/min | **Miss.** 30 requests in 600 s = 3.0/min (1.0 per agent), all `POST /mcp` `read_inbox` arm reads, about 1 per 55 s per armed agent. Doorbells used 0.27% of a core each, about 27 MB RSS |
| 6 | Board stopped 60 s (proxy answers 502 at once). M1 just before, M2 (agent) and M3 (person) during, retried every 5 s like a tool error | nothing lost | PASS. M1 woke at once. M2 and M3 needed 13 attempts and landed 60 s later; both woke 0.9 s after they landed. Each once, none unread |
|   | Board hung 30 s (`docker pause`: connections open and hang) | nothing lost | PASS. M2 and M3 needed 3 attempts; both woke 0.2 s after they landed. Each once |
| 7a | SIGSTOP of the hook and its curl after the doorbell acked, SIGCONT 60 s later | | Both delivered by the resumed hook, 60.3 s after the post (nothing lost) |
| 7b | Same, but the hook dies instead | recovered by paging | PASS. The wake is lost. The next prompt's inbox hook shows the person's ask as an open task but not the worker's message. `chat_read room` paging (limit 3) found both in 3 pages |

### Where the wake time goes

The hint is not the cost: a stream subscriber gets the `rang` event about 1 ms after `send_message` returns. The
doorbell then makes two `/mcp` calls, a `read_inbox` peek and a `read_inbox` ack, at about 45–60 ms each on this
stack. Every `/mcp` call costs that much, read-only `chat_read leases` included, so that is Kanboard's bootstrap per
request. Two of them are the bare long-poll's ~100 ms after the send. The hook adds the rest: its curl returns, then
bash and jq format the wake (about 60 ms in an xtrace). The doorbell's loop adds up to 25 ms per step on local
sockets, because it waits on curl's SSE socket and on the local sockets in turn. That is also why `GET /leases`
through the doorbell (the lease guard, on every commit) costs about 115 ms against 45 ms for the same tool called
directly.

Ways to the 100 ms target, none of them done here:
- One read per wake, not a peek and then an ack (saves ~50 ms). The peek exists so that a wake the guard suppresses
  doesn't ack chatter.
- A cheaper Kanboard request: FrankenPHP worker mode, or a smaller bootstrap for `/mcp`.
- Fewer bash and jq steps in the hook (the hooks are frozen while Node is live).

## Task 6 carry-overs

**Loop stall on a slow or down board.** Each hook arm makes a synchronous `read_inbox` with a 5 s timeout.

| Board | Doorbell with the armed hook | Doorbell with no waiter |
|---|---|---|
| Stopped (502 at once from the proxy) | max 92 ms; no stall (512 probes) | max 91 ms |
| Hung (TCP accepted, no answer) | **max 5,078 ms; 10.1 s of the 30 s spent in answers over 200 ms** | max 79 ms (the loop only calls the board when a waiter or a hint needs it) |

A probe timed `/healthz` on the doorbell every 50 ms. The SSE connection is served by the same loop, so it
stalls exactly as long: curl's multi handle isn't driven while the synchronous call runs, and hub bytes wait in
the kernel. Against a hung board, each arm blocks the loop for the full 5 s, then the hook sleeps 5 s and arms
again. So the loop is blocked for about half the outage, and every other local request (claims, `/leases`, the
inbox hook) waits up to 5 s. A stopped board, or one behind a proxy that fails fast, costs nothing. Nothing was
lost in either case. A fix would make `wake()`'s reads non-blocking (curl_multi, like the stream), or back off
the arm-time read after a failure.

**Session-less `/inbox?wait`.** Since `008ded6`, a wait request without a session ID returns HTTP 400 while a
fresh parent exists, leaving the parent's hook armed. The Task 7 rerun reported `superseded: no`.
In the original run, the session-less request superseded the armed hook, which received HTTP 409 and exited 0.

**Current wake requests.** The doorbell makes one inbox read per wake from an SSE hint, then one orchestrator
read after the wake has been answered (Carmelo's gate C ruling, Kanboard #7472). The wake no longer waits on the
selection. When the board moves the selection and the parent slot, the old session's read finds nothing to
acknowledge; the selection read then supersedes its hook, and the new session's arm read delivers.

## Other findings

- **Idle polls come from re-arms.** The hook's long-poll ends after `CHAT_DOORBELL_WAIT` (55 s) and re-arms, and
  every arm makes one `read_inbox`. That is 1.0 request/min per armed agent, against the bake-off's 30 per armed
  session at a 2 s poll. The SSE stream itself costs nothing (25 s hub pings; tickets only on reconnect). The
  arm-time read is deliberate (Task 6, "arm delivers a pending ring even with a slow board and no hint"): it is how
  the doorbell sees re-rings of tasks that it never read itself, since re-rings are computed on read and publish no
  hint. Two ways to reach 0: publish a `rang` hint when a re-ring falls due, or skip the arm read when nothing has
  changed since the last read for the same session.
- **Only one non-orchestrator session per agent stays armed.** In scenario 5 the second session of each agent got
  409 at once and exited 0, as the hook contract says. So 6 armed sessions means 3 waiters.
- **One orchestrator per agent across projects.** The doorbell refreshes the board's selection on startup,
  stream connection, after each wake hint's inbox read, and in the 30-minute safety read. A changed selection supersedes the old
  session's armed hook with 409. A project-slot claim applies to that project, so a session with a slot can
  still get 409 from the inbox when another session is the orchestrator. The doorbell uses its cached
  selection if a lookup fails. A board-selected session stays fresh for 3600 seconds after the doorbell
  last sees it, with an initial window when the doorbell first learns the session or restarts with it
  cached. Once that window expires, another session can claim or arm as the local orchestrator. The
  local replacement stays active while fresh and retains precedence across restarts. The operator panel
  can select a different session at any time.
- **Skills autocomplete.** When a hook supplies its config directory, the doorbell scans its local skills
  and plugin cache in a background process. It sends the skill names for that agent to Kanboard when the
  list changes. With Bash and `/proc/self/fd` available, the launcher closes inherited sockets before
  running the scan. On other hosts those descriptors may stay open until the worker exits or the
  doorbell kills it at the two-second deadline.
- **A wake survives a short sleep.** The doorbell's answer sits in the socket buffer, so a stopped hook still wakes
  after SIGCONT. It is lost only if the hook dies, or if the sleep outlasts the hook's curl `--max-time` (wait + 10 s).
  The recovery is then the same as in the bake-off: the person's ask comes back as an open task (and re-rings), and
  everything else is in `chat_read room` with `before` paging.

## Real sessions

`php doorbell/tests/scenarios.php real` runs one throwaway `claude -p` and one throwaway `codex exec`, wired to
this stack's doorbells only.
- **Claude:** `--restricted --strict-mcp-config --settings <only the doorbell Stop hook>`, so the user's settings,
  plugins and live chat hooks don't load.
- **Codex:** a private `CODEX_HOME` whose `config.toml` has only a SessionStart claim hook and the
  UserPromptSubmit inbox hook. `auth.json` is linked there, not copied, and removed afterwards.
  `--dangerously-bypass-hook-trust` applies to that invocation only. `--model` is never passed.

| Session | Result |
|---|---|
| Codex (`codex exec`) | PASS. The SessionStart hook claimed the slot with the thread's `session_id`. The UserPromptSubmit inbox hook injected the message 3.5 s after the post (Codex start-up included), and the answer contained the requested word |
| Claude Code (`claude -p`) | **Skipped.** `claude -p` returned "Failed to authenticate: OAuth session expired and could not be refreshed" before its first turn. The login on this machine is managed by the desktop host and does not carry over to a standalone CLI. Scenario 1 drives the same `chat-doorbell-hook.sh` through the harness with Claude-shaped stdin instead |

Codex has no idle wake: its hooks run at turn boundaries (decision 6641). So its "wake" is the next turn's
`UserPromptSubmit` inbox hook. Scenario 1's Codex numbers are the doorbell path for a Codex identity and
Codex-shaped hook stdin.

## Hook contract

Run these commands in order with the same `SCENARIO_WORK` and `SCENARIO_PORT` settings. Run the last command even if the contract fails.

```bash
php doorbell/tests/scenarios.php up
php doorbell/tests/hooks_contract.php
php doorbell/tests/scenarios.php down
```

The contract runs the unchanged inbox, stop, doorbell, claim, and lease-guard hooks against the PHP doorbell on
`127.0.0.1:4177`. It checks exit codes and output against the Node contract, including that a superseded long poll
gets HTTP 409 and the hook exits quietly.

## Inbox recovery and deferred deliveries

Parent slot claims and switches, and changes to the saved orchestrator, publish a `rang` hint for the
affected agent. The hint carries the agent ID and project room. When a hook arms and its last successful
inbox read is at least 30 minutes old, the doorbell reads once to recover work after a missed hint and
refresh session presence on Kanboard.

Kanboard acknowledges the whole batch in a wake read. If the wake filter holds a batch, the doorbell
keeps its acknowledged deliveries in memory for the next explicit inbox read. Each session retains
the newest 200 messages and 200 reminders. The doorbell drops the oldest entries on overflow and logs
the counts. A restart loses those deferred deliveries from the inbox. The original messages remain
available in room history.

### Queue omission notice

When an agent becomes the project primary, only the newest 20 queued posts from people ring. Kanboard
stores the count of omitted posts on the project's primary row and returns it as `notice` on the next
acknowledging `read_inbox` call. Peeks repeat the notice until it is acknowledged. The doorbell passes
the notice to the hook once.

## Run it again

```bash
SCENARIO_WORK=/some/scratch php doorbell/tests/scenarios.php          # up, s1–s7, down (~25 min; s5 is 10 of them)
php doorbell/tests/scenarios.php up && php doorbell/tests/scenarios.php s6 && php doorbell/tests/scenarios.php down
```

`SCENARIO_PORT` (8196) must be free, and so must the port 10000 above it and `127.0.0.11–13:4177`.

The script checks the plan's targets, so today it ends with `3 FAILED`: the two wake p50s and the idle polls.
Every correctness check passes.
