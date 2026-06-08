<?php

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/layout.php';

$doc = false;
$recipientEmail = null;

if (!empty($_GET['slug'])) {
    $stmt = db()->prepare('SELECT * FROM documents WHERE slug = ?');
    $stmt->execute([$_GET['slug']]);
    $doc = $stmt->fetch();
} else {
    $token = $_GET['token'] ?? '';
    $stmt = db()->prepare('
        SELECT d.*, s.recipient_email
        FROM shares s
        JOIN documents d ON d.id = s.document_id
        WHERE s.token = ?
    ');
    $stmt->execute([$token]);
    $row = $stmt->fetch();
    if ($row) {
        $recipientEmail = $row['recipient_email'];
        $doc = $row;
    }
}

if (!$doc) {
    http_response_code(404);
    render_header('Not found');
    ?>
    <div class="centered-message">
        <h1>Share link not found</h1>
        <p>The link you used is invalid or has been removed.</p>
    </div>
    <?php
    render_footer();
    exit;
}

if ($doc['publish_at'] !== null && $doc['publish_at'] > gmdate('Y-m-d H:i:s')) {
    render_header('Not yet available');
    ?>
    <?php $iso = str_replace(' ', 'T', $doc['publish_at']) . 'Z'; ?>
    <div class="centered-message">
        <h1>Document not yet available</h1>
        <p>This document will be available on <time datetime="<?= h($iso) ?>"><?= h(date('F j, Y \a\t g:i A T', strtotime($doc['publish_at'] . ' UTC'))) ?></time>.</p>
    </div>
    <script>
    const el = document.querySelector('time[datetime]');
    if (el) {
        el.textContent = new Date(el.dateTime).toLocaleString(undefined, {
            year: 'numeric', month: 'long', day: 'numeric',
            hour: 'numeric', minute: '2-digit', timeZoneName: 'short'
        });
    }
    </script>
    <?php
    render_footer();
    exit;
}

render_header($doc['title']);
?>

<h1 class="page-title"><?= h($doc['title']) ?></h1>
<?php if ($recipientEmail): ?>
    <p class="meta">Shared with <?= h($recipientEmail) ?></p>
<?php endif ?>

<pre class="doc-body"><?= h($doc['body']) ?></pre>

<?php render_footer(); ?>
