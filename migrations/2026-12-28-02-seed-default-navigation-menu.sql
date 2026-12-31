-- Port of laravel-admin-api/database/migrations/2026_12_28_000002_seed_default_navigation_menu.php
-- Seeds the default "primary" menu only when that menu has no items yet.

SET @seed_nav := (SELECT COUNT(*) = 0 FROM `navigation_items` WHERE `location` = 'primary');

INSERT INTO `navigation_items` (`parent_id`, `location`, `label`, `url`, `display_order`, `is_visible`)
SELECT NULL, 'primary', 'Home', '@/client-ui/home/home-screen.html', 1, 1
FROM DUAL WHERE @seed_nav;
SET @nav_home := IF(@seed_nav, LAST_INSERT_ID(), NULL);

INSERT INTO `navigation_items` (`parent_id`, `location`, `label`, `url`, `display_order`, `is_visible`)
SELECT NULL, 'primary', 'News', NULL, 2, 1
FROM DUAL WHERE @seed_nav;
SET @nav_news := IF(@seed_nav, LAST_INSERT_ID(), NULL);

INSERT INTO `navigation_items` (`parent_id`, `location`, `label`, `url`, `display_order`, `is_visible`)
SELECT NULL, 'primary', 'Events', '@/client-ui/events/events.php', 3, 1
FROM DUAL WHERE @seed_nav;
SET @nav_events := IF(@seed_nav, LAST_INSERT_ID(), NULL);

INSERT INTO `navigation_items` (`parent_id`, `location`, `label`, `url`, `display_order`, `is_visible`)
SELECT NULL, 'primary', 'Academics', NULL, 4, 1
FROM DUAL WHERE @seed_nav;
SET @nav_academics := IF(@seed_nav, LAST_INSERT_ID(), NULL);

INSERT INTO `navigation_items` (`parent_id`, `location`, `label`, `url`, `display_order`, `is_visible`)
SELECT NULL, 'primary', 'Faculty & Staff', '@/client-ui/faculty/directory.html', 5, 1
FROM DUAL WHERE @seed_nav;
SET @nav_faculty := IF(@seed_nav, LAST_INSERT_ID(), NULL);

INSERT INTO `navigation_items` (`parent_id`, `location`, `label`, `url`, `display_order`, `is_visible`)
SELECT NULL, 'primary', 'Resources', NULL, 6, 1
FROM DUAL WHERE @seed_nav;
SET @nav_resources := IF(@seed_nav, LAST_INSERT_ID(), NULL);

INSERT INTO `navigation_items` (`parent_id`, `location`, `label`, `url`, `display_order`, `is_visible`)
SELECT NULL, 'primary', 'Contact', '@/client-ui/contact/contact.html', 7, 1
FROM DUAL WHERE @seed_nav;
SET @nav_contact := IF(@seed_nav, LAST_INSERT_ID(), NULL);

INSERT INTO `navigation_items` (`parent_id`, `location`, `label`, `url`, `display_order`, `is_visible`)
SELECT @nav_news, 'primary', 'News', '@/client-ui/news/news.php', 1, 1
FROM DUAL WHERE @seed_nav;

INSERT INTO `navigation_items` (`parent_id`, `location`, `label`, `url`, `display_order`, `is_visible`)
SELECT @nav_news, 'primary', 'Announcements', '@/client-ui/announcements/announcements.php', 2, 1
FROM DUAL WHERE @seed_nav;

INSERT INTO `navigation_items` (`parent_id`, `location`, `label`, `url`, `display_order`, `is_visible`)
SELECT @nav_academics, 'primary', 'Colleges', '@/client-ui/academics/colleges.html', 1, 1
FROM DUAL WHERE @seed_nav;

INSERT INTO `navigation_items` (`parent_id`, `location`, `label`, `url`, `display_order`, `is_visible`)
SELECT @nav_academics, 'primary', 'Departments', '@/client-ui/academics/departments.html', 2, 1
FROM DUAL WHERE @seed_nav;

INSERT INTO `navigation_items` (`parent_id`, `location`, `label`, `url`, `display_order`, `is_visible`)
SELECT @nav_academics, 'primary', 'Academic Programs', '@/client-ui/academics/academic-programs.html', 3, 1
FROM DUAL WHERE @seed_nav;

INSERT INTO `navigation_items` (`parent_id`, `location`, `label`, `url`, `display_order`, `is_visible`)
SELECT @nav_resources, 'primary', 'Documents', '@/client-ui/resources/documents.html', 1, 1
FROM DUAL WHERE @seed_nav;

INSERT INTO `navigation_items` (`parent_id`, `location`, `label`, `url`, `display_order`, `is_visible`)
SELECT @nav_resources, 'primary', 'Media Library', '@/client-ui/resources/media.html', 2, 1
FROM DUAL WHERE @seed_nav;
