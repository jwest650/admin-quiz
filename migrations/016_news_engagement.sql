-- News / blog, phase 4: author profiles, tags, view counts and newsletter subscribers.
-- Needs 015_news_posts. Run once against the application database:
--   mysql -u <user> -p <database> < migrations/016_news_engagement.sql
--
-- news_authors       profiles managed on admin-quiz/news-authors.php; a post links one
--                    through news_posts.author_id (author_name stays as a plain-text fallback)
-- news_tags          free tags typed on the post form; news_post_tags links them to posts
-- news_posts.view_count  public article views, counted once per visitor session, bots skipped
-- news_subscribers   newsletter sign-ups from uquiz/news; 'pending' until the emailed link
--                    is clicked (when email is configured); token confirms and unsubscribes

CREATE TABLE `news_authors` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(120) NOT NULL,
    `slug` VARCHAR(140) NOT NULL,
    `role` VARCHAR(120) NULL,
    `bio` VARCHAR(600) NULL,
    `avatar_image` VARCHAR(255) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_news_authors_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `news_posts`
    ADD COLUMN `author_id` INT UNSIGNED NULL DEFAULT NULL AFTER `author_name`,
    ADD COLUMN `view_count` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `is_featured`,
    ADD KEY `idx_news_posts_author` (`author_id`, `status`, `published_at`),
    ADD KEY `idx_news_posts_views` (`status`, `view_count`),
    ADD CONSTRAINT `fk_news_posts_author` FOREIGN KEY (`author_id`) REFERENCES `news_authors` (`id`) ON DELETE SET NULL;

CREATE TABLE `news_tags` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(40) NOT NULL,
    `slug` VARCHAR(60) NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_news_tags_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `news_post_tags` (
    `post_id` INT UNSIGNED NOT NULL,
    `tag_id` INT UNSIGNED NOT NULL,
    PRIMARY KEY (`post_id`, `tag_id`),
    KEY `idx_news_post_tags_tag` (`tag_id`),
    CONSTRAINT `fk_news_post_tags_post` FOREIGN KEY (`post_id`) REFERENCES `news_posts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_news_post_tags_tag` FOREIGN KEY (`tag_id`) REFERENCES `news_tags` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `news_subscribers` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `email` VARCHAR(190) NOT NULL,
    `status` ENUM('pending', 'subscribed', 'unsubscribed') NOT NULL DEFAULT 'pending',
    `token` CHAR(64) NOT NULL,
    `source` VARCHAR(40) NULL,
    `confirm_sent_at` TIMESTAMP NULL DEFAULT NULL,
    `confirmed_at` TIMESTAMP NULL DEFAULT NULL,
    `unsubscribed_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_news_subscribers_email` (`email`),
    UNIQUE KEY `uniq_news_subscribers_token` (`token`),
    KEY `idx_news_subscribers_status` (`status`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
