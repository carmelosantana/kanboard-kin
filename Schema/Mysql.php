<?php
namespace Kanboard\Plugin\Kin\Schema;

const VERSION = 1;

function version_1(\PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS kin_contacts (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INTEGER NOT NULL,
        request_key CHAR(32) NOT NULL,
        revision INTEGER NOT NULL DEFAULT 1,
        name VARCHAR(120) NOT NULL,
        email VARCHAR(254) NOT NULL,
        phone VARCHAR(60) NOT NULL,
        birthday VARCHAR(10) NOT NULL,
        occasion VARCHAR(80) NOT NULL,
        special_day VARCHAR(10) NOT NULL,
        weeks INTEGER NOT NULL CHECK (weeks BETWEEN 1 AND 52),
        next_day CHAR(10) NOT NULL,
        UNIQUE (user_id, request_key),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');
    if (!has_index($pdo, 'kin_contacts', 'kin_due')) {
        $pdo->exec('CREATE INDEX kin_due ON kin_contacts(user_id, next_day)');
    }
    $pdo->exec('CREATE TABLE IF NOT EXISTS kin_interactions (
        contact_id INTEGER NOT NULL,
        revision INTEGER NOT NULL,
        happened CHAR(10) NOT NULL,
        kind VARCHAR(16) NOT NULL,
        note TEXT NOT NULL,
        previous_day CHAR(10) NOT NULL,
        PRIMARY KEY (contact_id, revision),
        FOREIGN KEY (contact_id) REFERENCES kin_contacts(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');
    if (!has_index($pdo, 'kin_interactions', 'kin_latest')) {
        $pdo->exec('CREATE INDEX kin_latest ON kin_interactions(contact_id, happened)');
    }
}

function has_index($pdo, string $table, string $index): bool
{
    $st = $pdo->prepare('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
    $st->execute([$table, $index]);

    return $st->fetchColumn() !== false;
}
