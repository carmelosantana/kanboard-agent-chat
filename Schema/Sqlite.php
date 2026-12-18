<?php
namespace Kanboard\Plugin\AgentChat\Schema;

const VERSION = 8;

// UNIQUE keys are named indexes, never inline constraints: SQLite cannot drop an inline UNIQUE
// without rebuilding the table, and rebuilding a parent table inside Kanboard's migration
// transaction cascades (foreign_keys=OFF is ignored there) and would delete its children.
function version_1($pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_rooms (
        id INTEGER PRIMARY KEY,
        kind VARCHAR(16) NOT NULL DEFAULT \'project\',
        project_id INTEGER NULL,
        name VARCHAR(255) NOT NULL DEFAULT \'\',
        created_at INTEGER NOT NULL DEFAULT 0,
        FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS agentchat_rooms_project_uidx ON agentchat_rooms(kind, project_id) WHERE kind = \'project\'');

    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_messages (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        room_id INTEGER NOT NULL,
        sender_kind VARCHAR(16) NOT NULL,
        sender_id INTEGER NULL,
        visibility VARCHAR(16) NOT NULL DEFAULT \'room\',
        private_to INTEGER NULL,
        status VARCHAR(16) NOT NULL DEFAULT \'done\',
        parts TEXT NOT NULL,
        body_text TEXT NOT NULL,
        metadata TEXT NULL,
        client_msg_id VARCHAR(64) NULL,
        reply_to INTEGER NULL,
        task_id INTEGER NULL,
        created_at INTEGER NOT NULL DEFAULT 0,
        updated_at INTEGER NOT NULL DEFAULT 0,
        FOREIGN KEY(room_id) REFERENCES agentchat_rooms(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS agentchat_messages_client_msg_uidx ON agentchat_messages(room_id, sender_kind, sender_id, client_msg_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS agentchat_messages_room_id_idx ON agentchat_messages(room_id, id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS agentchat_messages_private_task_idx ON agentchat_messages(private_to, task_id)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_runs (
        id INTEGER PRIMARY KEY,
        message_id INTEGER NOT NULL,
        room_id INTEGER NOT NULL,
        asked_by INTEGER NOT NULL,
        stream_token_hash VARCHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT \'pending\',
        stop_requested INTEGER NOT NULL DEFAULT 0,
        started_at INTEGER NULL,
        finished_at INTEGER NULL,
        "usage" TEXT NULL,
        FOREIGN KEY(message_id) REFERENCES agentchat_messages(id) ON DELETE CASCADE,
        FOREIGN KEY(room_id) REFERENCES agentchat_rooms(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS agentchat_runs_stream_token_uidx ON agentchat_runs(stream_token_hash)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_files (
        id INTEGER PRIMARY KEY,
        message_id INTEGER NULL,
        room_id INTEGER NOT NULL,
        uploaded_by INTEGER NOT NULL,
        name VARCHAR(255) NOT NULL,
        mime VARCHAR(100) NOT NULL,
        size INTEGER NOT NULL DEFAULT 0,
        storage_key VARCHAR(255) NOT NULL,
        thumb_key VARCHAR(255) NULL,
        created_at INTEGER NOT NULL DEFAULT 0,
        FOREIGN KEY(message_id) REFERENCES agentchat_messages(id) ON DELETE CASCADE,
        FOREIGN KEY(room_id) REFERENCES agentchat_rooms(id) ON DELETE CASCADE
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_knowledge (
        id INTEGER PRIMARY KEY,
        project_id INTEGER NOT NULL,
        source VARCHAR(64) NOT NULL,
        external_id VARCHAR(191) NOT NULL,
        title VARCHAR(255) NOT NULL DEFAULT \'\',
        body TEXT NOT NULL,
        url TEXT NULL,
        author VARCHAR(255) NULL,
        occurred_at INTEGER NULL,
        metadata TEXT NULL,
        created_at INTEGER NOT NULL DEFAULT 0,
        updated_at INTEGER NOT NULL DEFAULT 0,
        FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS agentchat_knowledge_source_uidx ON agentchat_knowledge(project_id, source, external_id)');

    // FTS5 external-content index over title and body, kept in step by triggers.
    $pdo->exec('CREATE VIRTUAL TABLE IF NOT EXISTS agentchat_knowledge_fts USING fts5(
        title, body, content=\'agentchat_knowledge\', content_rowid=\'id\'
    )');
    $pdo->exec('CREATE TRIGGER IF NOT EXISTS agentchat_knowledge_ai AFTER INSERT ON agentchat_knowledge BEGIN
        INSERT INTO agentchat_knowledge_fts(rowid, title, body) VALUES (new.id, new.title, new.body);
    END');
    $pdo->exec('CREATE TRIGGER IF NOT EXISTS agentchat_knowledge_ad AFTER DELETE ON agentchat_knowledge BEGIN
        INSERT INTO agentchat_knowledge_fts(agentchat_knowledge_fts, rowid, title, body) VALUES (\'delete\', old.id, old.title, old.body);
    END');
    $pdo->exec('CREATE TRIGGER IF NOT EXISTS agentchat_knowledge_au AFTER UPDATE ON agentchat_knowledge BEGIN
        INSERT INTO agentchat_knowledge_fts(agentchat_knowledge_fts, rowid, title, body) VALUES (\'delete\', old.id, old.title, old.body);
        INSERT INTO agentchat_knowledge_fts(rowid, title, body) VALUES (new.id, new.title, new.body);
    END');
}

// The run lifecycle's queries: the reaper and the instance limit (status, started_at), the
// per-user hourly and concurrency limits (asked_by, started_at). They run on every poll.
function version_2($pdo)
{
    $pdo->exec('CREATE INDEX IF NOT EXISTS agentchat_runs_status_idx ON agentchat_runs(status, started_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS agentchat_runs_asker_idx ON agentchat_runs(asked_by, started_at)');
}

// A delivery owns its acknowledgment and, for a lead mention, its reply task.
function version_3($pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_inbox (
        user_id INTEGER NOT NULL,
        message_id INTEGER NOT NULL,
        ring INTEGER NOT NULL DEFAULT 0,
        acked INTEGER NOT NULL DEFAULT 0,
        task_state VARCHAR(16) NULL,
        rerings INTEGER NOT NULL DEFAULT 0,
        next_ring_at INTEGER NULL,
        PRIMARY KEY(user_id, message_id),
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY(message_id) REFERENCES agentchat_messages(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS agentchat_inbox_message_idx ON agentchat_inbox(message_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS agentchat_inbox_pending_idx ON agentchat_inbox(user_id, acked, message_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS agentchat_inbox_task_idx ON agentchat_inbox(user_id, task_state, message_id)');
}

function version_4($pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_leases (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        repo TEXT NOT NULL,
        paths TEXT NOT NULL,
        reason TEXT NOT NULL,
        idem_key VARCHAR(200) NULL,
        created_at INTEGER NOT NULL,
        expires_at INTEGER NOT NULL,
        released_at INTEGER NULL,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS agentchat_leases_live_idx ON agentchat_leases(released_at, expires_at)');

    // One row serializes the overlap check and insert, including the first lease.
    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_lease_lock (id INTEGER PRIMARY KEY)');
    $pdo->exec('INSERT OR IGNORE INTO agentchat_lease_lock (id) VALUES (1)');
}

function version_5($pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_parent_slots (
        project_id INTEGER NOT NULL,
        user_id INTEGER NOT NULL,
        session_id TEXT NOT NULL,
        last_seen BIGINT NOT NULL,
        PRIMARY KEY(project_id, user_id),
        FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS agentchat_parent_session_idx ON agentchat_parent_slots(user_id, session_id)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_project_primary (
        project_id INTEGER PRIMARY KEY,
        user_id INTEGER NOT NULL,
        omitted_notice INTEGER NOT NULL DEFAULT 0,
        FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )');
}

function version_6($pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_sessions (
        user_id INTEGER NOT NULL,
        session_id TEXT NOT NULL,
        last_seen BIGINT NOT NULL,
        PRIMARY KEY(user_id, session_id),
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_agent_preferences (
        user_id INTEGER PRIMARY KEY,
        orchestrator_session TEXT NULL,
        skills TEXT NULL,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )');
}

function version_7($pdo)
{
    // Leases belong to a project. Rows from before v7 have none and last an hour at most, so they go.
    // SQLite cannot add a NOT NULL REFERENCES column to an existing table; LeaseModel always sets it.
    // Two first requests can both run this (the schema runner takes no lock): a replay finds the column and
    // keeps the leases taken since.
    if (!has_column($pdo, 'agentchat_leases', 'project_id')) {
        $pdo->exec('DELETE FROM agentchat_leases');
        $pdo->exec('ALTER TABLE agentchat_leases ADD COLUMN project_id INTEGER NULL REFERENCES projects(id) ON DELETE CASCADE');
    }
    $pdo->exec('CREATE INDEX IF NOT EXISTS agentchat_leases_holder_idx ON agentchat_leases(user_id, released_at, expires_at)');
}

function version_8($pdo)
{
    // A session is shown in a project only after it worked there, so session ids never leak across projects.
    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_session_projects (
        user_id INTEGER NOT NULL,
        session_id TEXT NOT NULL,
        project_id INTEGER NOT NULL,
        last_seen BIGINT NOT NULL,
        PRIMARY KEY(user_id, session_id, project_id),
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS agentchat_session_projects_seen_idx ON agentchat_session_projects(project_id, last_seen)');
    $pdo->exec('DROP TABLE IF EXISTS agentchat_sessions');
}

// Whether a migration already ran: ALTER TABLE has no IF NOT EXISTS here.
function has_column($pdo, string $table, string $column): bool
{
    foreach ($pdo->query('PRAGMA table_info('.$table.')')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        if ($row['name'] === $column) {
            return true;
        }
    }

    return false;
}
