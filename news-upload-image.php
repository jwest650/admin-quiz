<?php
/*
 * Image upload for the post editor on news-posts.php (TinyMCE images_upload_handler).
 * Admins only.
 *
 *   POST image (file), csrf_token (the news-posts.php form token)
 *   200  {"location": "<public image URL>"}
 *   4xx  {"error": "<message>"}
 *
 * Images are stored in images/news/ next to the cover images, and served from
 * the admin site, so the uquiz pages can show them.
 */
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function news_upload_reply($status, $data)
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    news_upload_reply(405, array('error' => 'Use POST.'));
}
if (!isset($_SESSION['username'])) {
    news_upload_reply(401, array('error' => 'Your session ended. Sign in again.'));
}
$csrf = isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : '';
if (empty($_SESSION['news_posts_csrf']) || !hash_equals($_SESSION['news_posts_csrf'], $csrf)) {
    news_upload_reply(403, array('error' => 'Your form expired. Refresh the page and try again.'));
}

require_once 'library/crud.php';
require_once 'library/news.php';
$db = new Database();
if (!$db->connect()) {
    news_upload_reply(500, array('error' => 'Database unavailable.'));
}
$auth_username = $db->escapeString($_SESSION['username']);
$db->sql("SELECT role FROM authenticate WHERE auth_username = '$auth_username' LIMIT 1");
$auth = $db->getResult();
if (empty($auth) || $auth[0]['role'] !== 'admin') {
    news_upload_reply(403, array('error' => 'Access denied.'));
}

$stored = news_store_image(isset($_FILES['image']) ? $_FILES['image'] : null);
if (isset($stored['error'])) {
    news_upload_reply(400, array('error' => $stored['error']));
}
news_upload_reply(200, array('location' => news_image_url($stored['file'])));
