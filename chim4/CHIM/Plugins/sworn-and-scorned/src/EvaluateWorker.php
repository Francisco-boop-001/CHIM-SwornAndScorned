<?php

/**
 * The evaluate worker: reads what tracked NPCs heard, queues settled exchanges, judges them and seeds lore grudges.
 *
 * It replaces the CHIM (Legacy) daemon (server/worker.php, launcher.php and the scan in queue.php). CHIM's worker
 * supervisor runs it every interval_seconds; one run scans, then works through due jobs until its limits.
 */
declare(strict_types=1);

namespace SwornAndScorned;

use Chim\Managers\PluginManager\Api\Core\CoreService;
use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\WorkerInterface;
use Chim\Managers\PluginManager\Api\WorkerLimits;
use Chim\Managers\PluginManager\Api\WorkerReport;

require_once __DIR__ . '/../lib/bootstrap.php';

final class EvaluateWorker implements WorkerInterface
{
    public const NAME = 'evaluate';
    // Lines read per owner and run; core keeps the newest first.
    private const SCAN_LIMIT = 100;
    // Lore seeds are checked at most this often, in real seconds.
    private const LORE_INTERVAL_SECONDS = 60;

    private readonly Store $store;

    public function __construct(private readonly PluginContext $context)
    {
        $this->store = new Store($context);
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Judges what tracked NPCs heard and keeps their grievances and promises.';
    }

    public function pendingUnits(): int
    {
        if ($this->context->setting('enabled') !== true) {
            return 0;
        }
        $playthrough = $this->context->core()->playthrough();
        return $playthrough === null ? 0 : $this->store->jobCounts((string) $playthrough['id'])['due'];
    }

    public function run(WorkerLimits $limits): WorkerReport
    {
        if ($this->context->setting('enabled') !== true) {
            return WorkerReport::idle($this->name(), 'disabled');
        }
        $playthrough = $this->store->playthrough();
        if ($playthrough === null) {
            return WorkerReport::idle($this->name(), 'no_playthrough');
        }
        $queued = $this->scan($playthrough);
        if ($queued > 0) {
            sasLog('jobs_queued', 'debug', ['jobs' => $queued]);
        }
        $this->seedLore($playthrough);

        $report = new WorkerReport($this->name());
        $attempted = 0;
        while (!$limits->reached($attempted)) {
            $job = $this->store->claimJob($playthrough['id']);
            if ($job === null) {
                break;
            }
            ++$attempted;
            $this->runJob($job);
            ++$report->unitsDone;
        }
        return $report->finish($this->store->jobCounts($playthrough['id'])['due']);
    }

    /** Evaluate one job and record how it ended, as workerTick() in server/queue.php did. */
    private function runJob(array $job): void
    {
        $started = hrtime(true);
        try {
            $result = processJob($job, new JobRunner($this->context, $this->store, $job), static function () use (&$job): void {
                // Keep the backend actually used even if evaluation or the commit later throws.
                $job['backend'] = 'llm';
                $job['failures'] = 0;
            });
        } catch (\Throwable) {
            $result = ['outcome' => 'retry', 'reason' => 'internal_error'];
        }
        $this->store->finishJob($job, $result, true);
        sasLog('job_finished', $result['outcome'] === 'failed' ? 'warning' : 'info', [
            'job_id' => $job['id'], 'owner_npc_id' => $job['owner_npc_id'], 'outcome' => $result['outcome'],
            'reason' => $result['reason'], 'backend' => $job['backend'], 'failures' => $job['failures'],
            'duration_ms' => (int) ((hrtime(true) - $started) / 1000000),
        ]);
    }

    /**
     * Read the spoken lines each cast member witnessed since its mark, keep the ones between it and one counterpart,
     * and queue every settled segment. Returns the jobs queued.
     *
     * The first read of an owner only sets its mark: earlier talk is not judged, as in the CHIM (Legacy) version.
     */
    private function scan(array $playthrough): int
    {
        $pt = $playthrough['id'];
        $narrator = mb_strtolower($this->context->core()->narrator()->name());
        $backend = $this->context->setting('use_decision_model') === true ? 'decisions' : 'llm';
        $queued = 0;
        foreach ($this->store->cast($pt) as $ownerId) {
            $owner = $this->context->core()->npcs()->get($ownerId);
            if ($owner === null) {
                continue;
            }
            $ownerName = (string) $owner['name'];
            $mark = $this->store->mark($pt, $ownerId);
            $heard = array_reverse($this->context->core()->speech()->recent($ownerId, self::SCAN_LIMIT));
            $newest = $mark ?? 0;
            foreach ($heard as $spoken) {
                $newest = max($newest, (int) $spoken['eventId']);
                if ($mark === null || $spoken['eventId'] <= $mark) {
                    continue;
                }
                $this->keepLine($pt, $ownerId, $ownerName, $spoken, $playthrough['player_name'], $narrator);
            }
            $this->store->setMark($pt, $ownerId, $newest);
            $queued += $this->queueSettled($pt, $ownerId, $ownerName, $backend);
        }
        return $queued;
    }

    /**
     * Store one line for this owner when it is between the owner and one counterpart.
     *
     * The owner's own line counts toward the one it spoke to. Another speaker's line counts toward that speaker when
     * it was addressed to the owner or to nobody in particular. Narrator lines never count.
     */
    private function keepLine(string $pt, int $ownerId, string $ownerName, array $spoken, string $playerName, string $narrator): void
    {
        $speakerName = trim((string) ($spoken['speakerName'] ?? ''));
        $listenerName = trim((string) ($spoken['listenerName'] ?? ''));
        $text = trim((string) $spoken['text']);
        if ($spoken['speaker'] === null || $speakerName === '' || $text === '' || mb_strtolower($speakerName) === $narrator) {
            return;
        }
        if ($spoken['speaker'] === $ownerId) {
            if ($listenerName === '' || strcasecmp($listenerName, $ownerName) === 0) {
                return;
            }
            $counterpartName = $listenerName;
            $counterpartKey = strcasecmp($listenerName, $playerName) === 0 ? 'player' : $this->npcKey($listenerName);
        } else {
            if ($listenerName !== '' && strcasecmp($listenerName, $ownerName) !== 0) {
                return;
            }
            $counterpartName = $speakerName;
            $counterpartKey = $spoken['speaker'] === CoreService::PLAYER ? 'player' : (is_int($spoken['speaker']) ? 'npc:' . $spoken['speaker'] : null);
        }
        if ($counterpartKey === null) {
            return;
        }
        $line = [
            'event_id' => (int) $spoken['eventId'],
            'gamets' => (float) $spoken['gamets'],
            'type' => 'chat',
            'speaker' => $speakerName,
            'listener' => $listenerName,
            'people' => [$ownerName],
            'text' => $text,
            'localts' => time(),
        ];
        $this->store->addLine($pt, $ownerId, $line, $counterpartKey, $counterpartName);
    }

    /**
     * Queue the owner's waiting segments, oldest first. A segment is settled when another counterpart followed it,
     * when it holds SETTLE_LINES lines or when its last line is SETTLE_SECONDS old. The first unsettled segment
     * holds back the later ones, so the owner's ledger stays in order.
     */
    private function queueSettled(string $pt, int $ownerId, string $ownerName, string $backend): int
    {
        $segments = [];
        foreach ($this->store->waitingLines($pt, $ownerId) as $line) {
            $last = array_key_last($segments);
            if ($last === null || $segments[$last]['counterpart_key'] !== $line['counterpart_key']) {
                $segments[] = ['counterpart_key' => $line['counterpart_key'], 'counterpart_name' => $line['counterpart_name'], 'event_ids' => [], 'gamets' => 0, 'age' => 0];
                $last = array_key_last($segments);
            }
            $segments[$last]['event_ids'][] = $line['event_id'];
            $segments[$last]['gamets'] = max($segments[$last]['gamets'], $line['gamets']);
            $segments[$last]['age'] = $line['age'];
        }
        $queued = 0;
        foreach ($segments as $index => $segment) {
            $settled = $index < array_key_last($segments) || count($segment['event_ids']) >= SETTLE_LINES || $segment['age'] >= SETTLE_SECONDS;
            if (!$settled) {
                break;
            }
            $this->store->queueJob($pt, $ownerId, $ownerName, $segment, $backend);
            ++$queued;
        }
        return $queued;
    }

    /** The key of the one NPC with exactly this name, or null when none or several share it. */
    private function npcKey(string $name): ?string
    {
        $id = $this->uniqueNpcId($name);
        return $id === null ? null : 'npc:' . $id;
    }

    private function uniqueNpcId(string $name): ?int
    {
        if (mb_strlen($name) > 100) {
            return null;
        }
        $matches = array_values(array_filter($this->context->core()->npcs()->list($name, 20, 0), static fn (array $npc): bool => strcasecmp((string) $npc['name'], $name) === 0));
        return count($matches) === 1 ? (int) $matches[0]['characterId'] : null;
    }

    /**
     * Add the shipped lore grudges to every owner NPC CHIM knows, as seedLoreOnce() in server/queue.php did.
     * Owners need not be in the cast; an unknown or shared name waits for a later run.
     */
    private function seedLore(array $playthrough): void
    {
        $store = $this->context->globalStore();
        $key = 'lore_checked_at:' . $playthrough['id'];
        if (time() - (int) $store->get($key, 0) < self::LORE_INTERVAL_SECONDS) {
            return;
        }
        $store->set($key, time());
        try {
            $seeds = validateSeedFile(json_decode((string) file_get_contents(__DIR__ . '/../assets/lore_grudges.json'), true, 512, JSON_THROW_ON_ERROR));
        } catch (\Throwable) {
            sasLog('lore_seeds_invalid', 'error');
            return;
        }
        $byOwner = [];
        foreach ($seeds as $seed) {
            $byOwner[$seed['owner']][] = $seed;
        }
        $resolve = fn (string $counterpart): ?string => str_starts_with($counterpart, 'daedra:') ? $counterpart : $this->npcKey($counterpart);
        foreach ($byOwner as $ownerName => $ownerSeeds) {
            $ownerId = $this->uniqueNpcId((string) $ownerName);
            if ($ownerId === null) {
                continue;
            }
            try {
                $seeded = $this->store->ledger($playthrough['id'], $ownerId)['seeded'];
            } catch (\Throwable) {
                sasLog('lore_owner_invalid', 'warning', ['npc_id' => $ownerId]);
                continue;
            }
            $pending = array_values(array_filter($ownerSeeds, static fn (array $seed): bool => !in_array($seed['id'], $seeded, true)));
            if ($pending !== []) {
                $this->store->commit($playthrough['id'], $ownerId, $playthrough['gamets'], static fn (array $ledger): array => applyLoreSeeds($ledger, $pending, $resolve));
            }
        }
    }
}
