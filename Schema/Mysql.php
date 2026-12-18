<?php
namespace Kanboard\Plugin\AgentChat\Schema;

const VERSION = 8;

// utf8mb4 (not core's utf8) so chat text keeps emoji; opaque ids (client_msg_id, source, external_id)
// use utf8mb4_bin so UNIQUE matches exactly, as on SQLite and Postgres. TEXT columns carry no DEFAULT.
// UNIQUE keys share their names with the other dialects' unique indexes. MySQL has no partial
// index, so agentchat_rooms_project_uidx covers every kind here (SQLite/Postgres: kind = 'project'
// only); v2 room kinds must keep (kind, project_id) unique or drop this key. Each foreign key has
// its own index, so no UNIQUE key is pinned by "needed in a foreign key constraint".
function version_1($pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_rooms (
        id INT NOT NULL AUTO_INCREMENT,
        kind VARCHAR(16) NOT NULL DEFAULT \'project\',
        project_id INT NULL,
        name VARCHAR(255) NOT NULL DEFAULT \'\',
        created_at BIGINT NOT NULL DEFAULT 0,
        PRIMARY KEY(id),
        UNIQUE KEY agentchat_rooms_project_uidx (kind, project_id),
        FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');

    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_messages (
        id INT NOT NULL AUTO_INCREMENT,
        room_id INT NOT NULL,
        sender_kind VARCHAR(16) NOT NULL,
        sender_id INT NULL,
        visibility VARCHAR(16) NOT NULL DEFAULT \'room\',
        private_to INT NULL,
        status VARCHAR(16) NOT NULL DEFAULT \'done\',
        parts MEDIUMTEXT NOT NULL,
        body_text MEDIUMTEXT NOT NULL,
        metadata MEDIUMTEXT NULL,
        client_msg_id VARCHAR(64) COLLATE utf8mb4_bin NULL,
        reply_to INT NULL,
        task_id INT NULL,
        created_at BIGINT NOT NULL DEFAULT 0,
        updated_at BIGINT NOT NULL DEFAULT 0,
        PRIMARY KEY(id),
        UNIQUE KEY agentchat_messages_client_msg_uidx (room_id, sender_kind, sender_id, client_msg_id),
        KEY agentchat_messages_room_id_idx (room_id, id),
        KEY agentchat_messages_private_task_idx (private_to, task_id),
        FOREIGN KEY(room_id) REFERENCES agentchat_rooms(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');

    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_runs (
        id INT NOT NULL AUTO_INCREMENT,
        message_id INT NOT NULL,
        room_id INT NOT NULL,
        asked_by INT NOT NULL,
        stream_token_hash VARCHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT \'pending\',
        stop_requested TINYINT(1) NOT NULL DEFAULT 0,
        started_at BIGINT NULL,
        finished_at BIGINT NULL,
        `usage` TEXT NULL,
        PRIMARY KEY(id),
        UNIQUE KEY agentchat_runs_stream_token_uidx (stream_token_hash),
        FOREIGN KEY(message_id) REFERENCES agentchat_messages(id) ON DELETE CASCADE,
        FOREIGN KEY(room_id) REFERENCES agentchat_rooms(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');

    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_files (
        id INT NOT NULL AUTO_INCREMENT,
        message_id INT NULL,
        room_id INT NOT NULL,
        uploaded_by INT NOT NULL,
        name VARCHAR(255) NOT NULL,
        mime VARCHAR(100) NOT NULL,
        size INT NOT NULL DEFAULT 0,
        storage_key VARCHAR(255) NOT NULL,
        thumb_key VARCHAR(255) NULL,
        created_at BIGINT NOT NULL DEFAULT 0,
        PRIMARY KEY(id),
        FOREIGN KEY(message_id) REFERENCES agentchat_messages(id) ON DELETE CASCADE,
        FOREIGN KEY(room_id) REFERENCES agentchat_rooms(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');

    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_knowledge (
        id INT NOT NULL AUTO_INCREMENT,
        project_id INT NOT NULL,
        source VARCHAR(64) COLLATE utf8mb4_bin NOT NULL,
        external_id VARCHAR(191) COLLATE utf8mb4_bin NOT NULL,
        title VARCHAR(255) NOT NULL DEFAULT \'\',
        body MEDIUMTEXT NOT NULL,
        url TEXT NULL,
        author VARCHAR(255) NULL,
        occurred_at BIGINT NULL,
        metadata MEDIUMTEXT NULL,
        created_at BIGINT NOT NULL DEFAULT 0,
        updated_at BIGINT NOT NULL DEFAULT 0,
        PRIMARY KEY(id),
        UNIQUE KEY agentchat_knowledge_source_uidx (project_id, source, external_id),
        KEY agentchat_knowledge_project_idx (project_id),
        FULLTEXT KEY ft_title_body (title, body),
        FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');
}

// The run lifecycle's queries: the reaper and the instance limit (status, started_at), the
// per-user hourly and concurrency limits (asked_by, started_at). They run on every poll.
function version_2($pdo)
{
    create_index($pdo, 'agentchat_runs', 'agentchat_runs_status_idx', 'status, started_at');
    create_index($pdo, 'agentchat_runs', 'agentchat_runs_asker_idx', 'asked_by, started_at');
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
        FOREIGN KEY(message_id) REFERENCES agentchat_messages(id) ON DELETE CASCADE,
        KEY agentchat_inbox_message_idx (message_id),
        KEY agentchat_inbox_pending_idx (user_id, acked, message_id),
        KEY agentchat_inbox_task_idx (user_id, task_state, message_id)
    ) ENGINE=InnoDB CHARSET=utf8mb4');
}

function version_4($pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_leases (
        id INTEGER PRIMARY KEY AUTO_INCREMENT,
        user_id INTEGER NOT NULL,
        repo TEXT NOT NULL,
        paths MEDIUMTEXT NOT NULL,
        reason TEXT NOT NULL,
        idem_key VARCHAR(200) NULL,
        created_at BIGINT NOT NULL,
        expires_at BIGINT NOT NULL,
        released_at BIGINT NULL,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
        KEY agentchat_leases_live_idx (released_at, expires_at)
    ) ENGINE=InnoDB CHARSET=utf8mb4');

    // One row serializes the overlap check and insert, including the first lease.
    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_lease_lock (id INTEGER PRIMARY KEY) ENGINE=InnoDB CHARSET=utf8mb4');
    $pdo->exec('INSERT IGNORE INTO agentchat_lease_lock (id) VALUES (1)');
}

function version_5($pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_parent_slots (
        project_id INTEGER NOT NULL,
        user_id INTEGER NOT NULL,
        session_id VARBINARY(200) NOT NULL,
        last_seen BIGINT NOT NULL,
        PRIMARY KEY(project_id, user_id),
        FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
        KEY agentchat_parent_session_idx (user_id, session_id)
    ) ENGINE=InnoDB CHARSET=utf8mb4');

    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_project_primary (
        project_id INTEGER PRIMARY KEY,
        user_id INTEGER NOT NULL,
        omitted_notice INTEGER NOT NULL DEFAULT 0,
        FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');
}

function version_6($pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_sessions (
        user_id INTEGER NOT NULL,
        session_id VARBINARY(200) NOT NULL,
        last_seen BIGINT NOT NULL,
        PRIMARY KEY(user_id, session_id),
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');

    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_agent_preferences (
        user_id INTEGER PRIMARY KEY,
        orchestrator_session VARBINARY(200) NULL,
        skills MEDIUMTEXT NULL,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');
}

function version_7($pdo)
{
    // Leases belong to a project. Rows from before v7 have none and last an hour at most, so they go.
    // Two first requests can both run this (the schema runner takes no lock): a replay finds the column and
    // keeps the leases taken since.
    if (!has_column($pdo, 'agentchat_leases', 'project_id')) {
        $pdo->exec('DELETE FROM agentchat_leases');
        $pdo->exec('ALTER TABLE agentchat_leases ADD COLUMN project_id INTEGER NOT NULL,
            ADD CONSTRAINT agentchat_leases_project_fk FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE,
            ADD KEY agentchat_leases_holder_idx (user_id, released_at, expires_at)');
    }
}

function version_8($pdo)
{
    // A session is shown in a project only after it worked there, so session ids never leak across projects.
    $pdo->exec('CREATE TABLE IF NOT EXISTS agentchat_session_projects (
        user_id INTEGER NOT NULL,
        session_id VARBINARY(200) NOT NULL,
        project_id INTEGER NOT NULL,
        last_seen BIGINT NOT NULL,
        PRIMARY KEY(user_id, session_id, project_id),
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');
    create_index($pdo, 'agentchat_session_projects', 'agentchat_session_projects_seen_idx', 'project_id, last_seen');
    $pdo->exec('DROP TABLE IF EXISTS agentchat_sessions');
}

// Whether a migration already ran, so a replay of it is a no-op: MySQL has no ADD COLUMN IF NOT EXISTS
// and no CREATE INDEX IF NOT EXISTS.
function has_column($pdo, string $table, string $column): bool
{
    $st = $pdo->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $st->execute([$table, $column]);

    return $st->fetchColumn() !== false;
}

function create_index($pdo, string $table, string $index, string $columns): void
{
    $st = $pdo->prepare('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
    $st->execute([$table, $index]);
    if ($st->fetchColumn() === false) {
        $pdo->exec("CREATE INDEX $index ON $table($columns)");
    }
}
