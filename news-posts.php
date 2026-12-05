<?php
/*
 * News / blog posts for the public uquiz page at /news (uquiz/news/index.php).
 * Admins only. Needs migrations/015_news_posts.sql.
 *
 *   GET            list of posts, and the "new post" form
 *   GET  ?edit=ID  the form filled with that post
 *   POST action=save    id (0 = new), title, slug, category, excerpt, content,
 *                       author_id (profile, 0 = none), author_name (typed fallback),
 *                       tags (comma separated), status, publish_at, is_featured,
 *                       cover_image (file), remove_cover, csrf_token
 *   POST action=delete  id, csrf_token
 *
 * Images inside the body are uploaded by the editor to news-upload-image.php.
 *
 * Publishing: a post saved as "published" is public from publish_at. Empty
 * publish_at means "now" the first time, and keeps the existing time after that;
 * a future time schedules the post. publish_at is typed in the panel's timezone
 * and stored as UTC (see library/news.php). Only one post is featured at a time.
 *
 * Drafts and scheduled posts get a signed preview link to the public page.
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

$categories = news_categories();
$site_url = news_site_url();

function news_admin_redirect($message, $type = 'success', $query = '')
{
    $_SESSION['news_posts_flash'] = array('message' => $message, 'type' => $type);
    header('Location: news-posts.php' . $query);
    exit;
}

function news_admin_post($conn, $id)
{
    $rows = news_query($conn, 'SELECT * FROM news_posts WHERE id = ? LIMIT 1', 'i', array((int) $id));
    return $rows ? $rows[0] : null;
}

/* $slug, or $slug-2, $slug-3 ... whichever no other post uses. */
function news_admin_unique_slug($conn, $slug, $id)
{
    $candidate = $slug;
    for ($n = 2; $n < 500; $n++) {
        if (!news_query($conn, 'SELECT id FROM news_posts WHERE slug = ? AND id <> ? LIMIT 1', 'si', array($candidate, (int) $id))) {
            return $candidate;
        }
        $candidate = substr($slug, 0, 200) . '-' . $n;
    }
    return $slug . '-' . bin2hex(random_bytes(3));
}

function news_admin_delete_image($file)
{
    if ($file !== null && $file !== '' && basename($file) === $file && is_file(news_image_dir() . $file)) {
        @unlink(news_image_dir() . $file);
    }
}

$message = '';
$message_type = 'success';
if (!empty($_SESSION['news_posts_flash'])) {
    $message = $_SESSION['news_posts_flash']['message'];
    $message_type = $_SESSION['news_posts_flash']['type'];
    unset($_SESSION['news_posts_flash']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : '';
    if (!hash_equals($_SESSION['news_posts_csrf'], $csrf)) {
        news_admin_redirect('Your form expired. Refresh and try again.', 'danger');
    }
    $action = isset($_POST['action']) ? (string) $_POST['action'] : '';
    $id = filter_var(isset($_POST['id']) ? $_POST['id'] : 0, FILTER_VALIDATE_INT);
    $id = $id && $id > 0 ? (int) $id : 0;

    if ($action === 'delete') {
        $post = $id ? news_admin_post($conn, $id) : null;
        if (!$post) {
            news_admin_redirect('That post no longer exists.', 'danger');
        }
        $stmt = $conn->prepare('DELETE FROM news_posts WHERE id = ?');
        $stmt->bind_param('i', $id);
        $ok = $stmt->execute();
        $stmt->close();
        if ($ok) {
            news_admin_delete_image($post['cover_image']);
        }
        news_admin_redirect($ok ? 'Post deleted.' : 'Unable to delete the post.', $ok ? 'success' : 'danger');
    }

    if ($action === 'save') {
        $existing = $id ? news_admin_post($conn, $id) : null;
        if ($id && !$existing) {
            news_admin_redirect('That post no longer exists.', 'danger');
        }
        $back = $id ? '?edit=' . $id : '';

        $title = trim(isset($_POST['title']) ? (string) $_POST['title'] : '');
        $slug = news_slugify(trim(isset($_POST['slug']) ? (string) $_POST['slug'] : '') !== '' ? $_POST['slug'] : $title);
        $category = isset($_POST['category']) ? (string) $_POST['category'] : '';
        $excerpt = trim(isset($_POST['excerpt']) ? (string) $_POST['excerpt'] : '');
        $content = trim(isset($_POST['content']) ? (string) $_POST['content'] : '');
        $author = trim(isset($_POST['author_name']) ? (string) $_POST['author_name'] : '');
        $status = isset($_POST['status']) && $_POST['status'] === 'published' ? 'published' : 'draft';
        $featured = !empty($_POST['is_featured']) ? 1 : 0;
        $publish_input = trim(isset($_POST['publish_at']) ? (string) $_POST['publish_at'] : '');
        $publish_at = news_to_utc($publish_input);
        if ($publish_input !== '' && $publish_at === null) news_admin_redirect('Enter the publish date and time again.', 'danger', $back);

        if ($title === '' || strlen($title) > 200) news_admin_redirect('Enter a title up to 200 characters.', 'danger', $back);
        if (!isset($categories[$category])) news_admin_redirect('Pick a category.', 'danger', $back);
        if (strlen($excerpt) > 400) news_admin_redirect('Keep the excerpt under 400 characters.', 'danger', $back);
        if (strlen($author) > 120) news_admin_redirect('Keep the author name under 120 characters.', 'danger', $back);
        $author_id = filter_var(isset($_POST['author_id']) ? $_POST['author_id'] : 0, FILTER_VALIDATE_INT);
        $author_id = $author_id && $author_id > 0 ? (int) $author_id : null;
        if ($author_id !== null && !news_find_author($conn, $author_id)) news_admin_redirect('That author profile no longer exists.', 'danger', $back);
        $tags = news_parse_tags(isset($_POST['tags']) ? (string) $_POST['tags'] : '');
        if (trim(strip_tags($content, '<img><iframe><video>')) === '') news_admin_redirect('Write the post body.', 'danger', $back);
        $slug = news_admin_unique_slug($conn, $slug, $id);

        // Cover image: keep, replace or remove.
        $cover = $existing ? $existing['cover_image'] : null;
        $old_cover_to_delete = null;
        $upload = isset($_FILES['cover_image']) ? $_FILES['cover_image'] : null;
        if ($upload && $upload['error'] !== UPLOAD_ERR_NO_FILE) {
            $stored = news_store_image($upload);
            if (isset($stored['error'])) {
                news_admin_redirect('Cover image: ' . $stored['error'], 'danger', $back);
            }
            $old_cover_to_delete = $cover;
            $cover = $stored['file'];
        } elseif (!empty($_POST['remove_cover'])) {
            $old_cover_to_delete = $cover;
            $cover = null;
        }

        $created_by = (string) $_SESSION['username'];
        if ($existing) {
            $stmt = $conn->prepare("UPDATE news_posts SET title = ?, slug = ?, category = ?, excerpt = ?, content = ?, cover_image = ?,
                author_name = ?, author_id = ?, status = ?, is_featured = ?,
                published_at = COALESCE(?, published_at, CASE WHEN ? = 'published' THEN NOW() END)
                WHERE id = ?");
            $stmt->bind_param('sssssssisissi', $title, $slug, $category, $excerpt, $content, $cover, $author, $author_id, $status, $featured, $publish_at, $status, $id);
        } else {
            $stmt = $conn->prepare("INSERT INTO news_posts (title, slug, category, excerpt, content, cover_image, author_name, author_id, status, is_featured, published_at, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, COALESCE(?, CASE WHEN ? = 'published' THEN NOW() END), ?)");
            $stmt->bind_param('sssssssisisss', $title, $slug, $category, $excerpt, $content, $cover, $author, $author_id, $status, $featured, $publish_at, $status, $created_by);
        }
        $ok = $stmt->execute();
        $saved_id = $existing ? $id : (int) $conn->insert_id;
        $stmt->close();

        if (!$ok) {
            if ($cover !== null && $cover !== ($existing ? $existing['cover_image'] : null)) {
                news_admin_delete_image($cover);
            }
            news_admin_redirect('Unable to save the post.', 'danger', $back);
        }
        news_admin_delete_image($old_cover_to_delete);
        news_save_post_tags($conn, $saved_id, $tags);
        if ($featured) {
            $stmt = $conn->prepare('UPDATE news_posts SET is_featured = 0 WHERE id <> ?');
            $stmt->bind_param('i', $saved_id);
            $stmt->execute();
            $stmt->close();
        }
        $saved = news_admin_post($conn, $saved_id);
        if ($status !== 'published') {
            $done = 'Draft saved. Use Preview to see it on the site.';
        } elseif ($saved && !news_is_live($saved)) {
            $done = 'Post scheduled for ' . news_format_date($saved['published_at'], 'F j, Y \\a\\t g:i A') . ' (' . news_timezone()->getName() . ').';
        } else {
            $done = 'Post saved and published.';
        }
        news_admin_redirect($done, 'success', '?edit=' . $saved_id);
    }

    news_admin_redirect('Unknown action.', 'danger');
}

$editing = null;
if (isset($_GET['edit'])) {
    $edit_id = filter_var($_GET['edit'], FILTER_VALIDATE_INT);
    $editing = $edit_id ? news_admin_post($conn, $edit_id) : null;
    if (!$editing) {
        $message = 'That post was not found.';
        $message_type = 'danger';
    }
}
$form = $editing ? $editing : array(
    'id' => 0, 'title' => '', 'slug' => '', 'category' => 'announcements', 'excerpt' => '', 'content' => '',
    'cover_image' => null, 'author_name' => '', 'author_id' => null, 'status' => 'draft', 'is_featured' => 0, 'published_at' => null,
);
$form_tags = $editing ? implode(', ', array_map(function ($tag) { return $tag['name']; }, news_post_tags($conn, $editing['id']))) : '';
$authors = news_authors($conn);
$all_tags = news_query($conn, 'SELECT name FROM news_tags ORDER BY name LIMIT 60');
$posts = news_query($conn, 'SELECT id, title, slug, category, status, is_featured, view_count, published_at, updated_at FROM news_posts ORDER BY COALESCE(published_at, created_at) DESC, id DESC');

$csrf_field = '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($_SESSION['news_posts_csrf'], ENT_QUOTES, 'UTF-8') . '">';
function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
/* array(label, bootstrap colour) for a post's state. */
function news_admin_state($post)
{
    if ($post['status'] !== 'published') return array('Draft', 'default');
    return news_is_live($post) ? array('Published', 'success') : array('Scheduled', 'info');
}
/* Link to the post on the public site: the live page, or a signed preview. */
function news_admin_site_link($site_url, $post)
{
    if (news_is_live($post)) return $site_url . 'news/?slug=' . rawurlencode($post['slug']);
    $query = news_preview_query($post['id']);
    return $query === '' ? '' : $site_url . 'news/?' . $query;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>News &amp; Blog | Admin</title>
    <?php include 'include-css.php'; ?>
    <style>
        .news-cover-preview { max-width: 240px; border-radius: 8px; display: block; margin-bottom: 8px; }
        .news-table td { vertical-align: middle !important; }
        .news-tag-suggest a { display: inline-block; padding: 1px 8px; margin: 2px 0; border-radius: 10px; background: #eef1f6; color: #34495e; }
        .news-tag-suggest a:hover { background: #d9dee8; text-decoration: none; }
    </style>
</head>
<body class="nav-md">
<div class="container body"><div class="main_container">
<?php include 'sidebar.php'; ?>
<div class="right_col" role="main"><div class="row"><div class="col-md-12">

<div class="x_panel">
    <div class="x_title">
        <h2><?= $editing ? 'Edit post' : 'New post' ?> <small>Shown on the website at /news</small></h2>
        <?php if ($editing) : ?><a href="news-posts.php" class="btn btn-default btn-sm pull-right">+ New post</a><?php endif; ?>
        <div class="clearfix"></div>
    </div>
    <div class="x_content">
        <?php if ($message) : ?><div class="alert alert-<?= e($message_type) ?>"><?= e($message) ?></div><?php endif; ?>
        <form method="post" enctype="multipart/form-data" id="news_form">
            <?= $csrf_field ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= (int) $form['id'] ?>">
            <div class="row">
                <div class="col-md-8">
                    <div class="form-group">
                        <label for="title">Title</label>
                        <input class="form-control" id="title" name="title" maxlength="200" required value="<?= e($form['title']) ?>">
                    </div>
                    <div class="form-group">
                        <label for="slug">Web address</label>
                        <div class="input-group">
                            <span class="input-group-addon">/news/?slug=</span>
                            <input class="form-control" id="slug" name="slug" maxlength="200" pattern="[a-z0-9\-]*" value="<?= e($form['slug']) ?>" placeholder="made from the title when empty">
                        </div>
                    </div>
                    <div class="form-group">
                        <label for="excerpt">Excerpt <small>(shown on cards; optional)</small></label>
                        <textarea class="form-control" id="excerpt" name="excerpt" maxlength="400" rows="2"><?= e($form['excerpt']) ?></textarea>
                    </div>
                    <div class="form-group">
                        <label for="content">Body</label>
                        <textarea id="content" name="content"><?= e($form['content']) ?></textarea>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="form-group">
                        <label for="status">Status</label>
                        <select class="form-control" id="status" name="status">
                            <option value="draft"<?= $form['status'] === 'draft' ? ' selected' : '' ?>>Draft (hidden)</option>
                            <option value="published"<?= $form['status'] === 'published' ? ' selected' : '' ?>>Published</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="publish_at">Publish date &amp; time</label>
                        <input class="form-control" type="datetime-local" id="publish_at" name="publish_at" value="<?= e(news_format_date($form['published_at'], 'Y-m-d\\TH:i')) ?>">
                        <p class="help-block">Empty: publish now. A future time schedules the post. Times are in <?= e(news_timezone()->getName()) ?>.</p>
                    </div>
                    <div class="form-group">
                        <label for="category">Category</label>
                        <select class="form-control" id="category" name="category" required>
                            <?php foreach ($categories as $key => $label) : ?>
                                <option value="<?= e($key) ?>"<?= $form['category'] === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="author_id">Author</label>
                        <select class="form-control" id="author_id" name="author_id">
                            <option value="0">No profile (use the name below)</option>
                            <?php foreach ($authors as $profile) : ?>
                                <option value="<?= (int) $profile['id'] ?>"<?= (int) $form['author_id'] === (int) $profile['id'] ? ' selected' : '' ?>><?= e($profile['name']) ?><?= $profile['role'] ? ' — ' . e($profile['role']) : '' ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input class="form-control" id="author_name" name="author_name" maxlength="120" value="<?= e($form['author_name']) ?>" placeholder="Name when no profile, e.g. The UQuiz Team" style="margin-top:6px">
                        <p class="help-block">A profile adds a photo, bio and author page. <a href="news-authors.php">Manage authors</a></p>
                    </div>
                    <div class="form-group">
                        <label for="tags">Tags <small>(comma separated, up to 10)</small></label>
                        <input class="form-control" id="tags" name="tags" maxlength="500" value="<?= e($form_tags) ?>" placeholder="e.g. assessment, maths, primary">
                        <?php if ($all_tags) : ?>
                            <p class="help-block news-tag-suggest">Existing:
                                <?php foreach ($all_tags as $existing_tag) : ?><a href="#" data-tag="<?= e($existing_tag['name']) ?>"><?= e($existing_tag['name']) ?></a> <?php endforeach; ?>
                            </p>
                        <?php endif; ?>
                    </div>
                    <div class="checkbox">
                        <label><input type="checkbox" name="is_featured" value="1"<?= (int) $form['is_featured'] ? ' checked' : '' ?>> Feature at the top of /news</label>
                    </div>
                    <div class="form-group">
                        <label for="cover_image">Cover image <small>(JPG, PNG, GIF or WebP, under 4 MB; 16:9 looks best)</small></label>
                        <?php if (!empty($form['cover_image'])) : ?>
                            <img class="news-cover-preview" src="images/news/<?= e(rawurlencode($form['cover_image'])) ?>" alt="">
                            <div class="checkbox"><label><input type="checkbox" name="remove_cover" value="1"> Remove cover image</label></div>
                        <?php endif; ?>
                        <input type="file" id="cover_image" name="cover_image" accept="image/jpeg,image/png,image/gif,image/webp">
                    </div>
                    <button type="submit" class="btn btn-success">Save post</button>
                    <?php if ($editing) : $link = news_admin_site_link($site_url, $form); $state = news_admin_state($form); ?>
                        <?php if ($link !== '') : ?>
                            <a class="btn btn-default" href="<?= e($link) ?>" target="_blank" rel="noopener"><?= $state[0] === 'Published' ? 'View on site' : 'Preview' ?> <i class="fas fa-external-link-alt"></i></a>
                        <?php endif; ?>
                        <p class="help-block" style="margin-top:10px">
                            <span class="label label-<?= e($state[1]) ?>"><?= e($state[0]) ?></span>
                            <?php if ($state[0] === 'Scheduled') : ?> goes live <?= e(news_format_date($form['published_at'], 'F j, Y g:i A')) ?><?php endif; ?>
                            <?php if ($state[0] !== 'Published') : ?><br>Save first, then Preview shows your latest changes. Preview links work for 2 days.<?php endif; ?>
                        </p>
                    <?php endif; ?>
                </div>
            </div>
        </form>
    </div>
</div>

<div class="x_panel">
    <div class="x_title"><h2>All posts <small><?= count($posts) ?></small></h2><div class="clearfix"></div></div>
    <div class="x_content">
        <table class="table table-striped news-table">
            <thead><tr><th>Title</th><th>Category</th><th>Status</th><th>Published</th><th>Views</th><th>Updated</th><th style="width:200px"></th></tr></thead>
            <tbody>
            <?php if (!$posts) : ?><tr><td colspan="7">No posts yet. Write the first one above.</td></tr><?php endif; ?>
            <?php foreach ($posts as $post) : ?>
                <tr>
                    <td><strong><?= e($post['title']) ?></strong><?php if ((int) $post['is_featured']) : ?> <span class="label label-warning">Featured</span><?php endif; ?><br><small class="text-muted"><?= e($post['slug']) ?></small></td>
                    <td><?= e(news_category_label($post['category'])) ?></td>
                    <?php $state = news_admin_state($post); $link = news_admin_site_link($site_url, $post); ?>
                    <td><span class="label label-<?= e($state[1]) ?>"><?= e($state[0]) ?></span></td>
                    <td><?= e($post['published_at'] ? news_format_date($post['published_at']) : '—') ?></td>
                    <td><?= number_format((int) $post['view_count']) ?></td>
                    <td><?= e(news_format_date($post['updated_at'])) ?></td>
                    <td>
                        <a class="btn btn-primary btn-xs" href="news-posts.php?edit=<?= (int) $post['id'] ?>">Edit</a>
                        <?php if ($link !== '') : ?><a class="btn btn-default btn-xs" href="<?= e($link) ?>" target="_blank" rel="noopener"><?= $state[0] === 'Published' ? 'View' : 'Preview' ?></a><?php endif; ?>
                        <form method="post" style="display:inline" onsubmit="return confirm('Delete this post? This cannot be undone.')">
                            <?= $csrf_field ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= (int) $post['id'] ?>">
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
<script>
    /* Sends an image picked or pasted in the editor to news-upload-image.php; resolves with its public URL. */
    function newsUploadImage(blobInfo) {
        var data = new FormData();
        data.append('image', blobInfo.blob(), blobInfo.filename());
        data.append('csrf_token', <?= json_encode($_SESSION['news_posts_csrf']) ?>);
        return fetch('news-upload-image.php', { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (response) { return response.json(); })
            .then(function (result) {
                if (!result || !result.location) throw new Error((result && result.error) || 'Upload failed.');
                return result.location;
            });
    }
    tinymce.init({
        selector: '#content',
        height: 560,
        menubar: false,
        plugins: 'lists link image table code',
        toolbar: 'undo redo | blocks | bold italic underline | bullist numlist blockquote | link image table | alignleft aligncenter alignright | removeformat code',
        image_title: true,
        automatic_uploads: true,
        file_picker_types: 'image',
        images_file_types: 'jpg,jpeg,png,gif,webp',
        // Keep full image URLs: the post is shown on the uquiz site, not here.
        convert_urls: false,
        relative_urls: false,
        remove_script_host: false,
        // TinyMCE 7 expects a promise; 4.x passes success / failure callbacks.
        images_upload_handler: function (blobInfo, success, failure) {
            var upload = newsUploadImage(blobInfo);
            if (tinymce.majorVersion < 6 && typeof failure === 'function') {
                upload.then(success, function (error) { failure(error.message); });
                return;
            }
            return upload.catch(function (error) { throw { message: error.message, remove: true }; });
        },
        setup: function (editor) {
            editor.on('change keyup', function () { editor.save(); });
        }
    });
    /* Clicking an existing tag adds it to the tags field (once). */
    document.querySelectorAll('.news-tag-suggest a').forEach(function (link) {
        link.addEventListener('click', function (event) {
            event.preventDefault();
            var input = document.getElementById('tags');
            var tags = input.value.split(',').map(function (t) { return t.trim(); }).filter(Boolean);
            var name = link.getAttribute('data-tag');
            if (tags.map(function (t) { return t.toLowerCase(); }).indexOf(name.toLowerCase()) === -1) tags.push(name);
            input.value = tags.join(', ');
        });
    });
    document.getElementById('news_form').addEventListener('submit', function () {
        if (window.tinymce) { tinymce.triggerSave(); }
    });
</script>
</body>
</html>
