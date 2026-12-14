-- Phase 4 Urdu completion: option group names and combo descriptions.
ALTER TABLE option_groups ADD COLUMN name_ur VARCHAR(160) NULL AFTER name;
ALTER TABLE combos ADD COLUMN description_ur VARCHAR(800) NULL AFTER description;
