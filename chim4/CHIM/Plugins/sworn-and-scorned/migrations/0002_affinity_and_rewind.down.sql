DROP TABLE IF EXISTS timeline;
DROP TABLE IF EXISTS letter_marks;
DROP TABLE IF EXISTS affinity;
DELETE FROM lines WHERE judged_gamets IS NOT NULL;
DROP INDEX IF EXISTS lines_pending;
ALTER TABLE lines DROP COLUMN IF EXISTS judged_gamets;
CREATE INDEX lines_pending ON lines (playthrough_id, owner_id, event_id) WHERE job_id IS NULL;
