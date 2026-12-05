-- News / blog posts shown on the public uquiz site at /news (uquiz/news/index.php).
-- Admins write, publish and feature posts on admin-quiz/news-posts.php.
-- A post is public when status = 'published' and published_at is now or earlier,
-- so a future published_at schedules it.
-- Run once against the application database:
--   mysql -u <user> -p <database> < migrations/015_news_posts.sql

CREATE TABLE `news_posts` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `title` VARCHAR(200) NOT NULL,
    `slug` VARCHAR(220) NOT NULL,
    `category` VARCHAR(40) NOT NULL DEFAULT 'announcements',
    `excerpt` VARCHAR(400) NULL,
    `content` MEDIUMTEXT NOT NULL,
    `cover_image` VARCHAR(255) NULL,
    `author_name` VARCHAR(120) NULL,
    `status` ENUM('draft', 'published') NOT NULL DEFAULT 'draft',
    `is_featured` TINYINT(1) NOT NULL DEFAULT 0,
    `published_at` DATETIME NULL DEFAULT NULL,
    `created_by` VARCHAR(100) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_news_posts_slug` (`slug`),
    KEY `idx_news_posts_public` (`status`, `published_at`),
    KEY `idx_news_posts_category` (`category`, `status`, `published_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
