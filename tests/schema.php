<?php
declare(strict_types=1);

/** Минимальная SQLite-схема для тестов (боевая схема — в migrations/). */
function createTestSchema(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE bot_sessions (user_id INTEGER PRIMARY KEY, data TEXT NOT NULL, updated_at INTEGER NOT NULL)');
    $pdo->exec('CREATE TABLE stats (
        created_at TEXT NOT NULL, user_id INTEGER NOT NULL, user_name TEXT NULL, book_id INTEGER NULL, paragraph_id INTEGER NULL,
        feature TEXT NOT NULL, input_tokens INTEGER NOT NULL DEFAULT 0, cached_tokens INTEGER NOT NULL DEFAULT 0, output_tokens INTEGER NOT NULL DEFAULT 0
    )');
    $pdo->exec('CREATE TABLE feedback_items (
        id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, title TEXT NOT NULL, description TEXT NOT NULL,
        weight INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT \'open\', pr_url TEXT NULL,
        created_at TEXT NOT NULL, updated_at TEXT NOT NULL, closed_at TEXT NULL
    )');
    $pdo->exec('CREATE TABLE feedback_inbox (
        id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, user_name TEXT NULL, kind TEXT NOT NULL, text TEXT NOT NULL,
        processed INTEGER NOT NULL DEFAULT 0, item_id INTEGER NULL, attempts INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL, processed_at TEXT NULL
    )');
    $pdo->exec('CREATE TABLE feedback_votes (
        item_id INTEGER NOT NULL, user_id INTEGER NOT NULL, inbox_id INTEGER NULL, created_at TEXT NOT NULL,
        PRIMARY KEY (item_id, user_id)
    )');
    $pdo->exec('CREATE TABLE feedback_opinions (
        id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, rating INTEGER NOT NULL, created_at TEXT NOT NULL
    )');
    $pdo->exec('CREATE TABLE admins (
        id INTEGER PRIMARY KEY AUTOINCREMENT, login TEXT NOT NULL UNIQUE, password_hash TEXT NOT NULL,
        must_change_password INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL
    )');
    $pdo->exec('CREATE TABLE admin_login_attempts (id INTEGER PRIMARY KEY AUTOINCREMENT, ip TEXT NOT NULL, login TEXT NOT NULL, created_at TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE books (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, created_at TEXT NULL)');
    $pdo->exec('CREATE TABLE paragraphs (
        id INTEGER PRIMARY KEY AUTOINCREMENT, book_id INTEGER NOT NULL, paragraph_id INTEGER NOT NULL, last_paragraph_id INTEGER NULL,
        title TEXT NOT NULL, parts TEXT NOT NULL, questions TEXT NOT NULL, created_at TEXT NULL, has_video INTEGER NOT NULL DEFAULT 0
    )');
    $pdo->exec('CREATE TABLE paragraph_details (id INTEGER PRIMARY KEY AUTOINCREMENT, book_id INTEGER NOT NULL, paragraph_id INTEGER NOT NULL, summary TEXT NULL, answers TEXT NULL, main_points TEXT NULL)');
    $pdo->exec('CREATE TABLE local_celebrities (
        id INTEGER PRIMARY KEY AUTOINCREMENT, category TEXT NOT NULL, subcategory TEXT NOT NULL, name TEXT NOT NULL,
        years TEXT NULL, known_for TEXT NULL, fact TEXT NULL, tags TEXT NULL
    )');
}
