<?php

require_once __DIR__ . '/lib/bootstrap.php';

function run_migrations(): void {
    $db = db();

    $db->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
        name TEXT PRIMARY KEY,
        applied_at TEXT NOT NULL DEFAULT (datetime(\'now\'))
    )');

    $files = glob(__DIR__ . '/migrations/*.sql');
    sort($files);

    foreach ($files as $file) {
        $name = basename($file);

        $stmt = $db->prepare('SELECT 1 FROM schema_migrations WHERE name = ?');
        $stmt->execute([$name]);
        if ($stmt->fetch()) {
            continue;
        }

        echo "  Applying {$name}...\n";
        $db->exec(file_get_contents($file));

        $stmt = $db->prepare('INSERT INTO schema_migrations (name) VALUES (?)');
        $stmt->execute([$name]);
    }
}

if (isset($_SERVER['argv'][0]) && realpath($_SERVER['argv'][0]) === realpath(__FILE__)) {
    run_migrations();
}
