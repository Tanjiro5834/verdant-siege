-- Migration 001: PvP economy, turn timer, wave allowance.
-- For databases created BEFORE this change. Fresh installs: config/db.sql already includes it.
-- Requires MariaDB 10.0.2+ (XAMPP and Hostinger both ship MariaDB) for ADD COLUMN IF NOT EXISTS.
USE verdant_siege;

ALTER TABLE games
  ADD COLUMN IF NOT EXISTS base_hp          TINYINT UNSIGNED  NOT NULL DEFAULT 30,
  ADD COLUMN IF NOT EXISTS plant_sun        SMALLINT UNSIGNED NOT NULL DEFAULT 150,
  ADD COLUMN IF NOT EXISTS zombie_brain     SMALLINT UNSIGNED NOT NULL DEFAULT 5,
  ADD COLUMN IF NOT EXISTS wave_deployed    TINYINT UNSIGNED  NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS turn_started_at  DATETIME          NULL,
  ADD COLUMN IF NOT EXISTS plant_timeouts   TINYINT UNSIGNED  NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS zombie_timeouts  TINYINT UNSIGNED  NOT NULL DEFAULT 0;

ALTER TABLE game_units
  ADD COLUMN IF NOT EXISTS slowed TINYINT(1) NOT NULL DEFAULT 0;

-- Dead units used to stay in the table and block the unique cell key. They are now deleted.
DELETE FROM game_units WHERE is_alive = 0;
