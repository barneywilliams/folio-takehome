<?php

date_default_timezone_set('America/Chicago');

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $path = __DIR__ . '/../db.sqlite';
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA foreign_keys = ON');
    }
    return $pdo;
}

function current_staff(): array {
    $stmt = db()->prepare('SELECT * FROM staff WHERE id = 1');
    $stmt->execute();
    $row = $stmt->fetch();
    if (!$row) {
        throw new RuntimeException('No staff row #1 found. Did you run `php seed.php`?');
    }
    return $row;
}

function audit_log(string $action, string $entity_type, int $entity_id, array $details = []): void {
    $staff = current_staff();
    $stmt = db()->prepare('
        INSERT INTO audit_log (staff_id, action, entity_type, entity_id, details)
        VALUES (?, ?, ?, ?, ?)
    ');
    $stmt->execute([
        $staff['id'],
        $action,
        $entity_type,
        $entity_id,
        json_encode($details),
    ]);
}

function random_token(int $bytes = 16): string {
    return bin2hex(random_bytes($bytes));
}

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

function delete_document(int $id): bool {
    $stmt = db()->prepare('SELECT * FROM documents WHERE id = ?');
    $stmt->execute([$id]);
    $doc = $stmt->fetch();
    if (!$doc) {
        return false;
    }
    audit_log('delete', 'document', $id, ['title' => $doc['title']]);
    db()->prepare('DELETE FROM shares WHERE document_id = ?')->execute([$id]);
    db()->prepare('DELETE FROM documents WHERE id = ?')->execute([$id]);
    return true;
}

function unique_slug(string $base, ?int $excludeId = null): string {
    $sql = 'SELECT 1 FROM documents WHERE slug = ?' . ($excludeId !== null ? ' AND id != ?' : '');
    $stmt = db()->prepare($sql);
    $args = $excludeId !== null ? [$base, $excludeId] : [$base];
    $stmt->execute($args);
    if (!$stmt->fetch()) {
        return $base;
    }
    do {
        $candidate = $base . '-' . bin2hex(random_bytes(2));
        $args[0] = $candidate;
        $stmt->execute($args);
    } while ($stmt->fetch());
    return $candidate;
}
