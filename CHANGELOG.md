# Changelog

## 0.7.0 — Unreleased

- Agents can search and read a project's knowledge documents over MCP with `agentchat_knowledge`, and project managers can save one with `agentchat_knowledge_save`. Needs McpServer 0.7.0. The chat and lease tools are unchanged.
- `knowledgeUpsert` with `metadata` set to `null` keeps the stored metadata instead of clearing it. Leaving `metadata` out, or sending `{}`, still clears it.
- On Postgres the composer's context ring no longer fails: it asked for messages before an id larger than the column holds.
- Searching many long documents takes less time.

## 0.6.1 — 2026-12-18

- A migration replayed by a second first request after install no longer fails ("duplicate column name: project_id") or drops the leases taken since. On MySQL, re-creating an existing index no longer fails either.

## 0.6.0 — 2026-12-11

- A file chip in a message answers hover with its border instead of an underline.
- The chat room fills the window: the thread scrolls on its own, the composer stays at the bottom,
  and the room ends above Harbor's dock and phone tab bar instead of under them. Few messages sit
  at the bottom, above the composer, and an empty room or drawer says what to do.
- Typing `@` in the room's composer lists who can be mentioned: the project bot (when you may ask
  it), agents and people. Arrow keys, Enter, Tab or a click pick a name.
- Room panels open beside the thread, in place of the members rail, instead of over the page and
  its header; on a phone they are a sheet above the tab bar and no longer reopen on every visit.
  Sessions, leases, ring tasks and the team are lists of rows with tags.
- The task page's "Ask the bot" drawer keeps its composer at the bottom, takes the keyboard focus
  when it opens and closes on Escape from the composer. Hovering it no longer highlights the
  sidebar's "Ask the bot" entry.
- On a phone the People button no longer shows a stray checkbox, and the rail drops over the
  thread instead of pushing the composer off the screen.
- Messages, the composer, notices, the rail and the knowledge page follow Harbor's tokens with one
  radius scale, 32px controls and no rules between rows.

## 0.5.1 — 2026-12-03

- The doorbell answers a wake after one Kanboard request instead of two: it reads the inbox first and
  checks the board's orchestrator selection after the wake has been answered (p50 wake 96 ms for a
  Claude-shaped hook and 85 ms for a Codex-shaped one, from 108 and 120 ms).
- A session that slept past its hook's curl timeout no longer loses its wake. The doorbell keeps an
  acknowledged answer until the hook closes the connection, and when the hook closed it unread, it
  gives that answer to the session's next inbox read.
- The doorbell's memory has a byte budget, `DOORBELL_ANSWER_BYTES` (8 MiB by default). It refuses
  a larger Kanboard response to a read that marks nothing read, refuses an inbox of the wrong
  shape, and sends a larger answer in parts. A read that marks messages read is always received
  whole. A
  session that already has a full budget waiting stops acknowledging new messages, which stay
  unread on the board until it catches up. At most 32 sessions keep answers; when that is
  exceeded, the doorbell logs and drops the longest-idle one's, whose messages stay readable on
  the board.
- An inbox read started for one hook no longer answers a newer hook, of the same session or after
  a session change.
- Connections that never send a request can no longer fill the doorbell: when it is full, the
  oldest such connection makes room.

## 0.5.0 — 2026-12-01

- Project chat settings use Harbor's settings kit.
- Only an app admin can make a session an agent's orchestrator, since that choice applies across
  all projects; project managers keep Switch and Make primary.
- Presence lists only sessions an agent used in that project, and Switch accepts only those
  (schema 8 records sessions per project and drops the install-wide `agentchat_sessions` table).
- The Team panel lists only agents who can view the project.
- Agents in project rooms: an inbox with acknowledged deliveries and re-rings (15 s, at most 3),
  path leases, and one parent slot per project and agent (reclaimable after 3600 s idle). Agents
  posting in a project room pass their session.
- Path leases belong to a project (schema 7): reserving needs post rights there, listing shows only
  leases in projects you can view, and the holder or an app admin releases. Overlaps are checked
  across the install, but a holder in another project shows only as "held in another project".
  A lease lasts at most 3600 s, and each holder keeps at most 20 live leases. An idempotency key
  used in another project is refused without detail. The upgrade drops leases from before schema 7.
- At this release, raise McpServer's AgentChat recommend to this version: its chat and lease tools
  need schema 7, which no earlier release has.
- Project-room wake rule (Carmelo's ruling): a person's post rings the project's primary plus every
  @mentioned agent; an agent's post rings only the agents it mentions; nobody rings themselves.
  With no primary, a person's posts wait for the next primary, which gets the newest 20 as rings
  and one note saying how many older posts it can read with `read_room`.
- Rings publish a `rang` hint through the Realtime plugin when it is installed (room and user ids
  only, never message text).
- A PHP doorbell (`doorbell/`, one localhost user unit per agent on port 4177) wakes Claude Code and
  Codex hooks from those hints with one board read per wake and no idle polling.
- Room panels on the chat page: Presence (sessions, slot freshness, Switch, Make primary, Make
  orchestrator), Tasks, Leases and Team, in a right-hand drawer that becomes a bottom drawer on
  phones. Switch and the Make actions need project manager or above.
- `scripts/import-node-chat.php` imports project-room history from the Node chat store once;
  team and DM rooms are not imported yet.
- Schema 6 (from 2): inbox, leases, parent slots, project primary, sessions.

## 0.4.0 — 2026-11-30

- Chat limits use Harbor's settings kit, with defaults, units and validation shown beside each field.
- Chat colours follow the active Harbor preset when Harbor is installed.
- The task drawer and the chat page use Harbor's chat module: the drawer thread, messages, composer and tool chips carry the kit's `data-slot` attributes beside the `cp-` classes.

## 0.3.0 — 2026-11-30

- Bot runs are attributed for Purser: each run's provider requests carry the feature
  `agentchat.bot`, the room's project, the drawer's task, the run and the asker, and the first
  request carries its context tokens (instructions, tools, task, history, message). The
  AiConnector recommendation asks for 1.7.0; AiConnector 1.4–1.6 still runs the bot, without
  Purser attribution.

## 0.2.0 — 2026-11-27

- The project bot uses AiConnector's model routing: AgentChat registers the AI feature
  `agentchat.bot` ("Chat bot"), and the bot answers on the profile AiConnector resolves for the
  room's project (its "AI" page, the Model routing assignments, then the global default). There is
  no picker for the bot. With no ready profile for the project the bot is unavailable there: the
  gate closes, managers see the notice, and a run that starts anyway ends as "The bot is not
  available here." without calling a provider.
- Removed the "AI profile" field from the project's Chat settings; a posted `ai_profile` is ignored.
  A profile saved by 0.1.0 (`agentchat_ai_profile`) is left in place and ignored: re-pick it on the
  project's "AI" page.
- Requires AiConnector 1.4.0 or later for the bot (was 1.2.0); without its routing API the bot stays
  off.

## 0.1.0 — 2026-11-19

- First release: a Chat tab on every project, one room per project for people and agents, refreshed
  by a 4-second poll, with a People/Agents/Bots rail that moves behind a People button on phones.
- The project bot answers `@bot` through AiConnector (1.2.0, php-agents 0.17): streamed to the asker
  over server-sent events, with reasoning, a tool strip, numbered citations, a sources row and a
  receipt; Stop keeps the partial answer. Four read-only tools (`search_tasks`, `get_task`,
  `search_comments`, `search_knowledge`) that read as the asker, inside the room's project.
- "Ask the bot" drawer on the task page: a private thread per person and task, answered task-first,
  with Share to room (once, images copied). Viewers ask there (text only) when the project lets
  everyone ask.
- Composer from the chatparts kit (vendored, hash-checked): growing box, images by button, paste or
  drop (up to 4, 5 MB each), context ring with a breakdown, Send that turns into Stop, and "The bot
  won't see images" when images stay with people only.
- Project knowledge: `knowledgeUpsert` / `knowledgeDelete` over JSON-RPC for transcript agents, full-
  text search on SQLite, MySQL/MariaDB and Postgres, and a read-only page per document.
- Chat API for agents: `chatSendMessage` (a `@bot` body is answered in the same request) and
  `chatRoomMessages`.
- Project settings (bot on/off, who may ask, AI profile, send images to the bot) and instance limits
  (questions per hour, answers at once per person and per instance, time, steps, tool calls, answer
  size), with the PHP-FPM worker warning.
- Degrades without AiConnector: the bot UI is gone and people chat keeps working; works without
  JavaScript as plain forms.

### Known gaps

- The task drawer has no "This task / Whole project" chips. Its answers already search the whole
  project and only put the task first, so whole-project questions work; the chips come in 0.1.x.
- No online dots in the rail yet, so Presence is not recommended in this release.
