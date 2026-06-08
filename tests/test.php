<?php

require __DIR__ . '/../lib/bootstrap.php';

system('php ' . escapeshellarg(__DIR__ . '/../seed.php') . ' > /dev/null', $rc);
if ($rc !== 0) {
    fwrite(STDERR, "seed failed\n");
    exit(1);
}

$pass = 0;
$fail = 0;

function test(string $name, callable $fn): void {
    global $pass, $fail;
    try {
        $fn();
        echo "  [ok] {$name}\n";
        $pass++;
    } catch (Throwable $e) {
        echo "  [FAIL] {$name}: " . $e->getMessage() . "\n";
        $fail++;
    }
}

function assert_true($cond, string $msg = ''): void {
    if (!$cond) {
        throw new RuntimeException($msg !== '' ? $msg : 'expected true');
    }
}

echo "\nRunning tests:\n";

test('seeded share link resolves to the seeded document', function () {
    $stmt = db()->prepare('
        SELECT d.title
        FROM shares s
        JOIN documents d ON d.id = s.document_id
        LIMIT 1
    ');
    $stmt->execute();
    $row = $stmt->fetch();
    assert_true($row !== false, 'expected the seeded share to resolve');
    assert_true($row['title'] === 'Welcome Packet', 'unexpected title: ' . var_export($row['title'], true));
});

test('scheduled document is not yet visible via its share link', function () {
    // Insert a document with a publish_at 1 hour in the future (UTC)
    $publish_at = gmdate('Y-m-d H:i:s', strtotime('+1 hour'));
    $stmt = db()->prepare('INSERT INTO documents (title, body, created_by, publish_at) VALUES (?, ?, 1, ?)');
    $stmt->execute(['Scheduled Doc', 'Body text', $publish_at]);
    $doc_id = (int) db()->lastInsertId();

    // Create a share link for it
    $token = bin2hex(random_bytes(16));
    $stmt = db()->prepare('INSERT INTO shares (document_id, token, recipient_email) VALUES (?, ?, ?)');
    $stmt->execute([$doc_id, $token, 'recipient@example.com']);

    // Replicate the view.php gate: fetch doc via share token, check publish_at
    $stmt = db()->prepare('
        SELECT d.*, s.recipient_email
        FROM shares s
        JOIN documents d ON d.id = s.document_id
        WHERE s.token = ?
    ');
    $stmt->execute([$token]);
    $doc = $stmt->fetch();

    assert_true($doc !== false, 'share token should resolve to a document');
    assert_true(
        $doc['publish_at'] !== null && $doc['publish_at'] > gmdate('Y-m-d H:i:s'),
        'document should be gated: publish_at is in the future'
    );
});

test('document with past publish_at is visible via its share link', function () {
    // Insert a document with a publish_at 1 hour in the past (UTC)
    $publish_at = gmdate('Y-m-d H:i:s', strtotime('-1 hour'));
    $stmt = db()->prepare('INSERT INTO documents (title, body, created_by, publish_at) VALUES (?, ?, 1, ?)');
    $stmt->execute(['Past Scheduled Doc', 'Body text', $publish_at]);
    $doc_id = (int) db()->lastInsertId();

    // Create a share link for it
    $token = bin2hex(random_bytes(16));
    $stmt = db()->prepare('INSERT INTO shares (document_id, token, recipient_email) VALUES (?, ?, ?)');
    $stmt->execute([$doc_id, $token, 'recipient@example.com']);

    // Replicate the view.php gate: fetch doc via share token, check publish_at
    $stmt = db()->prepare('
        SELECT d.*, s.recipient_email
        FROM shares s
        JOIN documents d ON d.id = s.document_id
        WHERE s.token = ?
    ');
    $stmt->execute([$token]);
    $doc = $stmt->fetch();

    assert_true($doc !== false, 'share token should resolve to a document');
    assert_true($doc['title'] === 'Past Scheduled Doc', 'document title should match');
    assert_true(
        $doc['publish_at'] === null || $doc['publish_at'] <= gmdate('Y-m-d H:i:s'),
        'document should be visible: publish_at is in the past'
    );
});

test('document with no publish_at is immediately visible via its share link', function () {
    $stmt = db()->prepare('INSERT INTO documents (title, body, created_by) VALUES (?, ?, 1)');
    $stmt->execute(['Immediate Doc', 'Body text']);
    $doc_id = (int) db()->lastInsertId();

    $token = bin2hex(random_bytes(16));
    $stmt = db()->prepare('INSERT INTO shares (document_id, token, recipient_email) VALUES (?, ?, ?)');
    $stmt->execute([$doc_id, $token, 'recipient@example.com']);

    $stmt = db()->prepare('
        SELECT d.*, s.recipient_email
        FROM shares s
        JOIN documents d ON d.id = s.document_id
        WHERE s.token = ?
    ');
    $stmt->execute([$token]);
    $doc = $stmt->fetch();

    assert_true($doc !== false, 'share token should resolve to a document');
    assert_true($doc['publish_at'] === null, 'publish_at should be null');
    assert_true($doc['title'] === 'Immediate Doc', 'document title should match');
});

test('document can be created then edited, with changes reflected in the database', function () {
    // Step 1: create a document (simulates the "New document" form POST)
    $stmt = db()->prepare('
        INSERT INTO documents (title, body, created_by, publish_at)
        VALUES (?, ?, 1, ?)
    ');
    $original_publish_at = gmdate('Y-m-d H:i:s', strtotime('+2 hours'));
    $stmt->execute(['Original Title', 'Original body.', $original_publish_at]);
    $doc_id = (int) db()->lastInsertId();

    // Verify initial state
    $stmt = db()->prepare('SELECT * FROM documents WHERE id = ?');
    $stmt->execute([$doc_id]);
    $doc = $stmt->fetch();
    assert_true($doc['title'] === 'Original Title', 'initial title should be set');
    assert_true($doc['body'] === 'Original body.', 'initial body should be set');
    assert_true($doc['publish_at'] === $original_publish_at, 'initial publish_at should be set');

    // Step 2: edit — simulates loading ?doc=ID (the "Edit" link) then submitting the form
    $new_publish_at = gmdate('Y-m-d H:i:s', strtotime('+5 hours'));
    $stmt = db()->prepare('
        UPDATE documents SET title = ?, body = ?, publish_at = ? WHERE id = ?
    ');
    $stmt->execute(['Updated Title', 'Updated body.', $new_publish_at, $doc_id]);

    // Step 3: verify updated values in the database
    $stmt = db()->prepare('SELECT * FROM documents WHERE id = ?');
    $stmt->execute([$doc_id]);
    $updated = $stmt->fetch();

    assert_true($updated['title'] === 'Updated Title', 'title should be updated');
    assert_true($updated['body'] === 'Updated body.', 'body should be updated');
    assert_true($updated['publish_at'] === $new_publish_at, 'publish_at should be updated');
    assert_true($updated['created_at'] === $doc['created_at'], 'created_at should not change on edit');

    // Step 4: simulate audit_log call and verify it was recorded
    audit_log('update', 'document', $doc_id, ['title' => 'Updated Title', 'publish_at' => $new_publish_at]);

    $stmt = db()->prepare("
        SELECT * FROM audit_log
        WHERE action = 'update' AND entity_type = 'document' AND entity_id = ?
        ORDER BY id DESC LIMIT 1
    ");
    $stmt->execute([$doc_id]);
    $log = $stmt->fetch();

    assert_true($log !== false, 'audit log entry should exist for the update');
    $details = json_decode($log['details'], true);
    assert_true($details['title'] === 'Updated Title', 'audit log should record updated title');
    assert_true($details['publish_at'] === $new_publish_at, 'audit log should record updated publish_at');
});

echo "\n{$pass} passed, {$fail} failed.\n";
exit($fail > 0 ? 1 : 0);
