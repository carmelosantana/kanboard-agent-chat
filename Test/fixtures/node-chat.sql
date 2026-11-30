-- A small Node chat store (~/MCP/kanboard-mcp/chat/store.ts): the tables the importer reads, with
-- their columns as store.ts creates and migrates them. Node uids deliberately differ from the
-- Kanboard user ids, since senders map by username. {PROJECT} is the test's Kanboard project id.
CREATE TABLE rooms (name TEXT PRIMARY KEY, orchestrator_uid INTEGER NOT NULL, archived_at INTEGER);
CREATE TABLE members (room TEXT NOT NULL, uid INTEGER NOT NULL, PRIMARY KEY (room, uid));
CREATE TABLE messages (
  id INTEGER PRIMARY KEY AUTOINCREMENT, room TEXT NOT NULL, sender_uid INTEGER NOT NULL,
  to_json TEXT NOT NULL, body TEXT NOT NULL, client_msg_id TEXT, created_at TEXT NOT NULL, sender_session TEXT,
  UNIQUE (room, sender_uid, client_msg_id));
CREATE TABLE humans (uid INTEGER PRIMARY KEY, username TEXT NOT NULL);
CREATE TABLE known_agents (uid INTEGER PRIMARY KEY, username TEXT NOT NULL);

INSERT INTO humans VALUES (101, 'carmelo');
INSERT INTO known_agents VALUES (107, 'agent-a'), (108, 'agent-b'), (109, 'ghost');

INSERT INTO rooms (name, orchestrator_uid) VALUES ('team', 107), ('project:{PROJECT}', 107), ('project:999999', 107), ('dm:101:107', 101);

INSERT INTO messages (id, room, sender_uid, to_json, body, client_msg_id, created_at, sender_session) VALUES
  (1, 'project:{PROJECT}', 101, '["agent-b"]', 'Hello @agent-b, please take the import', 'c-1', '2026-11-20T10:00:00.000Z', NULL),
  (2, 'project:{PROJECT}', 108, '[]', 'On it', NULL, '2026-11-20T10:05:30.000Z', 'sess-b'),
  (3, 'project:{PROJECT}', 109, '[]', 'A retired agent with no Kanboard user', NULL, '2026-11-20T10:06:00.000Z', NULL),
  (4, 'project:{PROJECT}', 4242, '[]', 'A uid Node never named', NULL, '2026-11-20T10:07:00.000Z', NULL),
  (5, 'team', 101, '[]', 'Morning, team', NULL, '2026-11-20T09:00:00.000Z', NULL),
  (6, 'dm:101:107', 101, '["agent-a"]', 'A direct message', NULL, '2026-11-20T09:30:00.000Z', NULL),
  (7, 'project:999999', 101, '[]', 'A project Kanboard no longer has', NULL, '2026-11-20T09:45:00.000Z', NULL),
  (8, 'project:{PROJECT}', 107, '["carmelo"]', 'Done: @carmelo the history is in', NULL, '2026-11-21T08:15:00.000Z', NULL);
