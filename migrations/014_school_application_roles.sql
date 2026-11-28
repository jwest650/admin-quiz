-- School applications can ask to manage a school, a district, or both.
-- A district-only application may leave the school name empty.
-- Earlier applications become 'both', which is what approving them granted.
-- Needs 013_school_applications. Run once against the application database:
--   mysql -u <user> -p <database> < migrations/014_school_application_roles.sql

ALTER TABLE `school_applications`
    ADD COLUMN `requested_role` ENUM('school_admin', 'district_admin', 'both') NOT NULL DEFAULT 'both' AFTER `user_id`,
    MODIFY `school_name` VARCHAR(160) NULL;
