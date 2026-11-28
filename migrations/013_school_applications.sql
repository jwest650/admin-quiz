-- School applications: a signed-in UQuiz user asks for their school to be added
-- to the school portal (uquiz/apply-school.php). A platform admin approves or
-- rejects it on admin-quiz/school-provisioning.php. Approving creates the school,
-- creates the district if it is new, and makes the applicant school admin and
-- district admin.
-- Run once against the application database:
--   mysql -u <user> -p <database> < migrations/013_school_applications.sql

CREATE TABLE `school_applications` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `school_name` VARCHAR(160) NOT NULL,
    `district_name` VARCHAR(160) NULL,
    `contact_name` VARCHAR(160) NOT NULL,
    `contact_role` VARCHAR(80) NULL,
    `contact_phone` VARCHAR(40) NULL,
    `message` TEXT NULL,
    `status` ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    `school_id` INT UNSIGNED NULL,
    `review_note` VARCHAR(500) NULL,
    `reviewed_by` VARCHAR(100) NULL,
    `reviewed_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_school_applications_status` (`status`, `created_at`),
    KEY `idx_school_applications_user` (`user_id`, `status`),
    CONSTRAINT `fk_school_applications_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
