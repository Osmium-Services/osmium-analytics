-- Text here now sorts and matches like every other table (utf8mb4_unicode_ci). Stored text is unchanged.

ALTER TABLE `{PREFIX}page_hit_countries` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE `{PREFIX}page_hit_devices` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
