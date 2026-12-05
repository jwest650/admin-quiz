<?php
/*
 * Author profiles for news posts (uquiz /news/?author=SLUG). Admins only.
 * Needs migrations/016_news_engagement.sql.
 *
 *   GET            list of authors, and the "new author" form
 *   GET  ?edit=ID  the form filled with that author
 *   POST action=save    id (0 = new), name, slug, role, bio, avatar_image (file),
 *                       remove_avatar, csrf_token
 *   POST action=delete  id, csrf_token. Their posts stay, without a profile
 *                       (news_posts.author_id becomes NULL; author_name still shows).
 *
 * Shares the CSRF token of news-posts.php.
 */
session_start();
if (!isset($_SESSION['username'])) {
    header('Location: index.php');
    exit;
}
require_once 'library/crud.php';
require_once 'library/news.php';
$db = new Database();
$db->connect();
$db->sql("SET NAMES 'utf8mb4'");
$conn = $db->getConnection();
news_init($conn);

$auth_username = $db->escapeString($_SESSION['username']);
$db->sql("SELECT role FROM authenticate WHERE auth_username = '$auth_username' LIMIT 1");
$auth = $db->getResult();
if (empty($auth) || $auth[0]['role'] !== 'admin') {
    http_response_code(403);
    exit('<center><h2>Access denied</h2></center>');
}
if (empty($_SESSION['news_posts_csrf'])) {
    $_SESSION['news_posts_csrf'] = bin2hex(random_bytes(32));
}

function news_authors_redirect($message, $type = 'success', $query = '')
{
    $_SESSION['news_authors_flash'] = array('message' => $message, 'type' => $type);
    header('Location: news-authors.php' . $query);
    exit;
}

function news_authors_unique_slug($conn, $slug, $id)
{
    $slug = substr($slug, 0, 130);
    $candidate = $slug;
    for ($n = 2; $n < 500; $n++) {
        if (!news_query($conn, 'SELECT id FROM news_authors WHERE slug = ? AND id <> ? LIMIT 1', 'si', array($candidate, (int) $id))) {
            return $candidate;
        }
        $candidate = $slug . '-' . $n;
    }
    return $slug . '-' . bin2hex(random_bytes(3));
}

function news_authors_delete_image($file)
{
    if ($file !== null && $file !== '' && basename($file) === $file && is_file(news_image_dir() . $file)) {
        @unlink(news_image_dir() . $file);
    }
}

$message = '';
$message_type = 'success';
if (!empty($_SESSION['news_authors_flash'])) {
    $message = $_SESSION['news_authors_flash']['message'];
    $message_type = $_SESSION['news_authors_flash']['type'];
    unset($_SESSION['news_authors_flash']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : '';
    if (!hash_equals($_SESSION['news_posts_csrf'], $csrf)) {
        news_authors_redirect('Your form expired. Refresh and try again.', 'danger');
    }
    $action = isset($_POST['action']) ? (string) $_POST['action'] : '';
    $id = filter_var(isset($_POST['id']) ? $_POST['id'] : 0, FILTER_VALIDATE_INT);
    $id = $id && $id > 0 ? (int) $id : 0;
    $existing = $id ? news_find_author($conn, $id) : null;
    if ($id && !$existing) {
        news_authors_redirect('That author no longer exists.', 'danger');
    }

    if ($action === 'delete') {
        $stmt = $conn->prepare('DELETE FROM news_authors WHERE id = ?');
        $stmt->bind_param('i', $id);
        $ok = $stmt->execute();
        $stmt->close();
        if ($ok) {
            news_authors_delete_image($existing['avatar_image']);
        }
        news_authors_redirect($ok ? 'Author deleted. Their posts now show the typed author name, or "The UQuiz Team".' : 'Unable to delete the author.', $ok ? 'success' : 'danger');
    }

    if ($action === 'save') {
        $back = $id ? '?edit=' . $id : '';
        $name = trim(isset($_POST['name']) ? (string) $_POST['name'] : '');
        $role = trim(isset($_POST['role']) ? (string) $_POST['role'] : '');
        $bio = trim(isset($_POST['bio']) ? (string) $_POST['bio'] : '');
        $slug_input = trim(isset($_POST['slug']) ? (string) $_POST['slug'] : '');
        if ($name === '' || strlen($name) > 120) news_authors_redirect('Enter a name up to 120 characters.', 'danger', $back);
        if (strlen($role) > 120) news_authors_redirect('Keep the role under 120 characters.', 'danger', $back);
        if (strlen($bio) > 600) news_authors_redirect('Keep the bio under 600 characters.', 'danger', $back);
        $slug = news_authors_unique_slug($conn, news_slugify($slug_input !== '' ? $slug_input : $name), $id);

        $avatar = $existing ? $existing['avatar_image'] : null;
        $old_avatar = null;
        $upload = isset($_FILES['avatar_image']) ? $_FILES['avatar_image'] : null;
        if ($upload && $upload['error'] !== UPLOAD_ERR_NO_FILE) {
            $stored = news_store_image($upload, 2 * 1024 * 1024);
            if (isset($stored['error'])) {
                news_authors_redirect('Photo: ' . $stored['error'], 'danger', $back);
            }
            $old_avatar = $avatar;
            $avatar = $stored['file'];
        } elseif (!empty($_POST['remove_avatar'])) {
            $old_avatar = $avatar;
            $avatar = null;
        }
        $role = $role === '' ? null : $role;
        $bio = $bio === '' ? null : $bio;

        if ($existing) {
            $stmt = $conn->prepare('UPDATE news_authors SET name = ?, slug = ?, role = ?, bio = ?, avatar_image = ? WHERE id = ?');
            $stmt->bind_param('sssssi', $name, $slug, $role, $bio, $avatar, $id);
        } else {
            $stmt = $conn->prepare('INSERT INTO news_authors (name, slug, role, bio, avatar_image) VALUES (?, ?, ?, ?, ?)');
            $stmt->bind_param('sssss', $name, $slug, $role, $bio, $avatar);
        }
        $ok = $stmt->execute();
        $saved_id = $existing ? $id : (int) $conn->insert_id;
        $stmt->close();
        if (!$ok) {
            if ($avatar !== ($existing ? $existing['avatar_image'] : null)) {
                news_authors_delete_image($avatar);
            }
            news_authors_redirect('Unable to save the author.', 'danger', $back);
        }
        news_authors_delete_image($old_avatar);
        news_authors_redirect('Author saved.', 'success', '?edit=' . $saved_id);
    }
    news_authors_redirect('Unknown action.', 'danger');
}

$editing = null;
if (isset($_GET['edit'])) {
    $edit_id = filter_var($_GET['edit'], FILTER_VALIDATE_INT);
    $editing = $edit_id ? news_find_author($conn, $edit_id) : null;
    if (!$editing) {
        $message = 'That author was not found.';
        $message_type = 'danger';
    }
}
$form = $editing ? $editing : array('id' => 0, 'name' => '', 'slug' => '', 'role' => '', 'bio' => '', 'avatar_image' => null);
$authors = news_authors($conn);
$site_url = news_site_url();
$csrf_field = '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($_SESSION['news_posts_csrf'], ENT_QUOTES, 'UTF-8') . '">';
function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>News Authors | Admin</title>
    <?php include 'include-css.php'; ?>
    <style>
        .news-author-photo { width: 48px; height: 48px; border-radius: 50%; object-fit: cover; display: inline-flex; align-items: center; justify-content: center; background: #6b2fa0; color: #fff; font-weight: bold; }
        .news-author-photo--lg { width: 96px; height: 96px; font-size: 28px; margin-bottom: 8px; }
        .news-table td { vertical-align: middle !important; }
    </style>
</head>
<body class="nav-md">
<div class="container body"><div class="main_container">
<?php include 'sidebar.php'; ?>
<div class="right_col" role="main"><div class="row"><div class="col-md-12">

<div class="x_panel">
    <div class="x_title">
        <h2><?= $editing ? 'Edit author' : 'New author' ?> <small>Shown on posts and on the author page at /news</small></h2>
        <div class="pull-right">
            <?php if ($editing) : ?><a href="news-authors.php" class="btn btn-default btn-sm">+ New author</a><?php endif; ?>
            <a href="news-posts.php" class="btn btn-default btn-sm">Back to posts</a>
        </div>
        <div class="clearfix"></div>
    </div>
    <div class="x_content">
        <?php if ($message) : ?><div class="alert alert-<?= e($message_type) ?>"><?= e($message) ?></div><?php endif; ?>
        <form method="post" enctype="multipart/form-data">
            <?= $csrf_field ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= (int) $form['id'] ?>">
            <div class="row">
                <div class="col-md-8">
                    <div class="form-group">
                        <label for="name">Name</label>
                        <input class="form-control" id="name" name="name" maxlength="120" required value="<?= e($form['name']) ?>">
                    </div>
                    <div class="form-group">
                        <label for="role">Role <small>(optional, e.g. "Maths teacher, Accra")</small></label>
                        <input class="form-control" id="role" name="role" maxlength="120" value="<?= e($form['role']) ?>">
                    </div>
                    <div class="form-group">
                        <label for="bio">Short bio <small>(optional, up to 600 characters)</small></label>
                        <textarea class="form-control" id="bio" name="bio" maxlength="600" rows="4"><?= e($form['bio']) ?></textarea>
                    </div>
                    <div class="form-group">
                        <label for="slug">Web address</label>
                        <div class="input-group">
                            <span class="input-group-addon">/news/?author=</span>
                            <input class="form-control" id="slug" name="slug" maxlength="130" pattern="[a-z0-9\-]*" value="<?= e($form['slug']) ?>" placeholder="made from the name when empty">
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="form-group">
                        <label for="avatar_image">Photo <small>(square works best, under 2 MB)</small></label><br>
                        <?php if (!empty($form['avatar_image'])) : ?>
                            <img class="news-author-photo news-author-photo--lg" src="images/news/<?= e(rawurlencode($form['avatar_image'])) ?>" alt="">
                            <div class="checkbox"><label><input type="checkbox" name="remove_avatar" value="1"> Remove photo</label></div>
                        <?php endif; ?>
                        <input type="file" id="avatar_image" name="avatar_image" accept="image/jpeg,image/png,image/gif,image/webp">
                    </div>
                    <button type="submit" class="btn btn-success">Save author</button>
                    <?php if ($editing) : ?>
                        <a class="btn btn-default" href="<?= e($site_url . 'news/?author=' . rawurlencode($form['slug'])) ?>" target="_blank" rel="noopener">View page <i class="fas fa-external-link-alt"></i></a>
                    <?php endif; ?>
                </div>
            </div>
        </form>
    </div>
</div>

<div class="x_panel">
    <div class="x_title"><h2>Authors <small><?= count($authors) ?></small></h2><div class="clearfix"></div></div>
    <div class="x_content">
        <table class="table table-striped news-table">
            <thead><tr><th style="width:64px"></th><th>Name</th><th>Role</th><th>Published posts</th><th style="width:150px"></th></tr></thead>
            <tbody>
            <?php if (!$authors) : ?><tr><td colspan="5">No authors yet. Add the first one above.</td></tr><?php endif; ?>
            <?php foreach ($authors as $author) : ?>
                <tr>
                    <td>
                        <?php if ($author['avatar_image']) : ?>
                            <img class="news-author-photo" src="images/news/<?= e(rawurlencode($author['avatar_image'])) ?>" alt="">
                        <?php else : ?>
                            <span class="news-author-photo"><?= e(strtoupper(substr($author['name'], 0, 1))) ?></span>
                        <?php endif; ?>
                    </td>
                    <td><strong><?= e($author['name']) ?></strong><br><small class="text-muted"><?= e($author['slug']) ?></small></td>
                    <td><?= e($author['role']) ?></td>
                    <td><?= (int) $author['post_count'] ?></td>
                    <td>
                        <a class="btn btn-primary btn-xs" href="news-authors.php?edit=<?= (int) $author['id'] ?>">Edit</a>
                        <form method="post" style="display:inline" onsubmit="return confirm('Delete this author? Their posts stay, without the profile.')">
                            <?= $csrf_field ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= (int) $author['id'] ?>">
                            <button class="btn btn-danger btn-xs">Delete</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

</div></div></div>
<?php include 'footer.php'; ?>
</div></div>
</body>
</html>
