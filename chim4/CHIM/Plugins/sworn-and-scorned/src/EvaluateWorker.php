<?php

/**
 * The evaluate worker: reads what tracked NPCs heard and the letters they read, queues settled exchanges, judges them
 * and seeds lore grudges.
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
    // Letters read per owner and run from Sealed Fates: its maximum. It sends the newest first with no cursor, so an
    // owner with more untaken letters than this never gets the older ones.
    private const LETTER_LIMIT = 50;
    // Sealed Fates, the optional producer of written evidence (plugin.json suggests).
    private const LETTERS_PLUGIN = 'chim-sealed-fates';
    private const GOLD_FORM_ID = 'Skyrim.esm|0000000F';

    private readonly Store $store;
    /** @var array<int, ?string> CHIM names read during this run, by character id */
    private array $npcNames = [];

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
        $this->npcNames = [];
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
        $runner = new JobRunner($this->context, $this->store, $job);
        try {
            $result = processJob($runner->scopedJob(), $runner, static function () use (&$job): void {
                // Keep the backend actually used even if evaluation or the commit later throws.
                $job['backend'] = 'llm';
                $job['failures'] = 0;
            });
        } catch (\Throwable) {
            $result = ['outcome' => 'retry', 'reason' => 'internal_error'];
        }
        $this->store->finishJob($job, $result, true, $runner->committedAt !== null);
        sasLog('job_finished', $result['outcome'] === 'failed' ? 'warning' : 'info', [
            'job_id' => $job['id'], 'owner_npc_id' => $job['owner_npc_id'], 'outcome' => $result['outcome'],
            'reason' => $result['reason'], 'backend' => $job['backend'], 'failures' => $job['failures'],
            'duration_ms' => (int) ((hrtime(true) - $started) / 1000000),
        ]);
    }

    /**
     * Read the spoken lines each cast member witnessed since its mark and the letters it read, keep the ones between it
     * and one counterpart, and queue every settled segment. Returns the jobs queued.
     *
     * The first read of an owner only sets its mark: earlier talk is not judged, as in the CHIM (Legacy) version.
     * Letters it already read are kept, as the first CHIM (Legacy) scan kept them (initialEvidenceCursor()).
     */
    private function scan(array $playthrough): int
    {
        $pt = $playthrough['id'];
        $narrator = mb_strtolower($this->context->core()->narrator()->name());
        $backend = $this->context->setting('use_decision_model') === true ? 'decisions' : 'llm';
        $letters = $this->letters();
        $names = $this->castNames($pt);
        $queued = 0;
        foreach ($this->store->cast($pt) as $ownerId) {
            $ownerName = $names[$ownerId] ?? null;
            if ($ownerName === null) {
                continue;
            }
            $revision = $this->store->revision($pt);
            $mark = $this->store->mark($pt, $ownerId);
            $heard = array_reverse($this->context->core()->speech()->recent($ownerId, self::SCAN_LIMIT));
            // The names the lines use for the owner and for other speakers: a line may name an NPC differently from
            // its CHIM record, so a listener is matched against both.
            $ownerNames = [mb_strtolower($ownerName) => true];
            $speakers = [];
            foreach ($heard as $spoken) {
                $name = mb_strtolower(trim((string) ($spoken['speakerName'] ?? '')));
                if ($name === '' || !is_int($spoken['speaker'])) {
                    continue;
                }
                if ($spoken['speaker'] === $ownerId) {
                    $ownerNames[$name] = true;
                } else {
                    $speakers[$name][$spoken['speaker']] = true;
                }
            }
            // NPC name lookups and the Sealed Fates read happen here, outside the timeline lock, so the lock is held
            // only for the plugin's own writes and save.loaded's rewind never waits long for it.
            $newest = $mark ?? 0;
            $lines = [];
            foreach ($heard as $spoken) {
                $newest = max($newest, (int) $spoken['eventId']);
                if ($mark === null || $spoken['eventId'] <= $mark) {
                    continue;
                }
                $line = $this->keepLine($ownerId, $ownerName, $ownerNames, $speakers, $spoken, $playthrough['player_name'], $narrator);
                if ($line !== null) {
                    $lines[] = $line;
                }
            }
            $read = $letters === null ? [] : $this->readLetters($letters, $playthrough, $ownerId, $ownerName);
            // What was read before a load must not be written after it: a load in between skips this owner until the
            // next run, which reads again.
            $this->store->unlessLoaded($pt, $revision, function () use ($pt, $ownerId, $ownerName, $lines, $read, $newest, $backend, &$queued): void {
                foreach ($lines as [$line, $counterpartKey, $counterpartName]) {
                    $this->store->addLine($pt, $ownerId, $line, $counterpartKey, $counterpartName);
                }
                $this->keepLetters($pt, $ownerId, $read);
                $this->store->setMark($pt, $ownerId, $newest);
                $queued += $this->queueSettled($pt, $ownerId, $ownerName, $backend);
            });
        }
        return $queued;
    }

    /**
     * One line for this owner, with its counterpart key and name, when it is between the owner and one counterpart.
     *
     * The owner's own line counts toward the one it spoke to. Another speaker's line counts toward that speaker when
     * it was addressed to the owner or to nobody in particular. Narrator lines never count.
     *
     * @param array<string, true> $ownerNames lower-case names the owner goes by in these lines
     * @param array<string, array<int, true>> $speakers lower-case speaker name => character ids that spoke under it
     * @return array{0: array, 1: string, 2: string}|null the line, the counterpart key and the counterpart name
     */
    private function keepLine(int $ownerId, string $ownerName, array $ownerNames, array $speakers, array $spoken, string $playerName, string $narrator): ?array
    {
        $speakerName = trim((string) ($spoken['speakerName'] ?? ''));
        $listenerName = trim((string) ($spoken['listenerName'] ?? ''));
        $text = trim((string) $spoken['text']);
        if ($spoken['speaker'] === null || $speakerName === '' || $text === '' || mb_strtolower($speakerName) === $narrator) {
            return null;
        }
        if ($spoken['speaker'] === $ownerId) {
            if ($listenerName === '' || isset($ownerNames[mb_strtolower($listenerName)])) {
                return null;
            }
            $counterpartName = $listenerName;
            $spokeAs = $speakers[mb_strtolower($listenerName)] ?? [];
            $counterpartKey = match (true) {
                strcasecmp($listenerName, $playerName) === 0 => 'player',
                count($spokeAs) === 1 => 'npc:' . array_key_first($spokeAs),
                default => $this->npcKey($listenerName),
            };
        } else {
            if ($listenerName !== '' && !isset($ownerNames[mb_strtolower($listenerName)])) {
                return null;
            }
            $counterpartName = $speakerName;
            $counterpartKey = $spoken['speaker'] === CoreService::PLAYER ? 'player' : (is_int($spoken['speaker']) ? 'npc:' . $spoken['speaker'] : null);
        }
        if ($counterpartKey === null) {
            return null;
        }
        // The evaluator pairs lines by name (pairLinesWitnessedBy() in lib/witness.php), so every line of one pair
        // carries the CHIM names of the owner and the counterpart, whatever name the line itself used.
        $counterpartName = $counterpartKey === 'player' ? $playerName : ($this->npcName((int) substr($counterpartKey, 4)) ?? $counterpartName);
        $ownerSpoke = $spoken['speaker'] === $ownerId;
        $line = [
            'event_id' => (int) $spoken['eventId'],
            'gamets' => (float) $spoken['gamets'],
            'type' => 'chat',
            'speaker' => $ownerSpoke ? $ownerName : $counterpartName,
            'listener' => $ownerSpoke ? $counterpartName : ($listenerName === '' ? '' : $ownerName),
            'people' => [$ownerName],
            'text' => $text,
            'localts' => time(),
        ];
        return [$line, $counterpartKey, $counterpartName];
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

    /**
     * The CHIM name of each cast member, by character id, from name pages instead of a full profile read per NPC.
     *
     * @return array<int, string>
     */
    private function castNames(string $pt): array
    {
        $cast = array_flip($this->store->cast($pt));
        $names = [];
        for ($offset = 0; $cast !== [] && $offset < 20000 && count($names) < count($cast); $offset += 500) {
            $page = $this->context->core()->npcs()->list('', 500, $offset);
            foreach ($page as $npc) {
                if (isset($cast[(int) $npc['characterId']])) {
                    $names[(int) $npc['characterId']] = (string) $npc['name'];
                }
            }
            if (count($page) < 500) {
                break;
            }
        }
        // A cast member past the paging cap is read by id, so the page and the worker track the same cast.
        foreach (array_diff_key($cast, $names) as $castId => $unused) {
            $npc = $this->context->core()->npcs()->get($castId);
            if ($npc !== null) {
                $names[$castId] = (string) $npc['name'];
            }
        }
        return $names;
    }

    /**
     * Sealed Fates' written-evidence service at contract version 1, or null when it is missing, off or another version.
     * Its capability(), forRecipient() and letter shape are the Sealed Fates written_evidence contract, version 1.
     */
    private function letters(): ?object
    {
        try {
            $letters = $this->context->service(self::LETTERS_PLUGIN, 'written_evidence');
            if (!is_object($letters) || !method_exists($letters, 'capability') || !method_exists($letters, 'forRecipient')) {
                return null;
            }
            $capability = $letters->capability();
            return is_array($capability) && ($capability['version'] ?? null) === 1 && ($capability['recipient_only'] ?? null) === true ? $letters : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Read the letters the owner has not taken yet, each as one written line toward its claimed sender, as CHIM
     * (Legacy) read the written_evidence_v1 rows Sealed Fates wrote to eventlog. The line keeps the id of the
     * letter_read event Sealed Fates records, so letters and speech stay in the order they happened. A letter that is
     * not evidence for this owner has line null and is taken as refused.
     *
     * @return list<array{event_id: int, gamets: int, line: ?array}>
     */
    public function readLetters(object $letters, array $playthrough, int $ownerId, string $ownerName): array
    {
        try {
            $documents = $letters->forRecipient($ownerId, self::LETTER_LIMIT);
        } catch (\Throwable) {
            sasLog('written_source_unavailable', 'warning', ['owner_npc_id' => $ownerId]);
            return [];
        }
        $taken = $this->store->letterMarks($playthrough['id'], $ownerId);
        $read = [];
        foreach (is_array($documents) ? $documents : [] as $document) {
            $eventId = is_array($document) ? ($document['event_id'] ?? null) : null;
            // A letter Sealed Fates has not recorded yet (no event id) comes back on a later run.
            if (!is_int($eventId) || $eventId < 1 || isset($taken[$eventId])) {
                continue;
            }
            $exposed = is_int($document['exposed_gamets'] ?? null) ? $document['exposed_gamets'] : $this->store->now($playthrough['id']);
            $read[] = ['event_id' => $eventId, 'gamets' => $exposed, 'line' => $this->letterLine($document, $playthrough, $ownerId, $ownerName)];
        }
        return $read;
    }

    /**
     * Take each letter readLetters() returned once, as a line or refused; a load before its reading forgets that, as
     * CHIM (Legacy)'s scan cursor did.
     *
     * @param list<array{event_id: int, gamets: int, line: ?array}> $read
     */
    public function keepLetters(string $pt, int $ownerId, array $read): void
    {
        foreach ($read as ['event_id' => $eventId, 'gamets' => $exposed, 'line' => $line]) {
            $this->store->markLetter($pt, $ownerId, $eventId, $exposed, $line === null ? 'refused' : 'taken');
            if ($line === null) {
                sasLog('written_source_finished', 'warning', ['owner_npc_id' => $ownerId, 'source_event_id' => $eventId, 'source_result' => 'abstained', 'reason' => 'written_source_invalid']);
                continue;
            }
            $this->store->addLine($pt, $ownerId, $line, writtenActorKey($line['written']['claimed_sender']), $line['speaker']);
        }
    }

    /**
     * One Sealed Fates letter as the written line lib/ expects (as writtenLineFromEventRow() in
     * lib/written_evidence.php builds it), or null when it is not evidence for this owner.
     *
     * The CHIM (Legacy) envelope had a numeric playthrough scope and receipt and operation UUIDs. CHIM playthrough ids
     * are UUIDs and Sealed Fates sends neither receipt id, so the scope is Store::scope() of the playthrough and both
     * receipt ids are derived from the document id: they only need to be stable and unique per letter, for the
     * ledger's replay check.
     */
    private function letterLine(array $document, array $playthrough, int $ownerId, string $ownerName): ?array
    {
        $sender = $document['claimed_sender'] ?? null;
        $eventId = $document['event_id'] ?? null;
        $exposed = $document['exposed_gamets'] ?? null;
        if (($document['schema_version'] ?? null) !== 1 || ($document['playthrough_id'] ?? null) !== $playthrough['id']
            || !is_int($eventId) || $eventId < 1 || !is_int($exposed) || $exposed < 0
            || ($document['recipient']['kind'] ?? null) !== 'npc' || ($document['recipient']['id'] ?? null) !== $ownerId
            || !is_array($sender) || !is_string($sender['name'] ?? null) || !is_array($document['receipt'] ?? null)) {
            return null;
        }
        // As CHIM (Legacy) checked the sender against core_npc_master: an NPC sender must be an NPC CHIM knows under
        // that name, and the line then uses its CHIM name, as speech lines do. A letter signed by the player keeps the
        // name the player had when writing it; the line uses the player's name now, as speech lines do.
        if (($sender['kind'] ?? null) === 'npc') {
            $known = is_int($sender['id'] ?? null) ? $this->npcName($sender['id']) : null;
            if ($known === null || strcasecmp($known, $sender['name']) !== 0) {
                return null;
            }
            $sender['name'] = $known;
        } elseif (($sender['kind'] ?? null) === 'player') {
            $sender['name'] = $playthrough['player_name'];
        }
        $documentId = (string) ($document['document_id'] ?? '');
        $uuid = static function (string $purpose) use ($documentId): string {
            $hex = hash('sha256', $purpose . ':' . $documentId);
            return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
        };
        $attachments = [];
        foreach (is_array($document['attachments'] ?? null) ? $document['attachments'] : [] as $item) {
            $formId = is_array($item) ? ($item['form_id'] ?? null) : null;
            $gold = is_string($formId) && strcasecmp($formId, self::GOLD_FORM_ID) === 0;
            $attachments[] = ['kind' => $gold ? 'gold' : 'item', 'form_id' => $gold ? self::GOLD_FORM_ID : $formId, 'quantity' => is_array($item) ? ($item['quantity'] ?? null) : null];
        }
        $envelope = validateWrittenEnvelope([
            'schema_version' => 1,
            'document_id' => $documentId,
            'playthrough_id' => Store::scope($playthrough['id']),
            // The CHIM name of the owner, the one its lines and jobs use.
            'recipient' => ['kind' => 'npc', 'id' => $ownerId, 'name' => $ownerName],
            'claimed_sender' => ['kind' => $sender['kind'] ?? null, 'id' => $sender['id'] ?? null, 'name' => $sender['name']],
            'body' => $document['body'] ?? null,
            'receipt' => [
                'receipt_id' => $uuid('receipt'),
                'operation_id' => $uuid('operation'),
                'status' => $document['receipt']['status'] ?? null,
                'exposure' => $document['receipt']['exposure'] ?? null,
            ],
            'attachments' => $attachments,
        ], ['id' => Store::scope($playthrough['id']), 'player_name' => $playthrough['player_name']]);
        if ($envelope === null) {
            return null;
        }
        return [
            'event_id' => $eventId,
            'gamets' => (float) $exposed,
            'type' => 'written_evidence',
            'speaker' => $envelope['claimed_sender']['name'],
            'listener' => $ownerName,
            'people' => [$ownerName],
            'text' => $envelope['body'],
            // Part of the ledger's replay digest, so it must be the same on every read: the exposure time.
            'localts' => $exposed,
            'written' => $envelope,
        ];
    }

    /** The CHIM name of an NPC, read once per run, or null when CHIM no longer knows it. */
    private function npcName(int $characterId): ?string
    {
        if (!array_key_exists($characterId, $this->npcNames)) {
            $npc = $this->context->core()->npcs()->get($characterId);
            $this->npcNames[$characterId] = $npc === null ? null : (string) $npc['name'];
        }
        return $this->npcNames[$characterId];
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
     * Add the shipped lore grudges, with the user's Lore Grudge Overrides, to every owner NPC CHIM knows, as
     * seedLoreOnce() and loreSeeds() in server/queue.php did. Owners need not be in the cast; an unknown or shared
     * name waits for a later run.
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
        // The CHIM (Legacy) override file data/sworn_and_scorned_lore.json is this text setting here: the same
        // {"version": 1, "seeds": [...]} document, whose seeds replace built-in seeds with the same id.
        $override = trim((string) $this->context->setting('lore_overrides'));
        if ($override !== '') {
            try {
                $seeds = mergeSeeds($seeds, validateSeedFile(json_decode($override, true, 512, JSON_THROW_ON_ERROR)));
            } catch (\Throwable) {
                sasLog('lore_override_invalid', 'warning');
            }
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
                $this->store->commit($playthrough['id'], $ownerId, null, static fn (array $ledger): array => applyLoreSeeds($ledger, $pending, $resolve));
            }
        }
    }
}
