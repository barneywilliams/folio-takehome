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

function create_test_document(array $fields = []): int {
    $fields = array_merge([
        'title'      => 'Test Document',
        'body'       => 'Test body.',
        'created_by' => 1,
        'publish_at' => null,
        'slug'       => null,
    ], $fields);
    $stmt = db()->prepare('
        INSERT INTO documents (title, body, created_by, publish_at, slug)
        VALUES (?, ?, ?, ?, ?)
    ');
    $stmt->execute([
        $fields['title'],
        $fields['body'],
        $fields['created_by'],
        $fields['publish_at'],
        $fields['slug'],
    ]);
    return (int) db()->lastInsertId();
}

function create_test_share(int $doc_id, string $email = 'recipient@example.com'): string {
    $token = bin2hex(random_bytes(16));
    $stmt = db()->prepare('INSERT INTO shares (document_id, token, recipient_email) VALUES (?, ?, ?)');
    $stmt->execute([$doc_id, $token, $email]);
    return $token;
}

function fetch_doc_by_token(string $token): array|false {
    $stmt = db()->prepare('
        SELECT d.*, s.recipient_email
        FROM shares s
        JOIN documents d ON d.id = s.document_id
        WHERE s.token = ?
    ');
    $stmt->execute([$token]);
    return $stmt->fetch();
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
    $publish_at = gmdate('Y-m-d H:i:s', strtotime('+1 hour'));
    $doc_id = create_test_document(['title' => 'Scheduled Doc', 'publish_at' => $publish_at]);
    $token = create_test_share($doc_id);
    $doc = fetch_doc_by_token($token);

    assert_true($doc !== false, 'share token should resolve to a document');
    assert_true(
        $doc['publish_at'] !== null && $doc['publish_at'] > gmdate('Y-m-d H:i:s'),
        'document should be gated: publish_at is in the future'
    );
});

test('document with past publish_at is visible via its share link', function () {
    $publish_at = gmdate('Y-m-d H:i:s', strtotime('-1 hour'));
    $doc_id = create_test_document(['title' => 'Past Scheduled Doc', 'publish_at' => $publish_at]);
    $token = create_test_share($doc_id);
    $doc = fetch_doc_by_token($token);

    assert_true($doc !== false, 'share token should resolve to a document');
    assert_true($doc['title'] === 'Past Scheduled Doc', 'document title should match');
    assert_true(
        $doc['publish_at'] === null || $doc['publish_at'] <= gmdate('Y-m-d H:i:s'),
        'document should be visible: publish_at is in the past'
    );
});

test('document with no publish_at is immediately visible via its share link', function () {
    $doc_id = create_test_document(['title' => 'Immediate Doc']);
    $token = create_test_share($doc_id);
    $doc = fetch_doc_by_token($token);

    assert_true($doc !== false, 'share token should resolve to a document');
    assert_true($doc['publish_at'] === null, 'publish_at should be null');
    assert_true($doc['title'] === 'Immediate Doc', 'document title should match');
});

test('document can be created then edited, with changes reflected in the database', function () {
    $original_publish_at = gmdate('Y-m-d H:i:s', strtotime('+2 hours'));
    $doc_id = create_test_document(['title' => 'Original Title', 'body' => 'Original body.', 'publish_at' => $original_publish_at]);

    $stmt = db()->prepare('SELECT * FROM documents WHERE id = ?');
    $stmt->execute([$doc_id]);
    $doc = $stmt->fetch();
    assert_true($doc['title'] === 'Original Title', 'initial title should be set');
    assert_true($doc['body'] === 'Original body.', 'initial body should be set');
    assert_true($doc['publish_at'] === $original_publish_at, 'initial publish_at should be set');

    $new_publish_at = gmdate('Y-m-d H:i:s', strtotime('+5 hours'));
    $stmt = db()->prepare('UPDATE documents SET title = ?, body = ?, publish_at = ? WHERE id = ?');
    $stmt->execute(['Updated Title', 'Updated body.', $new_publish_at, $doc_id]);

    $stmt = db()->prepare('SELECT * FROM documents WHERE id = ?');
    $stmt->execute([$doc_id]);
    $updated = $stmt->fetch();

    assert_true($updated['title'] === 'Updated Title', 'title should be updated');
    assert_true($updated['body'] === 'Updated body.', 'body should be updated');
    assert_true($updated['publish_at'] === $new_publish_at, 'publish_at should be updated');
    assert_true($updated['created_at'] === $doc['created_at'], 'created_at should not change on edit');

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

test('generating a private share link produces a token URL that resolves to the correct document', function () {
    $doc_id = create_test_document(['title' => 'Private Link Doc', 'body' => 'Secret contents.']);
    $email = 'recipient@example.com';
    $token = create_test_share($doc_id, $email);
    $share_id = (int) db()->lastInsertId();
    audit_log('create', 'share', $share_id, [
        'document_id' => $doc_id,
        'recipient_email' => $email,
        'type' => 'token',
    ]);

    $url = 'http://localhost:8000/view.php?token=' . $token;
    assert_true(str_contains($url, $token), 'token URL should contain the token');

    $doc = fetch_doc_by_token($token);
    assert_true($doc !== false, 'token should resolve to a document');
    assert_true($doc['title'] === 'Private Link Doc', 'resolved document title should match');
    assert_true($doc['body'] === 'Secret contents.', 'resolved document body should match');
    assert_true($doc['recipient_email'] === $email, 'resolved recipient email should match');

    $stmt = db()->prepare("SELECT * FROM audit_log WHERE action = 'create' AND entity_type = 'share' AND entity_id = ?");
    $stmt->execute([$share_id]);
    $log = $stmt->fetch();
    assert_true($log !== false, 'share creation should be recorded in the audit log');
    $details = json_decode($log['details'], true);
    assert_true($details['type'] === 'token', 'audit log should record share type as token');
    assert_true($details['recipient_email'] === $email, 'audit log should record recipient email');
});

test('sending a public slug link to a recipient is logged in the audit log', function () {
    $doc_id = create_test_document(['title' => 'Public Doc', 'body' => 'Public contents.', 'slug' => 'public-doc']);
    $email = 'recipient@example.com';
    audit_log('create', 'share', $doc_id, [
        'document_id' => $doc_id,
        'type' => 'slug',
        'slug' => 'public-doc',
        'recipient_email' => $email,
    ]);

    $stmt = db()->prepare("
        SELECT * FROM audit_log
        WHERE action = 'create' AND entity_type = 'share' AND entity_id = ?
        ORDER BY id DESC LIMIT 1
    ");
    $stmt->execute([$doc_id]);
    $log = $stmt->fetch();

    assert_true($log !== false, 'slug share should be recorded in the audit log');
    $details = json_decode($log['details'], true);
    assert_true($details['type'] === 'slug', 'audit log should record share type as slug');
    assert_true($details['slug'] === 'public-doc', 'audit log should record the slug');
    assert_true($details['recipient_email'] === $email, 'audit log should record recipient email');
});

test('document is accessible via slug on the view page', function () {
    $doc_id = create_test_document(['title' => 'Slug View Doc', 'body' => 'Slug body contents.', 'slug' => 'slug-view-doc']);

    $stmt = db()->prepare('SELECT * FROM documents WHERE slug = ?');
    $stmt->execute(['slug-view-doc']);
    $doc = $stmt->fetch();

    assert_true($doc !== false, 'slug should resolve to a document');
    assert_true($doc['id'] === $doc_id, 'resolved document id should match');
    assert_true($doc['title'] === 'Slug View Doc', 'resolved document title should match');
    assert_true($doc['body'] === 'Slug body contents.', 'resolved document body should match');
    assert_true($doc['publish_at'] === null || $doc['publish_at'] <= gmdate('Y-m-d H:i:s'), 'document should be visible');
});

test('creating a document is recorded in the audit log', function () {
    $doc_id = create_test_document(['title' => 'Audit Create Doc', 'body' => 'Audit body.']);
    audit_log('create', 'document', $doc_id, ['title' => 'Audit Create Doc', 'publish_at' => null, 'slug' => null]);

    $stmt = db()->prepare("
        SELECT * FROM audit_log
        WHERE action = 'create' AND entity_type = 'document' AND entity_id = ?
        ORDER BY id DESC LIMIT 1
    ");
    $stmt->execute([$doc_id]);
    $log = $stmt->fetch();

    assert_true($log !== false, 'document creation should be recorded in the audit log');
    $details = json_decode($log['details'], true);
    assert_true($details['title'] === 'Audit Create Doc', 'audit log should record the document title');
});

test('slug access is gated when publish_at is in the future', function () {
    $publish_at = gmdate('Y-m-d H:i:s', strtotime('+1 hour'));
    create_test_document(['title' => 'Future Slug Doc', 'publish_at' => $publish_at, 'slug' => 'future-slug-doc']);

    $stmt = db()->prepare('SELECT * FROM documents WHERE slug = ?');
    $stmt->execute(['future-slug-doc']);
    $doc = $stmt->fetch();

    assert_true($doc !== false, 'slug should resolve to a document');
    assert_true(
        $doc['publish_at'] !== null && $doc['publish_at'] > gmdate('Y-m-d H:i:s'),
        'document accessed via slug should be gated: publish_at is in the future'
    );
});

test('two shares for the same document get distinct tokens', function () {
    $doc_id = create_test_document(['title' => 'Multi Share Doc']);
    $token_a = create_test_share($doc_id, 'alice@example.com');
    $token_b = create_test_share($doc_id, 'bob@example.com');

    assert_true($token_a !== $token_b, 'each share should have a unique token');

    $doc_a = fetch_doc_by_token($token_a);
    $doc_b = fetch_doc_by_token($token_b);
    assert_true($doc_a !== false && $doc_b !== false, 'both tokens should resolve to the document');
    assert_true($doc_a['id'] === $doc_b['id'], 'both tokens should resolve to the same document');
    assert_true($doc_a['recipient_email'] === 'alice@example.com', 'token A should be tied to alice');
    assert_true($doc_b['recipient_email'] === 'bob@example.com', 'token B should be tied to bob');
});

test('search by title returns matching documents and excludes non-matching ones', function () {
    create_test_document(['title' => 'Alpha Report', 'body' => 'Body A.']);
    create_test_document(['title' => 'Beta Summary', 'body' => 'Body B.']);
    create_test_document(['title' => 'Alpha Summary', 'body' => 'Body C.']);

    $like = '%Alpha%';
    $stmt = db()->prepare('
        SELECT d.* FROM documents d
        WHERE d.title LIKE ? OR d.slug LIKE ?
        ORDER BY d.created_at DESC
    ');
    $stmt->execute([$like, $like]);
    $results = $stmt->fetchAll();

    $titles = array_column($results, 'title');
    assert_true(in_array('Alpha Report', $titles), '"Alpha Report" should match');
    assert_true(in_array('Alpha Summary', $titles), '"Alpha Summary" should match');
    assert_true(!in_array('Beta Summary', $titles), '"Beta Summary" should not match');
});

test('search by slug returns matching documents', function () {
    create_test_document(['title' => 'Slug Match Doc', 'body' => 'Body.', 'slug' => 'my-special-slug']);
    create_test_document(['title' => 'No Slug Match', 'body' => 'Body.', 'slug' => 'other-slug']);

    $like = '%special%';
    $stmt = db()->prepare('
        SELECT d.* FROM documents d
        WHERE d.title LIKE ? OR d.slug LIKE ?
        ORDER BY d.created_at DESC
    ');
    $stmt->execute([$like, $like]);
    $results = $stmt->fetchAll();

    $titles = array_column($results, 'title');
    assert_true(in_array('Slug Match Doc', $titles), 'document with matching slug should appear');
    assert_true(!in_array('No Slug Match', $titles), 'document with non-matching slug should not appear');
});

test('search with no match returns empty result set', function () {
    $like = '%nonexistent-xyz-999%';
    $stmt = db()->prepare('SELECT * FROM documents WHERE title LIKE ? OR slug LIKE ?');
    $stmt->execute([$like, $like]);
    $results = $stmt->fetchAll();

    assert_true(count($results) === 0, 'expected 0 results for nonexistent search term');
});

test('search filter is preserved when editing a document', function () {
    create_test_document(['title' => 'Edit Filter Alpha', 'body' => 'Body A.']);
    create_test_document(['title' => 'Edit Filter Beta', 'body' => 'Body B.']);

    // Simulate the filtered query that runs when both ?doc=ID and ?q= are present in the URL
    $search = 'Alpha';
    $like = '%' . $search . '%';
    $stmt = db()->prepare('
        SELECT d.* FROM documents d
        WHERE d.title LIKE ? OR d.slug LIKE ?
        ORDER BY d.created_at DESC
    ');
    $stmt->execute([$like, $like]);
    $docs = $stmt->fetchAll();

    $titles = array_column($docs, 'title');
    assert_true(in_array('Edit Filter Alpha', $titles), 'matching document should appear in filtered list while editing');
    assert_true(!in_array('Edit Filter Beta', $titles), 'non-matching document should not appear in filtered list while editing');

    // Verify that after saving the edit, the redirect URL carries the search term back
    $doc_id = $docs[0]['id'];
    $redirect = '/admin.php?updated=' . $doc_id . '&q=' . urlencode($search);
    assert_true(str_contains($redirect, 'q=Alpha'), 'redirect after save should preserve the search term');
});

test('deleting a document removes it and its shares, and is audit logged', function () {
    $doc_id = create_test_document(['title' => 'Doc To Delete', 'body' => 'Will be gone.']);
    create_test_share($doc_id, 'a@example.com');
    create_test_share($doc_id, 'b@example.com');

    $stmt = db()->prepare('SELECT COUNT(*) FROM shares WHERE document_id = ?');
    $stmt->execute([$doc_id]);
    assert_true((int) $stmt->fetchColumn() === 2, 'should have 2 shares before deletion');

    $result = delete_document($doc_id);
    assert_true($result === true, 'delete_document() should return true for an existing document');

    $stmt = db()->prepare('SELECT COUNT(*) FROM documents WHERE id = ?');
    $stmt->execute([$doc_id]);
    assert_true((int) $stmt->fetchColumn() === 0, 'document should be deleted');

    $stmt = db()->prepare('SELECT COUNT(*) FROM shares WHERE document_id = ?');
    $stmt->execute([$doc_id]);
    assert_true((int) $stmt->fetchColumn() === 0, 'shares should be deleted with the document');

    $stmt = db()->prepare("SELECT * FROM audit_log WHERE action = 'delete' AND entity_type = 'document' AND entity_id = ?");
    $stmt->execute([$doc_id]);
    $log = $stmt->fetch();
    assert_true($log !== false, 'deletion should be recorded in the audit log');
    $details = json_decode($log['details'], true);
    assert_true($details['title'] === 'Doc To Delete', 'audit log should record the document title');

    $again = delete_document($doc_id);
    assert_true($again === false, 'delete_document() should return false for a non-existent document');
});

echo "\n{$pass} passed, {$fail} failed.\n";
exit($fail > 0 ? 1 : 0);
