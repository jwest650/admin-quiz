<?php
/*
 * Newsletter subscribers from the uquiz /news pages (news/subscribe.php). Admins only.
 * Needs migrations/016_news_engagement.sql.
 *
 *   GET   ?status=subscribed|pending|unsubscribed&q=TEXT&page=N   the list
 *   GET   ?export=csv[&status=...]   download as CSV (default: subscribed only)
 *   POST  action=delete, id, csrf_token   removes the address completely
 *
 * pending      signed up, confirmation email sent, link not clicked yet
 * subscribed   confirmed (or signed up while no mail server was configured)
 * unsubscribed clicked the unsubscribe link; keep it so they are not mailed again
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

$statuses = array('subscribed' => 'Subscribed', 'pending' => 'Waiting for confirmation', 'unsubscribed' => 'Unsubscribed');
$status = isset($_GET['status']) && isset($statuses[$_GET['status']]) ? (string) $_GET['status'] : '';
$search = trim(isset($_GET['q']) ? (string) $_GET['q'] : '');
$per_page = 50;

$message = '';
$message_type = 'success';
if (!empty($_SESSION['news_subscribers_flash'])) {
    $message = $_SESSION['news_subscribers_flash']['message'];
    $message_type = $_SESSION['news_subscribers_flash']['type'];
    unset($_SESSION['news_subscribers_flash']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : '';
    $id = filter_var(isset($_POST['id']) ? $_POST['id'] : 0, FILTER_VALIDATE_INT);
    $ok = false;
    if (hash_equals($_SESSION['news_posts_csrf'], $csrf) && isset($_POST['action']) && $_POST['action'] === 'delete' && $id > 0) {
        $stmt = $conn->prepare('DELETE FROM news_subscribers WHERE id = ?');
        $stmt->bind_param('i', $id);
        $ok = $stmt->execute() && $stmt->affected_rows > 0;
        $stmt->close();
    }
    $_SESSION['news_subscribers_flash'] = $ok
        ? array('message' => 'Subscriber removed.', 'type' => 'success')
        : array('message' => 'Unable to remove that subscriber. Refresh and try again.', 'type' => 'danger');
    $back = isset($_POST['back']) && preg_match('/^[a-z0-9=&%._+\-]*$/i', $_POST['back']) ? (string) $_POST['back'] : '';
    header('Location: news-subscribers.php' . ($back !== '' ? '?' . $back : ''));
    exit;
}

$where = '1 = 1';
$types = '';
$params = array();
if ($status !== '') {
    $where .= ' AND status = ?';
    $types .= 's';
    $params[] = $status;
}
if ($search !== '') {
    $where .= ' AND email LIKE ?';
    $types .= 's';
    $params[] = '%' . addcslashes($search, '%_\\') . '%';
}

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    if ($status === '') {
        $where .= " AND status = 'subscribed'";
    }
    $rows = news_query($conn, "SELECT email, status, source, created_at, confirmed_at, unsubscribed_at FROM news_subscribers WHERE $where ORDER BY created_at", $types, $params);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="uquiz-news-subscribers-' . ($status !== '' ? $status : 'subscribed') . '-' . date('Y-m-d') . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fputcsv($out, array('email', 'status', 'source', 'signed_up', 'confirmed', 'unsubscribed'), ',', '"', '\\');
    foreach ($rows as $row) {
        $line = array($row['email'], $row['status'], $row['source'],
            news_format_date($row['created_at'], 'Y-m-d H:i'), news_format_date($row['confirmed_at'], 'Y-m-d H:i'), news_format_date($row['unsubscribed_at'], 'Y-m-d H:i'));
        // Spreadsheets run cells that start with = + - @ as formulas.
        foreach ($line as $i => $cell) {
            if ($cell !== '' && $cell !== null && strpbrk($cell[0], '=+-@') !== false) {
                $line[$i] = "'" . $cell;
            }
        }
        fputcsv($out, $line, ',', '"', '\\');
    }
    fclose($out);
    exit;
}

$counts = array('subscribed' => 0, 'pending' => 0, 'unsubscribed' => 0);
foreach (news_query($conn, 'SELECT status, COUNT(*) AS total FROM news_subscribers GROUP BY status') as $row) {
    $counts[$row['status']] = (int) $row['total'];
}
$recent = news_query($conn, "SELECT COUNT(*) AS total FROM news_subscribers WHERE status = 'subscribed' AND COALESCE(confirmed_at, created_at) >= NOW() - INTERVAL 30 DAY");
$recent = $recent ? (int) $recent[0]['total'] : 0;

$total_rows = news_query($conn, "SELECT COUNT(*) AS total FROM news_subscribers WHERE $where", $types, $params);
$total = $total_rows ? (int) $total_rows[0]['total'] : 0;
$pages = max(1, (int) ceil($total / $per_page));
$page = filter_var(isset($_GET['page']) ? $_GET['page'] : 1, FILTER_VALIDATE_INT);
$page = min(max(1, $page ? (int) $page : 1), $pages);
$subscribers = news_query($conn, "SELECT * FROM news_subscribers WHERE $where ORDER BY created_at DESC, id DESC LIMIT $per_page OFFSET " . (($page - 1) * $per_page), $types, $params);

$filters = array_filter(array('status' => $status, 'q' => $search));
$csrf_field = '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($_SESSION['news_posts_csrf'], ENT_QUOTES, 'UTF-8') . '">';
function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
$labels = array('subscribed' => 'success', 'pending' => 'warning', 'unsubscribed' => 'default');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Newsletter Subscribers | Admin</title>
    <?php include 'include-css.php'; ?>
    <style>
        .news-stat { background: #fff; border: 1px solid #e6e9ed; border-radius: 6px; padding: 14px 18px; margin-bottom: 14px; }
        .news-stat strong { display: block; font-size: 28px; line-height: 1.2; color: #2a3f54; }
        .news-stat span { color: #73879c; }
        .news-table td { vertical-align: middle !important; }
    </style>
</head>
<body class="nav-md">
<div class="container body"><div class="main_container">
<?php include 'sidebar.php'; ?>
<div class="right_col" role="main"><div class="row"><div class="col-md-12">

<div class="x_panel">
    <div class="x_title">
        <h2>Newsletter subscribers <small>Sign-ups from the /news pages</small></h2>
        <div class="pull-right">
            <a class="btn btn-success btn-sm" href="news-subscribers.php?<?= e(http_build_query(array_merge($filters, array('export' => 'csv')))) ?>"><i class="fas fa-download"></i> Export CSV<?= $status === '' ? ' (subscribed)' : '' ?></a>
        </div>
        <div class="clearfix"></div>
    </div>
    <div class="x_content">
        <?php if ($message) : ?><div class="alert alert-<?= e($message_type) ?>"><?= e($message) ?></div><?php endif; ?>
        <div class="row">
            <div class="col-md-3 col-sm-6"><div class="news-stat"><strong><?= number_format($counts['subscribed']) ?></strong><span>Subscribed</span></div></div>
            <div class="col-md-3 col-sm-6"><div class="news-stat"><strong><?= number_format($recent) ?></strong><span>New in the last 30 days</span></div></div>
            <div class="col-md-3 col-sm-6"><div class="news-stat"><strong><?= number_format($counts['pending']) ?></strong><span>Waiting for confirmation</span></div></div>
            <div class="col-md-3 col-sm-6"><div class="news-stat"><strong><?= number_format($counts['unsubscribed']) ?></strong><span>Unsubscribed</span></div></div>
        </div>

        <form class="form-inline" method="get" style="margin:6px 0 14px">
            <select class="form-control" name="status">
                <option value="">All statuses</option>
                <?php foreach ($statuses as $key => $label) : ?>
                    <option value="<?= e($key) ?>"<?= $status === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <input class="form-control" type="search" name="q" value="<?= e($search) ?>" placeholder="Search email">
            <button class="btn btn-primary">Filter</button>
            <?php if ($filters) : ?><a class="btn btn-default" href="news-subscribers.php">Clear</a><?php endif; ?>
        </form>

        <table class="table table-striped news-table">
            <thead><tr><th>Email</th><th>Status</th><th>Signed up from</th><th>Signed up</th><th>Confirmed</th><th style="width:90px"></th></tr></thead>
            <tbody>
            <?php if (!$subscribers) : ?><tr><td colspan="6"><?= $filters ? 'No subscribers match.' : 'No sign-ups yet. The form is at the bottom of every /news page.' ?></td></tr><?php endif; ?>
            <?php foreach ($subscribers as $row) : ?>
                <tr>
                    <td><?= e($row['email']) ?></td>
                    <td><span class="label label-<?= e($labels[$row['status']]) ?>"><?= e($statuses[$row['status']]) ?></span></td>
                    <td><?= e(str_replace('news-', '', (string) $row['source'])) ?></td>
                    <td><?= e(news_format_date($row['created_at'], 'j M Y, g:i A')) ?></td>
                    <td><?= e($row['confirmed_at'] ? news_format_date($row['confirmed_at'], 'j M Y') : '—') ?></td>
                    <td>
                        <form method="post" onsubmit="return confirm('Remove <?= e($row['email']) ?> completely?')">
                            <?= $csrf_field ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                            <input type="hidden" name="back" value="<?= e(http_build_query(array_merge($filters, array('page' => $page)))) ?>">
                            <button class="btn btn-danger btn-xs">Remove</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ($pages > 1) : ?>
            <ul class="pagination">
                <?php for ($n = 1; $n <= $pages; $n++) : ?>
                    <li class="<?= $n === $page ? 'active' : '' ?>"><a href="news-subscribers.php?<?= e(http_build_query(array_merge($filters, array('page' => $n)))) ?>"><?= $n ?></a></li>
                <?php endfor; ?>
            </ul>
        <?php endif; ?>
        <p class="help-block">Times are in <?= e(news_timezone()->getName()) ?>. Keep unsubscribed addresses: they record that the person asked not to be emailed.</p>
    </div>
</div>

</div></div></div>
<?php include 'footer.php'; ?>
</div></div>
</body>
</html>
