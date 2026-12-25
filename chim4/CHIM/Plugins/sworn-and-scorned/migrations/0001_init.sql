-- Sworn & Scorned for CHIM. Runs in the plugin's own schema, plugin_sworn_and_scorned.

-- One ledger version per change of an NPC owner's issues. The newest row is the current ledger. Older rows let
-- save.loaded go back to the ledger of the loaded moment (rows with a later gamets are deleted).
CREATE TABLE ledgers (
    id BIGSERIAL PRIMARY KEY,
    playthrough_id TEXT NOT NULL,
    owner_id BIGINT NOT NULL,
    gamets BIGINT NOT NULL,
    ledger JSONB NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX ledgers_current ON ledgers (playthrough_id, owner_id, id DESC);

-- One row per owner, locked while a ledger change commits.
CREATE TABLE owner_locks (
    playthrough_id TEXT NOT NULL,
    owner_id BIGINT NOT NULL,
    PRIMARY KEY (playthrough_id, owner_id)
);

-- The NPCs whose conversations are tracked, per playthrough.
CREATE TABLE cast_members (
    playthrough_id TEXT NOT NULL,
    character_id BIGINT NOT NULL,
    PRIMARY KEY (playthrough_id, character_id)
);

-- The newest dialogue event read for each tracked owner.
CREATE TABLE marks (
    playthrough_id TEXT NOT NULL,
    owner_id BIGINT NOT NULL,
    last_event_id BIGINT NOT NULL,
    PRIMARY KEY (playthrough_id, owner_id)
);

-- Lines an owner witnessed, waiting for their exchange to settle (job_id NULL) or held by a job.
CREATE TABLE lines (
    playthrough_id TEXT NOT NULL,
    owner_id BIGINT NOT NULL,
    event_id BIGINT NOT NULL,
    gamets BIGINT NOT NULL,
    counterpart_key TEXT NOT NULL,
    counterpart_name TEXT NOT NULL,
    line JSONB NOT NULL,
    seen_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    job_id BIGINT,
    PRIMARY KEY (playthrough_id, owner_id, event_id)
);
CREATE INDEX lines_pending ON lines (playthrough_id, owner_id, event_id) WHERE job_id IS NULL;

-- One evaluation per owner and counterpart segment, processed in order per owner.
CREATE TABLE jobs (
    id BIGSERIAL PRIMARY KEY,
    playthrough_id TEXT NOT NULL,
    owner_id BIGINT NOT NULL,
    owner_name TEXT NOT NULL,
    counterpart_key TEXT NOT NULL,
    counterpart_name TEXT NOT NULL,
    event_ids BIGINT[] NOT NULL,
    gamets BIGINT NOT NULL,
    backend TEXT NOT NULL DEFAULT 'llm',
    status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'running', 'failed')),
    failures INT NOT NULL DEFAULT 0,
    next_attempt_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    lease_until TIMESTAMPTZ,
    last_error TEXT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (playthrough_id, owner_id, event_ids)
);

-- When an issue was last put into a prompt, so it is not repeated every line.
CREATE TABLE pacing (
    playthrough_id TEXT NOT NULL,
    owner_id BIGINT NOT NULL,
    issue_id TEXT NOT NULL,
    surfaced_at BIGINT NOT NULL,
    evidence_count INT NOT NULL,
    evidence_ref TEXT NOT NULL DEFAULT '',
    PRIMARY KEY (playthrough_id, owner_id, issue_id)
);

-- The newest safe log records (ids, codes and counts only) for the Recent Activity list.
CREATE TABLE activity (
    id BIGSERIAL PRIMARY KEY,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    level TEXT NOT NULL,
    event TEXT NOT NULL,
    fields JSONB NOT NULL
);
