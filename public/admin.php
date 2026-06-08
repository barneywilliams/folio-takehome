<?php

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/layout.php';

$staff = current_staff();
$error = null;

// Load document being edited (present on GET ?doc=ID or on POST validation error)
$editing = null;
$editDocId = (int) ($_POST['doc_id'] ?? $_GET['doc'] ?? 0);
if ($editDocId > 0) {
    $stmt = db()->prepare('SELECT * FROM documents WHERE id = ?');
    $stmt->execute([$editDocId]);
    $editing = $stmt->fetch() ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title = trim($_POST['title'] ?? '');
    $body = trim($_POST['body'] ?? '');

    $publish_at = trim($_POST['publish_at'] ?? '');
    $publish_at = $publish_at !== '' ? gmdate('Y-m-d H:i:s', strtotime($publish_at)) : null;

    if ($title === '' || $body === '') {
        $error = 'Title and body are required.';
    } elseif ($editing) {
        $stmt = db()->prepare('
            UPDATE documents SET title = ?, body = ?, publish_at = ? WHERE id = ?
        ');
        $stmt->execute([$title, $body, $publish_at, $editing['id']]);

        audit_log('update', 'document', $editing['id'], ['title' => $title, 'publish_at' => $publish_at]);

        header('Location: /admin.php?updated=' . $editing['id']);
        exit;
    } else {
        $stmt = db()->prepare('
            INSERT INTO documents (title, body, created_by, publish_at)
            VALUES (?, ?, ?, ?)
        ');
        $stmt->execute([$title, $body, $staff['id'], $publish_at]);
        $docId = (int) db()->lastInsertId();

        audit_log('create', 'document', $docId, ['title' => $title, 'publish_at' => $publish_at]);

        header('Location: /admin.php?created=' . $docId);
        exit;
    }
}

// Form field values: posted values on error, loaded doc on edit, blank on create
$formTitle    = $_POST['title'] ?? $editing['title'] ?? '';
$formBody     = $_POST['body']  ?? $editing['body']  ?? '';
// publish_at for the form: use the posted UTC string (on error) or the stored UTC value (on edit load)
$formPublishAtUtc = $_POST['publish_at'] ?? $editing['publish_at'] ?? null;
if ($formPublishAtUtc !== null) {
    $formPublishAtUtc = str_replace(' ', 'T', $formPublishAtUtc) . 'Z';
}

$docs = db()->query('
    SELECT d.*, s.name AS creator_name
    FROM documents d
    JOIN staff s ON s.id = d.created_by
    ORDER BY d.created_at DESC
')->fetchAll();

render_header('Admin', $staff);
?>

<h1 class="page-title">Admin</h1>
<p class="page-subtitle">Create documents and generate share links for recipients.</p>

<?php if (!empty($_GET['created'])): ?>
    <div class="banner banner-success">Document #<?= (int) $_GET['created'] ?> created.</div>
<?php endif ?>

<?php if (!empty($_GET['updated'])): ?>
    <div class="banner banner-success">Document #<?= (int) $_GET['updated'] ?> updated.</div>
<?php endif ?>

<?php if ($error): ?>
    <div class="banner banner-error"><?= h($error) ?></div>
<?php endif ?>

<section class="card" id="doc-form">
    <h2 class="card-title"><?= $editing ? 'Edit document #' . (int) $editing['id'] : 'New document' ?></h2>
    <form method="post">
        <?php if ($editing): ?>
            <input type="hidden" name="doc_id" value="<?= (int) $editing['id'] ?>">
        <?php endif ?>
        <div class="form-field">
            <label for="title">Title</label>
            <input type="text" id="title" name="title" value="<?= h($formTitle) ?>" required>
        </div>
        <div class="form-field">
            <label for="body">Body</label>
            <textarea id="body" name="body" required><?= h($formBody) ?></textarea>
        </div>
        <div class="form-field">
            <label for="publish_at">Publish At <span class="field-hint">(leave blank to publish immediately)</span></label>
            <input type="datetime-local" id="publish_at" name="publish_at"
                   <?= $formPublishAtUtc ? 'data-utc="' . h($formPublishAtUtc) . '"' : '' ?>>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn"><?= $editing ? 'Save changes' : 'Create document' ?></button>
            <?php if ($editing): ?>
                <a href="/admin.php" class="btn-link">Cancel</a>
            <?php endif ?>
        </div>
    </form>
</section>

<section class="card">
    <h2 class="card-title">Documents</h2>
    <?php if (empty($docs)): ?>
        <p class="empty">No documents yet.</p>
    <?php else: ?>
        <table class="data">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Title</th>
                    <th>Creator</th>
                    <th>Created</th>
                    <th>Publish At</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($docs as $d): ?>
                    <tr>
                        <td class="id">#<?= (int) $d['id'] ?></td>
                        <td><?= h($d['title']) ?></td>
                        <td><?= h($d['creator_name']) ?></td>
                        <td><time datetime="<?= h(str_replace(' ', 'T', $d['created_at']) . 'Z') ?>"><?= h($d['created_at']) ?></time></td>
                        <td><?php if ($d['publish_at']): ?><time datetime="<?= h(str_replace(' ', 'T', $d['publish_at']) . 'Z') ?>"><?= h($d['publish_at']) ?></time><?php else: ?><span class="muted">Immediate</span><?php endif ?></td>
                        <td>
                            <div class="row-actions">
                                <a href="/admin.php?doc=<?= (int) $d['id'] ?>#doc-form" class="btn-link">Edit</a>
                                <a href="/share.php?doc=<?= (int) $d['id'] ?>" class="btn-link">Share →</a>
                            </div>
                        </td>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
    <?php endif ?>
</section>

<script>
// Convert UTC datetime stored in data-utc back to local time for the datetime-local picker
const publishInput = document.getElementById('publish_at');
if (publishInput.dataset.utc) {
    const d = new Date(publishInput.dataset.utc);
    publishInput.value = new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
}

document.querySelectorAll('time[datetime]').forEach(function (el) {
    const d = new Date(el.dateTime);
    const date = d.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
    const time = d.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit', timeZoneName: 'short' });
    el.innerHTML = date + '<br><span class="time-line">' + time + '</span>';
});

document.querySelector('form').addEventListener('submit', function () {
    const input = document.getElementById('publish_at');
    if (!input.value) return;

    // datetime-local gives local time with no timezone info; convert to UTC before posting.
    // We can't set input.value directly — the browser rejects non-local formats and clears it.
    const hidden = document.createElement('input');
    hidden.type = 'hidden';
    hidden.name = 'publish_at';
    hidden.value = new Date(input.value).toISOString().slice(0, 19) + 'Z';
    this.appendChild(hidden);
    input.name = ''; // prevent the datetime-local field from also posting its value
});
</script>

<?php render_footer(); ?>
