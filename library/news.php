<?php
/*
 * News / blog posts, shared by the admin editor (admin-quiz/news-posts.php) and
 * the public pages (uquiz/news/index.php). Needs migrations/015_news_posts.sql.
 *
 * Every query takes a mysqli connection (Database::getConnection()) and uses
 * prepared statements.
 *
 * A post is public when status = 'published' and published_at <= NOW(), so a
 * future published_at schedules it.
 *
 * Times: news_init() puts the connection on UTC, so published_at, created_at and
 * updated_at are UTC everywhere. They are shown, and typed in the admin form, in
 * the panel's configured timezone (settings > system_configurations >
 * system_timezone); news_to_utc() and news_local() convert.
 */

if (!defined('NEWS_PER_PAGE')) {
    define('NEWS_PER_PAGE', 12);
}

/* Call once after connecting: UTC session time, and the panel's timezone for display. */
function news_init($conn)
{
    $conn->set_charset('utf8mb4');
    $conn->query("SET time_zone = '+00:00'");
    $zone = '';
    $result = $conn->query("SELECT message FROM settings WHERE type = 'system_configurations' LIMIT 1");
    if ($result && ($row = $result->fetch_assoc())) {
        $config = json_decode($row['message'], true);
        $zone = isset($config['system_timezone']) ? (string) $config['system_timezone'] : '';
    }
    news_timezone($zone);
}

/* The display timezone. Pass a name to set it; an unknown name keeps PHP's default. */
function news_timezone($name = null)
{
    static $zone = null;
    if ($name !== null) {
        try {
            $zone = new DateTimeZone($name !== '' ? $name : date_default_timezone_get());
        } catch (Exception $e) {
            $zone = new DateTimeZone(date_default_timezone_get());
        }
    }
    if ($zone === null) {
        $zone = new DateTimeZone(date_default_timezone_get());
    }
    return $zone;
}

/* A UTC database time as a DateTime in the display timezone, or null. */
function news_local($utc)
{
    if ($utc === null || $utc === '') {
        return null;
    }
    try {
        $date = new DateTime((string) $utc, new DateTimeZone('UTC'));
    } catch (Exception $e) {
        return null;
    }
    return $date->setTimezone(news_timezone());
}

/* A local time typed in the admin form ("2026-12-24T09:30") as a UTC database time, or null. */
function news_to_utc($local)
{
    $local = trim((string) $local);
    if ($local === '') {
        return null;
    }
    $date = DateTime::createFromFormat('Y-m-d\TH:i', $local, news_timezone());
    if (!$date) {
        return null;
    }
    return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/*
 * Base URL of the public uquiz site, for "view" and "preview" links from the
 * admin panel. QUIZ_SITE_URL (environment) or 'site_url' in library/config.php
 * wins; otherwise http://localhost:3000/ when developing locally (see start.sh),
 * else the admin URL without its "admin." prefix (admin.uquiz.xyz -> uquiz.xyz).
 */
function news_site_url()
{
    $configured = getenv('QUIZ_SITE_URL');
    if (($configured === false || $configured === '') && function_exists('quiz_config')) {
        $config = quiz_config();
        $configured = isset($config['site_url']) ? $config['site_url'] : '';
    }
    if (is_string($configured) && $configured !== '') {
        return rtrim($configured, '/') . '/';
    }
    $host = isset($_SERVER['HTTP_HOST']) ? strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'])) : '';
    if ($host === 'localhost' || $host === '127.0.0.1') {
        return 'http://localhost:3000/';
    }
    $admin = defined('DOMAIN_URL') ? DOMAIN_URL : '';
    return rtrim(preg_replace('#^(https?://)admin\.#i', '$1', $admin), '/') . '/';
}

/*
 * Signed draft previews. The admin panel and uquiz keep separate sign-ins (and
 * usually separate domains), so a preview link carries an HMAC of the post id and
 * an expiry, made with the shared JWT secret. Anyone holding the link can view
 * the draft until it expires.
 */
define('NEWS_PREVIEW_SECONDS', 2 * 24 * 3600);

function news_preview_signature($id, $expires)
{
    $secret = defined('JWT_SECRET_KEY') ? (string) JWT_SECRET_KEY : '';
    if ($secret === '') {
        return '';
    }
    return hash_hmac('sha256', 'news-preview|' . (int) $id . '|' . (int) $expires, $secret);
}

/* Query string for a preview link, or '' when no secret is configured. */
function news_preview_query($id)
{
    $expires = time() + NEWS_PREVIEW_SECONDS;
    $signature = news_preview_signature($id, $expires);
    return $signature === '' ? '' : http_build_query(array('preview' => (int) $id, 'expires' => $expires, 'sig' => $signature));
}

function news_preview_valid($id, $expires, $signature)
{
    $expected = news_preview_signature($id, $expires);
    return $expected !== '' && (int) $expires >= time() && is_string($signature) && hash_equals($expected, $signature);
}

/* Category key => label. Keys are stored in news_posts.category. */
function news_categories()
{
    return array(
        'announcements' => 'Announcements',
        'product-updates' => 'Product Updates',
        'tips-resources' => 'Tips & Resources',
        'educator-stories' => 'Educator Stories',
        'case-studies' => 'Case Studies',
        'edtech-trends' => 'EdTech Trends',
        'life-at-uquiz' => 'Life at UQuiz',
    );
}

function news_category_label($key)
{
    $categories = news_categories();
    return isset($categories[$key]) ? $categories[$key] : 'News';
}

/* "My First Post!" => "my-first-post" */
function news_slugify($text)
{
    $text = strtolower(trim((string) $text));
    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        if ($converted !== false) {
            $text = $converted;
        }
    }
    $text = preg_replace('/[^a-z0-9]+/', '-', $text);
    $text = trim($text, '-');
    return substr($text === '' ? 'post' : $text, 0, 200);
}

/* Folder that holds cover images, inside admin-quiz. */
function news_image_dir()
{
    return dirname(__DIR__) . '/images/news/';
}

/*
 * Public URL of a cover image. Images live on the admin site, so this needs its
 * base URL: http://localhost:9000/ when developing locally (see start.sh),
 * otherwise DOMAIN_URL from library/config.php.
 */
function news_image_url($file)
{
    if ($file === null || $file === '') {
        return '';
    }
    $host = isset($_SERVER['HTTP_HOST']) ? strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'])) : '';
    if ($host === 'localhost' || $host === '127.0.0.1') {
        $base = 'http://localhost:9000/';
    } else {
        $base = defined('DOMAIN_URL') ? DOMAIN_URL : '';
    }
    return rtrim($base, '/') . '/images/news/' . rawurlencode($file);
}

/*
 * Checks and stores an uploaded image (an entry of $_FILES) in images/news/.
 * Returns array('file' => name) or array('error' => message for the admin).
 */
function news_store_image($upload, $max_bytes = 4194304)
{
    if (!is_array($upload) || !isset($upload['error']) || $upload['error'] === UPLOAD_ERR_NO_FILE) {
        return array('error' => 'Choose an image to upload.');
    }
    if ($upload['error'] !== UPLOAD_ERR_OK || $upload['size'] > $max_bytes) {
        return array('error' => 'The image could not be uploaded. Use an image under ' . round($max_bytes / 1048576) . ' MB.');
    }
    $types = array(IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp');
    $info = @getimagesize($upload['tmp_name']);
    if (!$info || !isset($types[$info[2]])) {
        return array('error' => 'The image must be a JPG, PNG, GIF or WebP.');
    }
    $dir = news_image_dir();
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        return array('error' => 'The images/news folder could not be created.');
    }
    $file = gmdate('Ymd') . '-' . bin2hex(random_bytes(8)) . '.' . $types[$info[2]];
    if (!move_uploaded_file($upload['tmp_name'], $dir . $file)) {
        return array('error' => 'The image could not be saved.');
    }
    return array('file' => $file);
}

/* Minutes to read, at about 220 words a minute. */
function news_read_minutes($html)
{
    $words = str_word_count(strip_tags((string) $html));
    return max(1, (int) ceil($words / 220));
}

/* The excerpt, or the start of the body when none was written. */
function news_summary($post, $length = 180)
{
    $text = trim((string) (isset($post['excerpt']) ? $post['excerpt'] : ''));
    if ($text === '') {
        // Tags become spaces first, so "<p>One.</p><p>Two.</p>" reads "One. Two." and not "One.Two.".
        $plain = strip_tags(preg_replace('/<[^>]*>/', ' $0 ', (string) $post['content']));
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode($plain, ENT_QUOTES, 'UTF-8')));
    }
    if (function_exists('mb_strlen') && mb_strlen($text) > $length) {
        return rtrim(mb_substr($text, 0, $length - 1)) . '…';
    }
    return strlen($text) > $length ? rtrim(substr($text, 0, $length - 1)) . '…' : $text;
}

/* A UTC database time as "December 4, 2026" (or another date() format) in the display timezone. */
function news_format_date($utc, $format = 'F j, Y')
{
    $date = news_local($utc);
    return $date ? $date->format($format) : '';
}

/* Runs a prepared SELECT and returns every row. $types / $params as for bind_param. */
function news_query($conn, $sql, $types = '', $params = array())
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        error_log('news_query: ' . $conn->error);
        return array();
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    if (!$stmt->execute()) {
        error_log('news_query: ' . $stmt->error);
        $stmt->close();
        return array();
    }
    $rows = array();
    $result = $stmt->get_result();
    while ($result && ($row = $result->fetch_assoc())) {
        $rows[] = $row;
    }
    $stmt->close();
    return $rows;
}

define('NEWS_PUBLIC_WHERE', "status = 'published' AND published_at IS NOT NULL AND published_at <= NOW()");
define('NEWS_LIST_COLUMNS', 'id, title, slug, category, excerpt, content, cover_image, author_name, author_id, is_featured, view_count, published_at');

/* The public post an admin ticked "Feature", or null. It is shown above the list, and also stays in it. */
function news_featured_post($conn)
{
    $rows = news_query($conn, 'SELECT ' . NEWS_LIST_COLUMNS . ' FROM news_posts WHERE ' . NEWS_PUBLIC_WHERE
        . ' AND is_featured = 1 ORDER BY published_at DESC, id DESC LIMIT 1');
    return $rows ? $rows[0] : null;
}

/*
 * One page of public posts, newest first.
 * $filters (all optional):
 *   category   category key
 *   search     every word must appear in the title, excerpt or body
 *   tag_id     only posts with this tag
 *   author_id  only posts by this author profile
 * Returns array('posts' => rows, 'total' => int, 'pages' => int, 'page' => int).
 */
function news_list_posts($conn, $filters, $page)
{
    $where = NEWS_PUBLIC_WHERE;
    $types = '';
    $params = array();
    if (!empty($filters['category'])) {
        $where .= ' AND category = ?';
        $types .= 's';
        $params[] = (string) $filters['category'];
    }
    if (!empty($filters['tag_id'])) {
        $where .= ' AND id IN (SELECT post_id FROM news_post_tags WHERE tag_id = ?)';
        $types .= 'i';
        $params[] = (int) $filters['tag_id'];
    }
    if (!empty($filters['author_id'])) {
        $where .= ' AND author_id = ?';
        $types .= 'i';
        $params[] = (int) $filters['author_id'];
    }
    $search = isset($filters['search']) ? (string) $filters['search'] : '';
    foreach (array_slice(preg_split('/\s+/', trim($search), -1, PREG_SPLIT_NO_EMPTY), 0, 8) as $word) {
        $like = '%' . addcslashes($word, '%_\\') . '%';
        $where .= ' AND (title LIKE ? OR excerpt LIKE ? OR content LIKE ?)';
        $types .= 'sss';
        array_push($params, $like, $like, $like);
    }

    $count = news_query($conn, "SELECT COUNT(*) AS total FROM news_posts WHERE $where", $types, $params);
    $total = $count ? (int) $count[0]['total'] : 0;
    $pages = max(1, (int) ceil($total / NEWS_PER_PAGE));
    $page = min(max(1, (int) $page), $pages);
    $offset = ($page - 1) * NEWS_PER_PAGE;

    $posts = news_query($conn, 'SELECT ' . NEWS_LIST_COLUMNS . " FROM news_posts WHERE $where"
        . ' ORDER BY published_at DESC, id DESC LIMIT ' . (int) NEWS_PER_PAGE . ' OFFSET ' . (int) $offset, $types, $params);

    return array('posts' => $posts, 'total' => $total, 'pages' => $pages, 'page' => $page);
}

/* Public post counts: array(category key => count). */
function news_category_counts($conn)
{
    $counts = array();
    foreach (news_query($conn, 'SELECT category, COUNT(*) AS total FROM news_posts WHERE ' . NEWS_PUBLIC_WHERE . ' GROUP BY category') as $row) {
        $counts[$row['category']] = (int) $row['total'];
    }
    return $counts;
}

/* The most viewed public posts (only posts that have been read at all). */
function news_popular_posts($conn, $limit = 5)
{
    return news_query($conn, 'SELECT ' . NEWS_LIST_COLUMNS . ' FROM news_posts WHERE ' . NEWS_PUBLIC_WHERE
        . ' AND view_count > 0 ORDER BY view_count DESC, published_at DESC LIMIT ' . (int) $limit);
}

/* A public post by slug, or null. */
function news_find_post($conn, $slug)
{
    $rows = news_query($conn, 'SELECT ' . NEWS_LIST_COLUMNS . ' FROM news_posts WHERE slug = ? AND ' . NEWS_PUBLIC_WHERE . ' LIMIT 1', 's', array((string) $slug));
    return $rows ? $rows[0] : null;
}

/* Any post by id, whatever its status (for signed previews), or null. */
function news_find_post_by_id($conn, $id)
{
    $rows = news_query($conn, 'SELECT ' . NEWS_LIST_COLUMNS . ', status FROM news_posts WHERE id = ? LIMIT 1', 'i', array((int) $id));
    return $rows ? $rows[0] : null;
}

/* True when a post is visible to everyone right now. */
function news_is_live($post)
{
    return isset($post['status'], $post['published_at']) && $post['status'] === 'published'
        && $post['published_at'] !== null && strtotime($post['published_at'] . ' UTC') <= time();
}

/* Up to $limit other public posts: most shared tags first, then same category, then newest. */
function news_related_posts($conn, $post, $limit = 3)
{
    return news_query($conn, 'SELECT ' . NEWS_LIST_COLUMNS . ' FROM news_posts WHERE ' . NEWS_PUBLIC_WHERE
        . ' AND id <> ? ORDER BY (SELECT COUNT(*) FROM news_post_tags pt WHERE pt.post_id = news_posts.id'
        . ' AND pt.tag_id IN (SELECT tag_id FROM news_post_tags WHERE post_id = ?)) DESC,'
        . ' (category = ?) DESC, published_at DESC LIMIT ' . (int) $limit,
        'iis', array((int) $post['id'], (int) $post['id'], (string) $post['category']));
}

/* ---- View counts ---------------------------------------------------------- */

/* True for crawlers and link-preview fetchers, which should not count as readers. */
function news_is_bot()
{
    $agent = isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
    return $agent === '' || (bool) preg_match('/bot|crawl|spider|slurp|preview|fetch|facebookexternalhit|whatsapp|telegram|curl|wget|python|headless/i', $agent);
}

/*
 * Counts one view of a post, at most once per visitor session. Needs an active
 * session. Returns true when the view was counted.
 */
function news_count_view($conn, $post_id)
{
    if (news_is_bot() || session_status() !== PHP_SESSION_ACTIVE) {
        return false;
    }
    $post_id = (int) $post_id;
    if (!isset($_SESSION['news_viewed']) || !is_array($_SESSION['news_viewed'])) {
        $_SESSION['news_viewed'] = array();
    }
    if (isset($_SESSION['news_viewed'][$post_id])) {
        return false;
    }
    $stmt = $conn->prepare('UPDATE news_posts SET view_count = view_count + 1 WHERE id = ?');
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('i', $post_id);
    $ok = $stmt->execute();
    $stmt->close();
    if ($ok) {
        $_SESSION['news_viewed'][$post_id] = 1;
        // Keep the session small: remember the latest 200 posts only.
        if (count($_SESSION['news_viewed']) > 200) {
            $_SESSION['news_viewed'] = array_slice($_SESSION['news_viewed'], -200, null, true);
        }
    }
    return $ok;
}

/* "1,234 views" / "1.2k views" */
function news_format_views($count)
{
    $count = (int) $count;
    $label = $count >= 10000 ? round($count / 1000) . 'k' : ($count >= 1000 ? round($count / 1000, 1) . 'k' : number_format($count));
    return $label . ($count === 1 ? ' view' : ' views');
}

/* ---- Authors -------------------------------------------------------------- */

function news_authors($conn)
{
    return news_query($conn, 'SELECT a.*, (SELECT COUNT(*) FROM news_posts p WHERE p.author_id = a.id AND p.'
        . str_replace(' AND ', ' AND p.', NEWS_PUBLIC_WHERE) . ') AS post_count FROM news_authors a ORDER BY a.name');
}

function news_find_author($conn, $id)
{
    $rows = news_query($conn, 'SELECT * FROM news_authors WHERE id = ? LIMIT 1', 'i', array((int) $id));
    return $rows ? $rows[0] : null;
}

function news_find_author_by_slug($conn, $slug)
{
    $rows = news_query($conn, 'SELECT * FROM news_authors WHERE slug = ? LIMIT 1', 's', array((string) $slug));
    return $rows ? $rows[0] : null;
}

/* The name to print for a post: its author profile, the typed name, or the team. */
function news_author_name($post, $author = null)
{
    if ($author) {
        return $author['name'];
    }
    return !empty($post['author_name']) ? $post['author_name'] : 'The UQuiz Team';
}

/* ---- Tags ----------------------------------------------------------------- */

/* "STEM, exam prep , stem" => array('STEM', 'exam prep') (unique by slug, at most 10, 40 chars each). */
function news_parse_tags($text)
{
    $tags = array();
    foreach (explode(',', (string) $text) as $name) {
        $name = trim(preg_replace('/\s+/', ' ', $name));
        if (function_exists('mb_substr')) {
            $name = mb_substr($name, 0, 40);
        } else {
            $name = substr($name, 0, 40);
        }
        $slug = substr(news_slugify($name), 0, 60);
        if ($name === '' || $slug === 'post' && strtolower($name) !== 'post' || isset($tags[$slug])) {
            continue;
        }
        $tags[$slug] = $name;
        if (count($tags) >= 10) {
            break;
        }
    }
    return $tags;
}

/* Replaces a post's tags with the parsed list (slug => name). New tags are created. */
function news_save_post_tags($conn, $post_id, $tags)
{
    $post_id = (int) $post_id;
    $stmt = $conn->prepare('DELETE FROM news_post_tags WHERE post_id = ?');
    $stmt->bind_param('i', $post_id);
    $stmt->execute();
    $stmt->close();
    foreach ($tags as $slug => $name) {
        $stmt = $conn->prepare('INSERT INTO news_tags (name, slug) VALUES (?, ?) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)');
        $stmt->bind_param('ss', $name, $slug);
        $stmt->execute();
        $tag_id = (int) $conn->insert_id;
        $stmt->close();
        if ($tag_id > 0) {
            $stmt = $conn->prepare('INSERT IGNORE INTO news_post_tags (post_id, tag_id) VALUES (?, ?)');
            $stmt->bind_param('ii', $post_id, $tag_id);
            $stmt->execute();
            $stmt->close();
        }
    }
}

/* A post's tags: rows of id, name, slug. */
function news_post_tags($conn, $post_id)
{
    return news_query($conn, 'SELECT t.id, t.name, t.slug FROM news_tags t INNER JOIN news_post_tags pt ON pt.tag_id = t.id'
        . ' WHERE pt.post_id = ? ORDER BY t.name', 'i', array((int) $post_id));
}

function news_find_tag_by_slug($conn, $slug)
{
    $rows = news_query($conn, 'SELECT id, name, slug FROM news_tags WHERE slug = ? LIMIT 1', 's', array((string) $slug));
    return $rows ? $rows[0] : null;
}

/* Tags used by public posts, most used first. */
function news_popular_tags($conn, $limit = 12)
{
    return news_query($conn, 'SELECT t.name, t.slug, COUNT(*) AS total FROM news_tags t'
        . ' INNER JOIN news_post_tags pt ON pt.tag_id = t.id INNER JOIN news_posts p ON p.id = pt.post_id'
        . ' WHERE p.' . str_replace(' AND ', ' AND p.', NEWS_PUBLIC_WHERE)
        . ' GROUP BY t.id, t.name, t.slug ORDER BY total DESC, t.name LIMIT ' . (int) $limit);
}

/* ---- Newsletter ----------------------------------------------------------- */

function news_find_subscriber($conn, $field, $value)
{
    $field = $field === 'token' ? 'token' : 'email';
    $rows = news_query($conn, "SELECT * FROM news_subscribers WHERE $field = ? LIMIT 1", 's', array((string) $value));
    return $rows ? $rows[0] : null;
}
