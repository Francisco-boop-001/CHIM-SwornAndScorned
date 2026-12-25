-- Sworn & Scorned: plugin-local affinity, letters, and the moment marks that make save loads rewind exactly.

-- The current ledger is now the version with the newest stamp. Earlier versions stamped lore seeds with the newest
-- save ever made, which can lie after the moment the player is at, and judgements with the time of their lines, so
-- stamps did not always rise in the order versions were written. Cap each stamp at the playthrough's newest event
-- (read only from core's table), then lower each one to the lowest stamp after it, so the newest version stays
-- current and no stamp lies in the future. A load before a lowered stamp removes that version a little early.
-- The newest event is read once per playthrough, on core's uuid column, so its (playthrough_id, gamets) index is used.
WITH newest AS (
    SELECT p.playthrough_id, (SELECT max(e.gamets) FROM core_context_event e WHERE e.playthrough_id = p.playthrough_id::uuid) AS gamets
    FROM (
        SELECT DISTINCT playthrough_id FROM ledgers
        WHERE playthrough_id ~* '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'
    ) AS p
)
UPDATE ledgers AS l SET gamets = m.gamets
FROM (
    SELECT c.id, min(c.capped) OVER (PARTITION BY c.playthrough_id, c.owner_id ORDER BY c.id DESC) AS gamets
    FROM (
        SELECT v.id, v.playthrough_id, v.owner_id, LEAST(v.gamets, COALESCE(n.gamets, v.gamets)) AS capped
        FROM ledgers v LEFT JOIN newest n ON n.playthrough_id = v.playthrough_id
    ) AS c
) AS m
WHERE m.id = l.id AND l.gamets <> m.gamets;

-- A judged line stays until it can no longer be rewound into, stamped with the moment its ledger version was written.
-- A load before that moment removes the version and lets the line wait again, so it is judged anew.
ALTER TABLE lines ADD COLUMN judged_gamets BIGINT;
DROP INDEX lines_pending;
CREATE INDEX lines_pending ON lines (playthrough_id, owner_id, event_id) WHERE job_id IS NULL AND judged_gamets IS NULL;

-- One row per affinity change of an owner toward one counterpart. CHIM has no affinity a plugin can write, so this
-- plugin keeps its own. The current value is the running sum, kept within -100..100; save.loaded deletes later rows.
CREATE TABLE affinity (
    id BIGSERIAL PRIMARY KEY,
    playthrough_id TEXT NOT NULL,
    owner_id BIGINT NOT NULL,
    counterpart_key TEXT NOT NULL,
    delta INT NOT NULL,
    transitions TEXT NOT NULL DEFAULT '',
    gamets BIGINT NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX affinity_owner ON affinity (playthrough_id, owner_id, gamets, id);

-- The letters each owner has taken from Sealed Fates, by the id of their letter_read event, as a line or refused, so
-- each is read once. gamets is when the owner read it; a load before that forgets it.
CREATE TABLE letter_marks (
    playthrough_id TEXT NOT NULL,
    owner_id BIGINT NOT NULL,
    event_id BIGINT NOT NULL,
    gamets BIGINT NOT NULL,
    result TEXT NOT NULL,
    PRIMARY KEY (playthrough_id, owner_id, event_id)
);

-- The newest save or load moment of each playthrough, so a write after loading an older save is stamped with that
-- save's time, not a later one.
CREATE TABLE timeline (
    playthrough_id TEXT PRIMARY KEY,
    floor_gamets BIGINT NOT NULL,
    -- How many loads this playthrough has seen, so a scan that read before a load writes nothing after it.
    revision BIGINT NOT NULL DEFAULT 0
);
