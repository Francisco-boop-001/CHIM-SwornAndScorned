<?php

/**
 * The plugin's own tables: ledgers, affinity, cast, read marks, waiting lines, jobs, pacing and save rewinds.
 *
 * This replaces server/tables.php, server/store.php and the eventlog parts of server/queue.php of the CHIM (Legacy)
 * version. Ledgers live in plugin_sworn_and_scorned.ledgers instead of core_npc_master.plugin_extended_data.
 *
 * Every write that follows saves is stamped with now(), the moment CHIM's save-aware store would use, so a load
 * removes exactly what was written after the loaded moment.
 */
declare(strict_types=1);

namespace SwornAndScorned;

use Chim\Managers\PluginManager\Api\PluginContext;

require_once __DIR__ . '/../lib/bootstrap.php';

final class Store
{
    // Ledger versions kept per owner; save.loaded can go back this far.
    private const KEEP_VERSIONS = 64;
    // A claimed job may run this long before another run may take it over.
    private const LEASE_SECONDS = 300;
    // Judged lines kept per owner, so a load before their judgement can judge them again.
    private const KEEP_JUDGED_LINES = 200;
    // CHIM (Legacy) kept relationship affinity within this range.
    private const AFFINITY_LIMIT = 100;

    /** The stamp of the last version commit() wrote. */
    public ?int $lastStamp = null;

    public function __construct(private readonly PluginContext $context)
    {
    }

    private function table(string $name): string
    {
        return $this->context->database()->table($name);
    }

    /**
     * The playthrough as lib/ names it in a letter: a number of at most 19 digits, as CHIM (Legacy) profile scopes
     * were. CHIM playthrough ids are UUIDs, so the scope is the first 60 bits of the id's SHA-256, plus one so it never
     * starts with 0. It is stable for a playthrough and differs between playthroughs.
     */
    public static function scope(string $playthroughId): string
    {
        return (string) (hexdec(substr(hash('sha256', $playthroughId), 0, 15)) + 1);
    }

    /** The active playthrough with the player's name, or null before a save is loaded. */
    public function playthrough(): ?array
    {
        $playthrough = $this->context->core()->playthrough();
        if ($playthrough === null) {
            return null;
        }
        return ['id' => (string) $playthrough['id'], 'gamets' => (int) $playthrough['gamets'], 'player_name' => (string) $this->context->core()->player()->summary()['name']];
    }

    /**
     * The game time to stamp a write with: the newest of the last load and the newest event. After loading an older
     * save this is that save's time, because the load cut the later events; core()->playthrough()['gamets'] still
     * counts the newest save ever made, which may be later.
     */
    public function now(string $playthroughId): int
    {
        $row = $this->context->database()->fetchOne('SELECT floor_gamets FROM ' . $this->table('timeline') . ' WHERE playthrough_id = ?', [$playthroughId]);
        $newest = $this->context->core()->events()->recent([], 1)[0]['gamets'] ?? 0;
        return max((int) ($row['floor_gamets'] ?? 0), (int) $newest);
    }

    /**
     * Take this playthrough's timeline lock until the transaction ends: shared for a write, exclusive for a save or a
     * load, so a write lands wholly before or after the cut, as core's save-aware store does with core_timeline_control.
     */
    private function lockTimeline(string $playthroughId, bool $cut): void
    {
        $this->context->database()->fetchOne(
            'SELECT 1 AS locked FROM (SELECT ' . ($cut ? 'pg_advisory_xact_lock' : 'pg_advisory_xact_lock_shared') . "(hashtext('sworn-and-scorned'), hashtext(?))) AS l",
            [$playthroughId]
        );
    }

    /** @return list<int> character ids of the cast in this playthrough */
    public function cast(string $playthroughId): array
    {
        $rows = $this->context->database()->fetchAll('SELECT character_id FROM ' . $this->table('cast_members') . ' WHERE playthrough_id = ? ORDER BY character_id', [$playthroughId]);
        return array_map(static fn (array $row): int => (int) $row['character_id'], $rows);
    }

    /** Replace this playthrough's cast. Owners that leave the cast lose their waiting lines and read marks. */
    public function saveCast(string $playthroughId, array $characterIds): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $characterIds), static fn (int $id): bool => $id > 0)));
        $database = $this->context->database();
        $database->transactional(function () use ($database, $playthroughId, $ids): void {
            $database->execute('DELETE FROM ' . $this->table('cast_members') . ' WHERE playthrough_id = ?', [$playthroughId]);
            foreach ($ids as $id) {
                $database->execute('INSERT INTO ' . $this->table('cast_members') . ' (playthrough_id, character_id) VALUES (?, ?)', [$playthroughId, $id]);
            }
            $keep = '{' . implode(',', $ids) . '}';
            foreach (['marks', 'lines'] as $table) {
                $database->execute('DELETE FROM ' . $this->table($table) . ' WHERE playthrough_id = ? AND NOT (owner_id = ANY(?::bigint[]))' . ($table === 'lines' ? ' AND job_id IS NULL' : ''), [$playthroughId, $keep]);
            }
        });
    }

    /** The current ledger of one owner, normalized; empty when none was written yet. */
    public function ledger(string $playthroughId, int $ownerId): array
    {
        $row = $this->context->database()->fetchOne(
            'SELECT ledger::text AS ledger FROM ' . $this->table('ledgers') . ' WHERE playthrough_id = ? AND owner_id = ? ORDER BY gamets DESC, id DESC LIMIT 1',
            [$playthroughId, $ownerId]
        );
        $raw = $row === null ? null : json_decode((string) $row['ledger'], true, 512, JSON_THROW_ON_ERROR);
        return normalizeLedger($raw, $playthroughId);
    }

    /**
     * Every owner with a ledger in this playthrough. An owner whose stored ledger does not validate has ledger null.
     *
     * @return list<array{owner_id: int, ledger: ?array}>
     */
    public function ledgers(string $playthroughId): array
    {
        $rows = $this->context->database()->fetchAll(
            'SELECT DISTINCT ON (owner_id) owner_id, ledger::text AS ledger FROM ' . $this->table('ledgers')
                . ' WHERE playthrough_id = ? ORDER BY owner_id, gamets DESC, id DESC',
            [$playthroughId]
        );
        $ledgers = [];
        foreach ($rows as $row) {
            try {
                $ledgers[] = ['owner_id' => (int) $row['owner_id'], 'ledger' => normalizeLedger(json_decode((string) $row['ledger'], true, 512, JSON_THROW_ON_ERROR), $playthroughId)];
            } catch (\Throwable) {
                sasLog('lore_owner_invalid', 'warning', ['npc_id' => (int) $row['owner_id']]);
                $ledgers[] = ['owner_id' => (int) $row['owner_id'], 'ledger' => null];
            }
        }
        return $ledgers;
    }

    /**
     * Lock the owner, apply $mutate to its fresh ledger and store the result as a new version.
     *
     * $check runs under the lock before the mutation and returns null to go on or a status to stop with. The version is
     * stamped with now(), read under the timeline lock; $gamets overrides it only for probes. A nonzero affinity delta
     * is added toward $counterpartKey, and the lines of job $judgedJob are marked judged at the stamp, in the same
     * transaction. Returns committed, or the status that stopped it; lastStamp holds the stamp of a commit.
     *
     * @param callable(array $ledger): array{status: string, ledger: array} $mutate
     * @param (callable(): ?string)|null $check
     */
    public function commit(string $playthroughId, int $ownerId, ?int $gamets, callable $mutate, ?callable $check = null, ?string $counterpartKey = null, ?int $judgedJob = null): string
    {
        $database = $this->context->database();
        return $database->transactional(function () use ($database, $playthroughId, $ownerId, $gamets, $mutate, $check, $counterpartKey, $judgedJob): string {
            $this->lockTimeline($playthroughId, false);
            $gamets ??= $this->now($playthroughId);
            $database->execute('INSERT INTO ' . $this->table('owner_locks') . ' (playthrough_id, owner_id) VALUES (?, ?) ON CONFLICT DO NOTHING', [$playthroughId, $ownerId]);
            $database->fetchOne('SELECT owner_id FROM ' . $this->table('owner_locks') . ' WHERE playthrough_id = ? AND owner_id = ? FOR UPDATE', [$playthroughId, $ownerId]);
            if (($this->context->core()->playthrough()['id'] ?? null) !== $playthroughId) {
                return 'playthrough_changed';
            }
            if ($check !== null && ($stop = $check()) !== null) {
                return $stop;
            }
            $result = $mutate($this->ledger($playthroughId, $ownerId));
            if (($result['status'] ?? null) !== 'applied') {
                return (string) ($result['status'] ?? 'commit_rejected');
            }
            $database->execute(
                'INSERT INTO ' . $this->table('ledgers') . ' (playthrough_id, owner_id, gamets, ledger) VALUES (?, ?, ?, ?::jsonb)',
                [$playthroughId, $ownerId, $gamets, json_encode($result['ledger'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]
            );
            $database->execute(
                'DELETE FROM ' . $this->table('ledgers') . ' WHERE playthrough_id = ? AND owner_id = ? AND id <= ('
                    . 'SELECT id FROM ' . $this->table('ledgers') . ' WHERE playthrough_id = ? AND owner_id = ? ORDER BY id DESC OFFSET ' . self::KEEP_VERSIONS . ' LIMIT 1)',
                [$playthroughId, $ownerId, $playthroughId, $ownerId]
            );
            $delta = (int) ($result['affinity_delta'] ?? 0);
            if ($delta !== 0 && $counterpartKey !== null) {
                // CHIM has no affinity a plugin can change, so the plugin keeps its own (see affinity()).
                $database->execute(
                    'INSERT INTO ' . $this->table('affinity') . ' (playthrough_id, owner_id, counterpart_key, delta, transitions, gamets) VALUES (?, ?, ?, ?, ?, ?)',
                    [$playthroughId, $ownerId, $counterpartKey, $delta, implode(' ', $result['transitions'] ?? []), $gamets]
                );
            }
            if ($judgedJob !== null) {
                $database->execute('UPDATE ' . $this->table('lines') . ' SET judged_gamets = ? WHERE playthrough_id = ? AND owner_id = ? AND job_id = ?', [$gamets, $playthroughId, $ownerId, $judgedJob]);
            }
            if ($delta !== 0 || ($result['transitions'] ?? []) !== []) {
                sasLog('ledger_transitions', 'info', ['owner_npc_id' => $ownerId, 'transitions' => count($result['transitions'] ?? []), 'affinity_delta' => $delta]);
            }
            $this->lastStamp = $gamets;
            return 'committed';
        });
    }

    /** The newest dialogue event read for an owner, or null when it was never read. */
    public function mark(string $playthroughId, int $ownerId): ?int
    {
        $row = $this->context->database()->fetchOne('SELECT last_event_id FROM ' . $this->table('marks') . ' WHERE playthrough_id = ? AND owner_id = ?', [$playthroughId, $ownerId]);
        return $row === null ? null : (int) $row['last_event_id'];
    }

    public function setMark(string $playthroughId, int $ownerId, int $eventId): void
    {
        $this->context->database()->execute(
            'INSERT INTO ' . $this->table('marks') . ' AS m (playthrough_id, owner_id, last_event_id) VALUES (?, ?, ?)'
                . ' ON CONFLICT (playthrough_id, owner_id) DO UPDATE SET last_event_id = GREATEST(m.last_event_id, EXCLUDED.last_event_id)',
            [$playthroughId, $ownerId, $eventId]
        );
    }

    /** Store one witnessed line for an owner; a line read twice is kept once. */
    public function addLine(string $playthroughId, int $ownerId, array $line, string $counterpartKey, string $counterpartName): void
    {
        $this->context->database()->execute(
            'INSERT INTO ' . $this->table('lines') . ' (playthrough_id, owner_id, event_id, gamets, counterpart_key, counterpart_name, line)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?::jsonb) ON CONFLICT DO NOTHING',
            [$playthroughId, $ownerId, $line['event_id'], (int) $line['gamets'], $counterpartKey, $counterpartName, json_encode($line, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]
        );
    }

    /** @return list<array{event_id: int, counterpart_key: string, counterpart_name: string, gamets: int, age: int}> waiting lines of one owner, oldest first */
    public function waitingLines(string $playthroughId, int $ownerId): array
    {
        $rows = $this->context->database()->fetchAll(
            'SELECT event_id, counterpart_key, counterpart_name, gamets, EXTRACT(EPOCH FROM now() - seen_at)::int AS age FROM ' . $this->table('lines')
                . ' WHERE playthrough_id = ? AND owner_id = ? AND job_id IS NULL AND judged_gamets IS NULL ORDER BY event_id',
            [$playthroughId, $ownerId]
        );
        return array_map(static fn (array $row): array => [
            'event_id' => (int) $row['event_id'], 'counterpart_key' => (string) $row['counterpart_key'],
            'counterpart_name' => (string) $row['counterpart_name'], 'gamets' => (int) $row['gamets'], 'age' => (int) $row['age'],
        ], $rows);
    }

    /** Queue one settled segment as a job and hand its lines to it. */
    public function queueJob(string $playthroughId, int $ownerId, string $ownerName, array $segment, string $backend): void
    {
        $database = $this->context->database();
        $eventIds = '{' . implode(',', array_map('intval', $segment['event_ids'])) . '}';
        $database->transactional(function () use ($database, $playthroughId, $ownerId, $ownerName, $segment, $backend, $eventIds): void {
            $row = $database->fetchOne(
                'INSERT INTO ' . $this->table('jobs') . ' (playthrough_id, owner_id, owner_name, counterpart_key, counterpart_name, event_ids, gamets, backend)'
                    . ' VALUES (?, ?, ?, ?, ?, ?::bigint[], ?, ?) ON CONFLICT DO NOTHING RETURNING id',
                [$playthroughId, $ownerId, $ownerName, $segment['counterpart_key'], $segment['counterpart_name'], $eventIds, $segment['gamets'], $backend]
            );
            if ($row !== null) {
                $database->execute(
                    'UPDATE ' . $this->table('lines') . ' SET job_id = ? WHERE playthrough_id = ? AND owner_id = ? AND event_id = ANY(?::bigint[])',
                    [(int) $row['id'], $playthroughId, $ownerId, $eventIds]
                );
            }
        });
    }

    /** Claim the oldest due job; an owner's jobs run in order, so its ledger stays chronological. */
    public function claimJob(string $playthroughId): ?array
    {
        $jobs = $this->table('jobs');
        $row = $this->context->database()->fetchOne(
            "UPDATE {$jobs} SET status = 'running', lease_until = now() + make_interval(secs => " . self::LEASE_SECONDS . ")
             WHERE id = (
                 SELECT j.id FROM {$jobs} j
                 WHERE j.playthrough_id = ?
                   AND ((j.status = 'pending' AND j.next_attempt_at <= now()) OR (j.status = 'running' AND j.lease_until < now()))
                   AND NOT EXISTS (
                       SELECT 1 FROM {$jobs} o
                       WHERE o.playthrough_id = j.playthrough_id AND o.owner_id = j.owner_id
                         AND o.id < j.id AND o.status <> 'failed')
                 ORDER BY j.id FOR UPDATE SKIP LOCKED LIMIT 1)
             RETURNING id, playthrough_id, owner_id, owner_name, counterpart_key, counterpart_name, event_ids::text AS event_ids, gamets, backend, failures",
            [$playthroughId]
        );
        if ($row === null) {
            return null;
        }
        $inner = trim((string) $row['event_ids'], '{}');
        return [
            'id' => (int) $row['id'],
            'playthrough_id' => (string) $row['playthrough_id'],
            'owner_npc_id' => (int) $row['owner_id'],
            'owner_name' => (string) $row['owner_name'],
            'counterpart_key' => (string) $row['counterpart_key'],
            'counterpart_name' => (string) $row['counterpart_name'],
            'event_ids' => $inner === '' ? [] : array_map('intval', explode(',', $inner)),
            'gamets' => (int) $row['gamets'],
            'backend' => (string) $row['backend'],
            'failures' => (int) $row['failures'],
        ];
    }

    /** The stored lines of a job, in event order. */
    public function jobLines(array $job): array
    {
        $rows = $this->context->database()->fetchAll(
            'SELECT line::text AS line FROM ' . $this->table('lines') . ' WHERE playthrough_id = ? AND owner_id = ? AND job_id = ? ORDER BY event_id',
            [$job['playthrough_id'], $job['owner_npc_id'], $job['id']]
        );
        return array_map(static fn (array $row): array => json_decode((string) $row['line'], true, 64, JSON_THROW_ON_ERROR), $rows);
    }

    /**
     * Record how a job ended: remove it, retry it later (maybe on the other backend) or keep it as failed.
     *
     * $committed says the job wrote a ledger version. Its lines stay, marked judged by commit(), so a load before that
     * version can judge them again; a line a load already reset waits again. A job whose version was written by an
     * earlier, interrupted run (a replay) keeps its lines judged now. The lines of other finished jobs go.
     */
    public function finishJob(array $job, array $result, bool $fallbackAvailable, bool $committed = false): void
    {
        $database = $this->context->database();
        $jobs = $this->table('jobs');
        if ($result['outcome'] === 'paused') {
            $database->execute("UPDATE {$jobs} SET status = 'pending', lease_until = NULL, next_attempt_at = now() + interval '30 seconds', last_error = ? WHERE id = ?", [$result['reason'], $job['id']]);
            return;
        }
        if (in_array($result['outcome'], ['done', 'stale'], true)) {
            $lines = $this->table('lines');
            $database->transactional(function () use ($database, $jobs, $lines, $job, $result, $committed): void {
                $this->lockTimeline($job['playthrough_id'], false);
                $key = [$job['playthrough_id'], $job['owner_npc_id']];
                $replay = $result['outcome'] === 'done' && $result['reason'] === 'replay';
                if ($committed || $replay) {
                    if ($replay) {
                        // The version an interrupted run wrote holds these lines. Under the lock, check it still does (a
                        // load may have removed it), and mark the lines judged at its stamp, keeping a mark commit() set.
                        $current = $database->fetchOne(
                            'SELECT gamets, ledger::text AS ledger FROM ' . $this->table('ledgers') . ' WHERE playthrough_id = ? AND owner_id = ? ORDER BY gamets DESC, id DESC LIMIT 1',
                            $key
                        );
                        $held = false;
                        if ($current !== null) {
                            try {
                                $ledger = normalizeLedger(json_decode((string) $current['ledger'], true, 512, JSON_THROW_ON_ERROR), $job['playthrough_id']);
                                $held = isReplay($ledger, $job['event_ids']) || writtenSourceState($ledger, $this->jobLines($job)) === 'replay';
                            } catch (\Throwable) {
                            }
                        }
                        if ($held) {
                            $database->execute("UPDATE {$lines} SET judged_gamets = COALESCE(judged_gamets, ?) WHERE playthrough_id = ? AND owner_id = ? AND job_id = ?", [(int) $current['gamets'], ...$key, $job['id']]);
                        } else {
                            $database->execute("UPDATE {$lines} SET judged_gamets = NULL WHERE playthrough_id = ? AND owner_id = ? AND job_id = ?", [...$key, $job['id']]);
                        }
                    }
                    $database->execute("UPDATE {$lines} SET job_id = NULL WHERE playthrough_id = ? AND owner_id = ? AND job_id = ?", [...$key, $job['id']]);
                    $database->execute(
                        "DELETE FROM {$lines} WHERE playthrough_id = ? AND owner_id = ? AND judged_gamets IS NOT NULL AND event_id <= ("
                            . "SELECT event_id FROM {$lines} WHERE playthrough_id = ? AND owner_id = ? AND judged_gamets IS NOT NULL ORDER BY event_id DESC OFFSET " . self::KEEP_JUDGED_LINES . ' LIMIT 1)',
                        [...$key, ...$key]
                    );
                } else {
                    $database->execute("DELETE FROM {$lines} WHERE playthrough_id = ? AND owner_id = ? AND job_id = ?", [...$key, $job['id']]);
                }
                $database->execute("DELETE FROM {$jobs} WHERE id = ?", [$job['id']]);
            });
            return;
        }
        $step = nextStep($result['outcome'], $job['failures'] + 1, $job['backend'], $fallbackAvailable);
        if ($step['action'] === 'retry') {
            $database->execute(
                "UPDATE {$jobs} SET status = 'pending', lease_until = NULL, backend = ?, failures = ?,"
                    . ' next_attempt_at = now() + make_interval(secs => ?::double precision), last_error = ? WHERE id = ?',
                [$step['backend'], $step['failures'], $step['delay'], $result['reason'], $job['id']]
            );
            return;
        }
        $database->execute("UPDATE {$jobs} SET status = 'failed', lease_until = NULL, last_error = ? WHERE id = ?", [$result['reason'], $job['id']]);
    }

    /** Put every failed job of this playthrough back in the queue, from its first backend. */
    public function retryFailed(string $playthroughId, string $backend): int
    {
        return $this->context->database()->execute(
            'UPDATE ' . $this->table('jobs') . " SET status = 'pending', failures = 0, backend = ?, next_attempt_at = now(), last_error = NULL WHERE playthrough_id = ? AND status = 'failed'",
            [$backend, $playthroughId]
        );
    }

    /** @return array{pending: int, running: int, failed: int, due: int, errors: list<string>} */
    public function jobCounts(string $playthroughId): array
    {
        $database = $this->context->database();
        $row = $database->fetchOne(
            "SELECT count(*) FILTER (WHERE status = 'pending') AS pending, count(*) FILTER (WHERE status = 'running') AS running,"
                . " count(*) FILTER (WHERE status = 'failed') AS failed,"
                . " count(*) FILTER (WHERE status = 'pending' AND next_attempt_at <= now()) AS due FROM " . $this->table('jobs') . ' WHERE playthrough_id = ?',
            [$playthroughId]
        ) ?? [];
        $errors = $database->fetchAll(
            'SELECT DISTINCT last_error FROM ' . $this->table('jobs') . " WHERE playthrough_id = ? AND status = 'failed' AND last_error IS NOT NULL LIMIT 10",
            [$playthroughId]
        );
        return [
            'pending' => (int) ($row['pending'] ?? 0), 'running' => (int) ($row['running'] ?? 0),
            'failed' => (int) ($row['failed'] ?? 0), 'due' => (int) ($row['due'] ?? 0),
            'errors' => array_map(static fn (array $error): string => (string) $error['last_error'], $errors),
        ];
    }

    /** @return array<int, true> event ids of the letters already taken for one owner */
    public function letterMarks(string $playthroughId, int $ownerId): array
    {
        $marks = [];
        foreach ($this->context->database()->fetchAll('SELECT event_id FROM ' . $this->table('letter_marks') . ' WHERE playthrough_id = ? AND owner_id = ?', [$playthroughId, $ownerId]) as $row) {
            $marks[(int) $row['event_id']] = true;
        }
        return $marks;
    }

    /** Remember that a letter was taken, as a line or refused, so it is read once; a load before $gamets forgets it. */
    public function markLetter(string $playthroughId, int $ownerId, int $eventId, int $gamets, string $result): void
    {
        $this->context->database()->execute(
            'INSERT INTO ' . $this->table('letter_marks') . ' (playthrough_id, owner_id, event_id, gamets, result) VALUES (?, ?, ?, ?, ?) ON CONFLICT DO NOTHING',
            [$playthroughId, $ownerId, $eventId, $gamets, $result]
        );
    }

    /** @return array<int, array{pending: int, running: int, failed: int}> job counts of each owner that has jobs */
    public function jobCountsByOwner(string $playthroughId): array
    {
        $counts = [];
        foreach ($this->context->database()->fetchAll(
            "SELECT owner_id, count(*) FILTER (WHERE status = 'pending') AS pending, count(*) FILTER (WHERE status = 'running') AS running,"
                . " count(*) FILTER (WHERE status = 'failed') AS failed FROM " . $this->table('jobs') . ' WHERE playthrough_id = ? GROUP BY owner_id',
            [$playthroughId]
        ) as $row) {
            $counts[(int) $row['owner_id']] = ['pending' => (int) $row['pending'], 'running' => (int) $row['running'], 'failed' => (int) $row['failed']];
        }
        return $counts;
    }

    /**
     * The affinity of one owner, or of every owner, toward each counterpart it changed for: the running sum of its
     * changes in game-time order, kept within -100..100 at every step as CHIM (Legacy) kept relationship affinity.
     *
     * @return array<int, array<string, array{value: int, changes: int}>> owner id => counterpart key => affinity
     */
    public function affinity(string $playthroughId, ?int $ownerId = null): array
    {
        $sql = 'SELECT owner_id, counterpart_key, delta FROM ' . $this->table('affinity') . ' WHERE playthrough_id = ?';
        $parameters = [$playthroughId];
        if ($ownerId !== null) {
            $sql .= ' AND owner_id = ?';
            $parameters[] = $ownerId;
        }
        $affinity = [];
        foreach ($this->context->database()->fetchAll($sql . ' ORDER BY gamets, id', $parameters) as $row) {
            $entry = $affinity[(int) $row['owner_id']][(string) $row['counterpart_key']] ?? ['value' => 0, 'changes' => 0];
            $entry['value'] = max(-self::AFFINITY_LIMIT, min(self::AFFINITY_LIMIT, $entry['value'] + (int) $row['delta']));
            ++$entry['changes'];
            $affinity[(int) $row['owner_id']][(string) $row['counterpart_key']] = $entry;
        }
        return $affinity;
    }

    /** @return array<string, array{at: int, evidence_count: int, evidence_ref: string}> pacing of one owner by issue id */
    public function pacing(string $playthroughId, int $ownerId): array
    {
        $pacing = [];
        foreach ($this->context->database()->fetchAll('SELECT issue_id, surfaced_at, evidence_count, evidence_ref FROM ' . $this->table('pacing') . ' WHERE playthrough_id = ? AND owner_id = ?', [$playthroughId, $ownerId]) as $row) {
            $pacing[(string) $row['issue_id']] = ['at' => (int) $row['surfaced_at'], 'evidence_count' => (int) $row['evidence_count'], 'evidence_ref' => (string) $row['evidence_ref']];
        }
        return $pacing;
    }

    public function notePacing(string $playthroughId, int $ownerId, array $issue, int $now): void
    {
        $this->context->database()->execute(
            'INSERT INTO ' . $this->table('pacing') . ' (playthrough_id, owner_id, issue_id, surfaced_at, evidence_count, evidence_ref) VALUES (?, ?, ?, ?, ?, ?)'
                . ' ON CONFLICT (playthrough_id, owner_id, issue_id) DO UPDATE SET surfaced_at = EXCLUDED.surfaced_at, evidence_count = EXCLUDED.evidence_count, evidence_ref = EXCLUDED.evidence_ref',
            [$playthroughId, $ownerId, $issue['id'], $now, count($issue['evidence']), $issue['evidence'][array_key_last($issue['evidence'])]['ref'] ?? '']
        );
    }

    /**
     * Cut what a save or load left behind: ledger versions, affinity changes, letter marks, lines and jobs after its
     * moment, as core cuts its save-aware store on both. Lines from before it whose judgement was written after it wait
     * again, so they are judged anew. A load also forgets the reminder pacing and moves the stamp floor; a save does neither.
     */
    public function rewind(string $playthroughId, int $gamets, bool $load = true): void
    {
        $database = $this->context->database();
        $database->transactional(function () use ($database, $playthroughId, $gamets, $load): void {
            $this->lockTimeline($playthroughId, true);
            $database->execute('DELETE FROM ' . $this->table('ledgers') . ' WHERE playthrough_id = ? AND gamets > ?', [$playthroughId, $gamets]);
            $database->execute('DELETE FROM ' . $this->table('letter_marks') . ' WHERE playthrough_id = ? AND gamets > ?', [$playthroughId, $gamets]);
            $database->execute('DELETE FROM ' . $this->table('affinity') . ' WHERE playthrough_id = ? AND gamets > ?', [$playthroughId, $gamets]);
            $database->execute('DELETE FROM ' . $this->table('lines') . ' WHERE playthrough_id = ? AND gamets > ?', [$playthroughId, $gamets]);
            $database->execute('UPDATE ' . $this->table('lines') . ' SET judged_gamets = NULL WHERE playthrough_id = ? AND judged_gamets > ?', [$playthroughId, $gamets]);
            $database->execute('DELETE FROM ' . $this->table('jobs') . ' WHERE playthrough_id = ? AND gamets > ?', [$playthroughId, $gamets]);
            // Earlier lines of a removed job wait again for a new one.
            $database->execute(
                'UPDATE ' . $this->table('lines') . ' SET job_id = NULL WHERE playthrough_id = ? AND job_id IS NOT NULL AND job_id NOT IN (SELECT id FROM ' . $this->table('jobs') . ')',
                [$playthroughId]
            );
            if ($load) {
                // Only a load moves the floor. A new game's save.created may still carry the previous game's time, so
                // core takes no save point from it; a save's own cut never needs a floor, since saves follow the clock.
                $database->execute('DELETE FROM ' . $this->table('pacing') . ' WHERE playthrough_id = ?', [$playthroughId]);
                $database->execute(
                    'INSERT INTO ' . $this->table('timeline') . ' AS t (playthrough_id, floor_gamets, revision) VALUES (?, ?, 1)'
                        . ' ON CONFLICT (playthrough_id) DO UPDATE SET floor_gamets = EXCLUDED.floor_gamets, revision = t.revision + 1',
                    [$playthroughId, $gamets]
                );
            }
        });
    }

    /** How many loads this playthrough has seen; scan() checks it did not change while it read. */
    public function revision(string $playthroughId): int
    {
        return (int) ($this->context->database()->fetchOne('SELECT revision FROM ' . $this->table('timeline') . ' WHERE playthrough_id = ?', [$playthroughId])['revision'] ?? 0);
    }

    /**
     * Run $writes under the shared timeline lock, but only when no load happened since $revision was read, so what was
     * read before a load is never written after it. Returns whether the writes ran.
     */
    public function unlessLoaded(string $playthroughId, int $revision, callable $writes): bool
    {
        return $this->context->database()->transactional(function () use ($playthroughId, $revision, $writes): bool {
            $this->lockTimeline($playthroughId, false);
            if ($this->revision($playthroughId) !== $revision) {
                return false;
            }
            $writes();
            return true;
        });
    }

    /** Delete every row of a deleted playthrough. */
    public function forgetPlaythrough(string $playthroughId): void
    {
        $database = $this->context->database();
        $database->transactional(function () use ($database, $playthroughId): void {
            foreach (['ledgers', 'affinity', 'owner_locks', 'cast_members', 'marks', 'letter_marks', 'lines', 'jobs', 'pacing', 'timeline'] as $table) {
                $database->execute('DELETE FROM ' . $this->table($table) . ' WHERE playthrough_id = ?', [$playthroughId]);
            }
        });
    }

    /** @return list<array{created_at: string, level: string, event: string, fields: array}> newest first */
    public function activity(int $limit): array
    {
        $rows = $this->context->database()->fetchAll(
            "SELECT to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS created_at, level, event, fields::text AS fields FROM "
                . $this->table('activity') . ' ORDER BY id DESC LIMIT ' . max(1, min($limit, 200))
        );
        return array_map(static fn (array $row): array => [
            'created_at' => (string) $row['created_at'], 'level' => (string) $row['level'], 'event' => (string) $row['event'],
            'fields' => json_decode((string) $row['fields'], true) ?: [],
        ], $rows);
    }
}
