<?php
namespace Kanboard\Plugin\AgentChat\Schema;

const VERSION = 8;

// UNIQUE keys are named unique indexes (same names in every dialect) so a later version can drop them.
function version_1($pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_rooms (
        id SERIAL PRIMARY KEY,
        kind VARCHAR(16) NOT NULL DEFAULT \'project\',
        project_id INTEGER NULL REFERENCES projects(id) ON DELETE CASCADE,
        name VARCHAR(255) NOT NULL DEFAULT \'\',
        created_at BIGINT NOT NULL DEFAULT 0
    )');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS agentchat_rooms_project_uidx ON agentchat_rooms(kind, project_id) WHERE kind = \'project\'');

    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_messages (
        id SERIAL PRIMARY KEY,
        room_id INTEGER NOT NULL REFERENCES agentchat_rooms(id) ON DELETE CASCADE,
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
        created_at BIGINT NOT NULL DEFAULT 0,
        updated_at BIGINT NOT NULL DEFAULT 0
    )');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS agentchat_messages_client_msg_uidx ON agentchat_messages(room_id, sender_kind, sender_id, client_msg_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS agentchat_messages_room_id_idx ON agentchat_messages(room_id, id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS agentchat_messages_private_task_idx ON agentchat_messages(private_to, task_id)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_runs (
        id SERIAL PRIMARY KEY,
        message_id INTEGER NOT NULL REFERENCES agentchat_messages(id) ON DELETE CASCADE,
        room_id INTEGER NOT NULL REFERENCES agentchat_rooms(id) ON DELETE CASCADE,
        asked_by INTEGER NOT NULL,
        stream_token_hash VARCHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT \'pending\',
        stop_requested SMALLINT NOT NULL DEFAULT 0,
        started_at BIGINT NULL,
        finished_at BIGINT NULL,
        usage TEXT NULL
    )');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS agentchat_runs_stream_token_uidx ON agentchat_runs(stream_token_hash)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_files (
        id SERIAL PRIMARY KEY,
        message_id INTEGER NULL REFERENCES agentchat_messages(id) ON DELETE CASCADE,
        room_id INTEGER NOT NULL REFERENCES agentchat_rooms(id) ON DELETE CASCADE,
        uploaded_by INTEGER NOT NULL,
        name VARCHAR(255) NOT NULL,
        mime VARCHAR(100) NOT NULL,
        size INTEGER NOT NULL DEFAULT 0,
        storage_key VARCHAR(255) NOT NULL,
        thumb_key VARCHAR(255) NULL,
        created_at BIGINT NOT NULL DEFAULT 0
    )');

    // Generated tsvector ("simple": no stemming, language-neutral) with a GIN index.
    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_knowledge (
        id SERIAL PRIMARY KEY,
        project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
        source VARCHAR(64) NOT NULL,
        external_id VARCHAR(191) NOT NULL,
        title VARCHAR(255) NOT NULL DEFAULT \'\',
        body TEXT NOT NULL,
        url TEXT NULL,
        author VARCHAR(255) NULL,
        occurred_at BIGINT NULL,
        metadata TEXT NULL,
        created_at BIGINT NOT NULL DEFAULT 0,
        updated_at BIGINT NOT NULL DEFAULT 0,
        search tsvector GENERATED ALWAYS AS (to_tsvector(\'simple\'::regconfig, coalesce(title, \'\') || \' \' || coalesce(body, \'\'))) STORED
    )');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS agentchat_knowledge_source_uidx ON agentchat_knowledge(project_id, source, external_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS agentchat_knowledge_search_idx ON agentchat_knowledge USING GIN (search)');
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
        next_ring_at BIGINT NULL,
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
        id SERIAL PRIMARY KEY,
        user_id INTEGER NOT NULL,
        repo TEXT NOT NULL,
        paths TEXT NOT NULL,
        reason TEXT NOT NULL,
        idem_key VARCHAR(200) NULL,
        created_at BIGINT NOT NULL,
        expires_at BIGINT NOT NULL,
        released_at BIGINT NULL,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS agentchat_leases_live_idx ON agentchat_leases(released_at, expires_at)');

    // One row serializes the overlap check and insert, including the first lease.
    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_lease_lock (id INTEGER PRIMARY KEY)');
    $pdo->exec('INSERT INTO agentchat_lease_lock (id) VALUES (1) ON CONFLICT (id) DO NOTHING');
}

function version_5($pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_parent_slots (
        project_id INTEGER NOT NULL,
        user_id INTEGER NOT NULL,
        session_id VARCHAR(200) COLLATE "C" NOT NULL,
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
        session_id TEXT COLLATE "C" NOT NULL,
        last_seen BIGINT NOT NULL,
        PRIMARY KEY(user_id, session_id),
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_agent_preferences (
        user_id INTEGER PRIMARY KEY,
        orchestrator_session TEXT COLLATE "C" NULL,
        skills TEXT NULL,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )');
}

function version_7($pdo)
{
    // Leases belong to a project. Rows from before v7 have none and last an hour at most, so they go.
    // Two first requests can both run this (the schema runner takes no lock): a replay finds the column and
    // keeps the leases taken since.
    if (!has_column($pdo, 'agentchat_leases', 'project_id')) {
        $pdo->exec('DELETE FROM agentchat_leases');
        $pdo->exec('ALTER TABLE agentchat_leases ADD COLUMN project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE');
    }
    $pdo->exec('CREATE INDEX IF NOT EXISTS agentchat_leases_holder_idx ON agentchat_leases(user_id, released_at, expires_at)');
}

function version_8($pdo)
{
    // A session is shown in a project only after it worked there, so session ids never leak across projects.
    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_session_projects (
        user_id INTEGER NOT NULL,
        session_id TEXT COLLATE "C" NOT NULL,
        project_id INTEGER NOT NULL,
        last_seen BIGINT NOT NULL,
        PRIMARY KEY(user_id, session_id, project_id),
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS agentchat_session_projects_seen_idx ON agentchat_session_projects(project_id, last_seen)');
    $pdo->exec('DROP TABLE IF EXISTS agentchat_sessions');
}

// Whether a migration already ran, so a replay of it is a no-op.
function has_column($pdo, string $table, string $column): bool
{
    $st = $pdo->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?');
    $st->execute([$table, $column]);

    return $st->fetchColumn() !== false;
}
