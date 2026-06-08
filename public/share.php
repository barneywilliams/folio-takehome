<?php

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/layout.php';

$staff = current_staff();
$docId = (int) ($_GET['doc'] ?? 0);
$stmt = db()->prepare('SELECT * FROM documents WHERE id = ?');
$stmt->execute([$docId]);
$doc = $stmt->fetch();

if (!$doc) {
    http_response_code(404);
    render_header('Not found', $staff);
    ?>
    <div class="banner banner-error">Document not found.</div>
    <p><a href="/admin.php" class="back-link">← back to admin</a></p>
    <?php
    render_footer();
    exit;
}

$error = null;
$created_token = null;
$created_token_email = null;
$slug_shared_email = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $type = $_POST['type'] ?? '';

    if ($type === 'token') {
        $email = trim($_POST['email'] ?? '');
        if ($email === '') {
            $error = 'Recipient email is required.';
        } else {
            $token = random_token();
            $stmt = db()->prepare('
                INSERT INTO shares (document_id, token, recipient_email)
                VALUES (?, ?, ?)
            ');
            $stmt->execute([$doc['id'], $token, $email]);
            $shareId = (int) db()->lastInsertId();
            audit_log('create', 'share', $shareId, [
                'document_id' => $doc['id'],
                'recipient_email' => $email,
                'type' => 'token',
            ]);
            $created_token = $token;
            $created_token_email = $email;
        }
    } elseif ($type === 'slug') {
        $email = trim($_POST['email'] ?? '');
        audit_log('create', 'share', $doc['id'], [
            'document_id' => $doc['id'],
            'type' => 'slug',
            'slug' => $doc['slug'],
            'recipient_email' => $email ?: null,
        ]);
        $slug_shared_email = $email ?: true;
    }
}

$slugUrl = $doc['slug']
    ? 'http://' . $_SERVER['HTTP_HOST'] . '/view.php?slug=' . urlencode($doc['slug'])
    : null;

render_header('Share · ' . $doc['title'], $staff);
?>

<a href="/admin.php" class="back-link">← back to admin</a>

<h1 class="page-title">Share "<?= h($doc['title']) ?>"</h1>
<p class="page-subtitle">Choose how to share this document with recipients.</p>

<?php if ($error): ?>
    <div class="banner banner-error"><?= h($error) ?></div>
<?php endif ?>

<section class="card">
    <h2 class="card-title">Private link</h2>
    <p class="card-description">Generates a unique, unguessable link for a specific recipient. Only someone with that exact link can view the document.</p>

    <?php if ($created_token): ?>
        <?php $tokenUrl = 'http://' . $_SERVER['HTTP_HOST'] . '/view.php?token=' . $created_token; ?>
        <div class="banner banner-success">
            Shared with <?= h($created_token_email) ?>:
            <a href="<?= h($tokenUrl) ?>" target="_blank"><code><?= h($tokenUrl) ?></code></a>
        </div>
    <?php endif ?>

    <form method="post">
        <input type="hidden" name="type" value="token">
        <div class="form-field">
            <label for="token-email">Recipient email</label>
            <input type="email" id="token-email" name="email" required>
        </div>
        <button type="submit" class="btn">Generate and send private link</button>
    </form>
</section>

<section class="card">
    <h2 class="card-title">Public link</h2>
    <?php if ($slugUrl): ?>
        <p class="card-description"><strong>Anyone with this link can view the document</strong> — no token required. Use when broad access is intentional.</p>

        <div class="banner banner-warn">
            <a href="<?= h($slugUrl) ?>" target="_blank"><code><?= h($slugUrl) ?></code></a>
        </div>

        <?php if ($slug_shared_email): ?>
            <div class="banner banner-success">
                <?= is_string($slug_shared_email) ? 'Shared with ' . h($slug_shared_email) . '.' : 'Sent.' ?>
            </div>
        <?php endif ?>

        <form method="post">
            <input type="hidden" name="type" value="slug">
            <div class="form-field">
                <label for="slug-email">Recipient email</label>
                <input type="email" id="slug-email" name="email">
            </div>
            <button type="submit" class="btn btn-secondary">Send public link</button>
        </form>
    <?php else: ?>
        <p class="card-description muted">This document has no slug. Add one via <a href="/admin.php?doc=<?= (int) $doc['id'] ?>#doc-form">Edit</a> to enable public links.</p>
    <?php endif ?>
</section>

<?php render_footer(); ?>
