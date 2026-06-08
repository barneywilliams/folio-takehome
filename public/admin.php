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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete') {
    $deleteId = (int) ($_POST['doc_id'] ?? 0);
    delete_document($deleteId);
    $q = trim($_POST['q'] ?? '');
    header('Location: /admin.php?deleted=' . $deleteId . ($q !== '' ? '&q=' . urlencode($q) : ''));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title = trim($_POST['title'] ?? '');
    $body = trim($_POST['body'] ?? '');

    $publish_at = trim($_POST['publish_at'] ?? '');
    $publish_at = $publish_at !== '' ? gmdate('Y-m-d H:i:s', strtotime($publish_at)) : null;

    $slug = trim($_POST['slug'] ?? '');

    if ($title === '' || $body === '') {
        $error = 'Title and body are required.';
    } elseif (strlen($slug) > 30) {
        $error = 'Slug must be 30 characters or fewer.';
    } elseif ($slug !== '' && !preg_match('/^[a-zA-Z0-9_-]+$/', $slug)) {
        $error = 'Slug may only contain letters, numbers, hyphens, and underscores.';
    } elseif ($editing) {
        $slug = $slug !== '' ? unique_slug($slug, $editing['id']) : null;

        $stmt = db()->prepare('
            UPDATE documents SET title = ?, body = ?, publish_at = ?, slug = ? WHERE id = ?
        ');
        $stmt->execute([$title, $body, $publish_at, $slug, $editing['id']]);

        audit_log('update', 'document', $editing['id'], ['title' => $title, 'publish_at' => $publish_at, 'slug' => $slug]);

        $q = trim($_POST['q'] ?? '');
        header('Location: /admin.php?updated=' . $editing['id'] . ($q !== '' ? '&q=' . urlencode($q) : ''));
        exit;
    } else {
        $slug = $slug !== '' ? unique_slug($slug) : null;

        $stmt = db()->prepare('
            INSERT INTO documents (title, body, created_by, publish_at, slug)
            VALUES (?, ?, ?, ?, ?)
        ');
        $stmt->execute([$title, $body, $staff['id'], $publish_at, $slug]);
        $docId = (int) db()->lastInsertId();

        audit_log('create', 'document', $docId, ['title' => $title, 'publish_at' => $publish_at, 'slug' => $slug]);

        header('Location: /admin.php?created=' . $docId);
        exit;
    }
}

// Form field values: posted values on error, loaded doc on edit, blank on create
$formTitle    = $_POST['title'] ?? $editing['title'] ?? '';
$formBody     = $_POST['body']  ?? $editing['body']  ?? '';
$formSlug     = $_POST['slug']  ?? $editing['slug']  ?? '';
// publish_at for the form: use the posted UTC string (on error) or the stored UTC value (on edit load)
$formPublishAtUtc = $_POST['publish_at'] ?? $editing['publish_at'] ?? null;
if ($formPublishAtUtc !== null) {
    $formPublishAtUtc = str_replace(' ', 'T', $formPublishAtUtc) . 'Z';
}

$search = trim($_GET['q'] ?? '');
if ($search !== '') {
    $like = '%' . $search . '%';
    $stmt = db()->prepare('
        SELECT d.*, s.name AS creator_name
        FROM documents d
        JOIN staff s ON s.id = d.created_by
        WHERE d.title LIKE ? OR d.slug LIKE ?
        ORDER BY d.created_at DESC
    ');
    $stmt->execute([$like, $like]);
    $docs = $stmt->fetchAll();
} else {
    $docs = db()->query('
        SELECT d.*, s.name AS creator_name
        FROM documents d
        JOIN staff s ON s.id = d.created_by
        ORDER BY d.created_at DESC
    ')->fetchAll();
}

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

<?php if (!empty($_GET['deleted'])): ?>
    <div class="banner banner-success">Document #<?= (int) $_GET['deleted'] ?> deleted.</div>
<?php endif ?>

<?php if ($error): ?>
    <div class="banner banner-error"><?= h($error) ?></div>
<?php endif ?>

<section class="card" id="doc-form">
    <h2 class="card-title"><?= $editing ? 'Edit document #' . (int) $editing['id'] : 'New document' ?></h2>
    <form method="post">
        <?php if ($editing): ?>
            <input type="hidden" name="doc_id" value="<?= (int) $editing['id'] ?>">
            <input type="hidden" name="q" value="<?= h($search) ?>">
        <?php endif ?>
        <div class="form-field">
            <label for="title">Title</label>
            <input type="text" id="title" name="title" value="<?= h($formTitle) ?>" required>
        </div>
        <div class="form-field">
            <label for="slug">Slug <span class="field-hint">(alphanumeric, hyphens, underscores — max 30 characters)</span></label>
            <input type="text" id="slug" name="slug" value="<?= h($formSlug) ?>"
                   pattern="[a-zA-Z0-9_-]+" maxlength="30"
                   placeholder="Leave blank to disable public link">
            <p class="field-warning">A document with a slug can be shared via a public link — anyone with the link can view it, no login required.</p>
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

    <form method="get" action="/admin.php" class="search-form">
        <input type="search" name="q" value="<?= h($search) ?>" placeholder="Search by title or slug…" class="search-input">
        <button type="submit" class="btn btn-secondary">Search</button>
        <?php if ($search !== ''): ?>
            <a href="/admin.php" class="btn-link">Clear</a>
        <?php endif ?>
    </form>

    <?php if ($search !== '' && empty($docs)): ?>
        <p class="empty">No documents match "<?= h($search) ?>".</p>
    <?php elseif (empty($docs)): ?>
        <p class="empty">No documents yet.</p>
    <?php else: ?>
        <table class="data">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Title</th>
                    <th>Slug</th>
                    <th>Creator</th>
                    <th>Publish At</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($docs as $d): ?>
                    <tr>
                        <td class="id">#<?= (int) $d['id'] ?></td>
                        <td title="<?= h($d['title']) ?>"><?= h(mb_strlen($d['title']) > 30 ? mb_substr($d['title'], 0, 30) . '…' : $d['title']) ?></td>
                        <td class="slug"><?php if ($d['slug']): ?><a href="/view.php?slug=<?= urlencode($d['slug']) ?>"><?= h($d['slug']) ?></a><?php endif ?></td>
                        <td><?= h($d['creator_name']) ?></td>
                        <td><?php if ($d['publish_at']): ?><time datetime="<?= h(str_replace(' ', 'T', $d['publish_at']) . 'Z') ?>"><?= h($d['publish_at']) ?></time><?php else: ?><span class="muted">Immediate</span><?php endif ?></td>
                        <td>
                            <div class="row-actions">
                                <a href="/admin.php?doc=<?= (int) $d['id'] ?><?= $search !== '' ? '&q=' . urlencode($search) : '' ?>#doc-form" class="btn-link">Edit</a>
                                <a href="/share.php?doc=<?= (int) $d['id'] ?>" class="btn-link">Share →</a>
                                <form method="post" style="display:inline">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="doc_id" value="<?= (int) $d['id'] ?>">
                                    <input type="hidden" name="q" value="<?= h($search) ?>">
                                    <button type="submit" class="btn-link btn-link-danger"
                                            onclick="return confirm('Delete "<?= h(addslashes($d['title'])) ?>"? This will also remove all share links.')">Delete</button>
                                </form>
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

// Strip invalid characters as the user types into the slug field
const slugInput = document.getElementById('slug');
slugInput.addEventListener('input', function () {
    const pos = this.selectionStart;
    const cleaned = this.value.replace(new RegExp('[^a-zA-Z0-9_\\-]', 'g'), '');
    const removed = this.value.length - cleaned.length;
    this.value = cleaned;
    this.setSelectionRange(pos - removed, pos - removed);
});

document.querySelectorAll('time[datetime]').forEach(function (el) {
    const d = new Date(el.dateTime);
    const date = d.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
    const time = d.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit', timeZoneName: 'short' });
    el.innerHTML = date + '<br><span class="time-line">' + time + '</span>';
});

document.querySelector('#doc-form form').addEventListener('submit', function () {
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
