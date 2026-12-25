<?php

/**
 * Sworn & Scorned for CHIM: grievances and promises between NPCs and the player, judged in the background and
 * surfaced quietly in conversation.
 *
 * The CHIM (Legacy) version in server/ hooked context_pre.php and ran its own daemon. Here a prompt section adds the
 * reminder, the evaluate worker does the judging, and save.loaded rewinds the plugin's own tables.
 */
declare(strict_types=1);

namespace SwornAndScorned;

use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\ApiResponse;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\Payload\PlaythroughDeletedEvent;
use Chim\Managers\PluginManager\Api\Payload\SaveEvent;
use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginInterface;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\PluginRoute;
use Chim\Managers\PluginManager\Api\TurnKind;

require_once __DIR__ . '/../lib/bootstrap.php';

final class SwornAndScornedPlugin implements PluginInterface
{
    // Recent lines read for names mentioned in the exchange, as the legacy hook read four of its newest 24 rows.
    private const MENTION_LINES = 4;
    private const MENTION_SCAN = 24;
    // The legacy hook read lines of the last 120 real seconds. That is 40 game minutes at Skyrim's default timescale
    // of 20, in CHIM's game time units (10,000,000 per game day).
    private const MENTION_WINDOW_GAMETS = 277778;

    // Counterparts named in the affinity line, and the size at which a change reads as "much".
    private const AFFINITY_SHOWN = 3;
    private const AFFINITY_STRONG = 10;

    /** Attaches every handler. register() runs once per PHP process and must not read the database. */
    public function register(PluginRegistrar $registrar): void
    {
        $context = $registrar->context();
        LogTarget::$context = $context;
        $store = new Store($context);

        $registrar->promptSection(
            'sworn_and_scorned',
            fn (ContextSectionsPayload $turn): array => $this->reminder($context, $store, $turn),
            after: 'character',
            turnKinds: [TurnKind::PLAYER, TurnKind::RECHAT, TurnKind::PLUGIN_TURN],
        );
        $registrar->on(Hooks::SAVE_LOADED, static fn (SaveEvent $save) => $store->rewind($save->playthroughId, $save->gamets));
        $registrar->on(Hooks::SAVE_CREATED, static fn (SaveEvent $save) => $store->rewind($save->playthroughId, $save->gamets, false));
        $registrar->on(Hooks::PLAYTHROUGH_DELETED, static fn (PlaythroughDeletedEvent $deleted) => $store->forgetPlaythrough($deleted->playthroughId));
        $registrar->route('GET', 'status', static fn (PluginRoute $route): ApiResponse => new ApiResponse(200, self::status($context, $store)));
        $registrar->worker(new EvaluateWorker($context));
    }

    /**
     * The speaking NPC's reminder for this turn and its plugin-local affinity line, or no line. The reminder is the CHIM
     * port of surfaceForSpeaker() in server/hook.php: the same choice of issue, pacing and note, with CHIM's readers
     * for who is present and what was said.
     *
     * @return list<string>
     */
    private function reminder(PluginContext $context, Store $store, ContextSectionsPayload $turn): array
    {
        $npcId = $turn->npcCharacterId;
        if ($npcId === null || $context->setting('enabled') !== true) {
            return [];
        }
        try {
            $ledger = $store->ledger($turn->playthroughId, $npcId);
            $affinity = $store->affinity($turn->playthroughId, $npcId)[$npcId] ?? [];
        } catch (\Throwable) {
            return [];
        }
        $core = $context->core();
        // The player is part of every turn kind this section runs for; NPCs come from the game's last scene, with
        // their CHIM names. An absent NPC is never surfaced, so its name is never needed.
        $scene = [];
        foreach ($core->world()->nearbyActors()['actors'] ?? [] as $actor) {
            if ($actor['characterId'] !== $npcId && is_string($actor['name'] ?? null) && $actor['name'] !== '') {
                $scene[$actor['characterId']] = $actor['name'];
            }
        }
        $playerName = null;
        $nameOf = static function (string $key) use ($core, $scene, &$playerName): ?string {
            if ($key === 'player') {
                return $playerName ??= (string) $core->player()->summary()['name'];
            }
            if (str_starts_with($key, 'daedra:')) {
                return DAEDRA_NAMES[substr($key, 7)] ?? null;
            }
            return str_starts_with($key, 'npc:') ? ($scene[(int) substr($key, 4)] ?? null) : null;
        };
        $lines = [];
        $candidates = [];
        foreach ($ledger['issues'] as $issue) {
            if (!isOpen($issue) || $issue['muted'] || array_key_exists($issue['counterpart'], $candidates)) {
                continue;
            }
            $candidates[$issue['counterpart']] = $nameOf($issue['counterpart']);
        }
        $candidates = array_filter($candidates, static fn (?string $name): bool => $name !== null && $name !== '');
        if ($candidates !== []) {
            $present = ['player', ...array_map(static fn (int $id): string => 'npc:' . $id, array_keys($scene))];
            [$text, $playerText] = self::recentText($context, $turn, $npcId, array_keys($scene));
            $now = time();
            $issue = selectIssueToSurface(
                $ledger,
                $present,
                self::mentionedKeys($text, $candidates),
                $store->pacing($turn->playthroughId, $npcId),
                $now,
                SURFACE_COOLDOWN_SECONDS,
                self::mentionedKeys($playerText, $candidates)
            );
            // As in server/hook.php: a present counterpart whose name is gone (a deleted NPC) gets no note.
            if ($issue !== null && isset($candidates[$issue['counterpart']])) {
                $store->notePacing($turn->playthroughId, $npcId, $issue, $now);
                sasLog('issue_surfaced', 'info', ['npc_id' => $npcId, 'issue_id' => $issue['id'], 'turn' => $turn->turnKind()]);
                $lines[] = renderNote($issue, (string) ($turn->npcName ?? ''), $candidates[$issue['counterpart']]);
            }
        }
        $feeling = self::affinityLine($affinity, ['player' => true] + array_fill_keys(array_map(static fn (int $id): string => 'npc:' . $id, array_keys($scene)), true), $nameOf);
        if ($feeling !== null) {
            $lines[] = $feeling;
        }
        return $lines;
    }

    /**
     * The text of the newest lines of this exchange, and the player's line of this turn. As recentSpeechText() in
     * server/hook.php: only lines of the last MENTION_WINDOW_GAMETS whose present NPCs are exactly the speaker and the
     * NPCs around it now, so a line from another scene or another group never counts as mentioned here.
     *
     * @param list<int> $sceneIds the NPCs around the speaker now, the speaker left out
     * @return array{0: string, 1: string}
     */
    private static function recentText(PluginContext $context, ContextSectionsPayload $turn, int $npcId, array $sceneIds): array
    {
        $scope = [$npcId, ...$sceneIds];
        sort($scope);
        $texts = [];
        $playerText = '';
        foreach ($context->core()->events()->recent(['dialogue'], self::MENTION_SCAN, $npcId) as $index => $event) {
            if ($event['gamets'] < $turn->gamets - self::MENTION_WINDOW_GAMETS) {
                break;
            }
            $people = [];
            $playerSpoke = false;
            foreach ($event['charactersPresent'] as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                if (is_int($entry['character_id'] ?? null)) {
                    $people[$entry['character_id']] = $entry['character_id'];
                } elseif (isset($entry['player']) && ($entry['role'] ?? null) === 'speaker') {
                    $playerSpoke = true;
                }
            }
            $people = array_values($people);
            sort($people);
            $text = is_string($event['payload']['text'] ?? null) ? trim($event['payload']['text']) : '';
            if ($people !== $scope || $text === '') {
                continue;
            }
            if ($index === 0 && $playerSpoke && $turn->turnKind() === TurnKind::PLAYER) {
                $playerText = $text;
            }
            $texts[] = $text;
            if (count($texts) === self::MENTION_LINES) {
                break;
            }
        }
        return [implode("\n", $texts), $playerText];
    }

    /**
     * One line on how the speaker's feelings toward the people around it changed through settled grievances and kept
     * or broken promises, or null when nothing changed. CHIM (Legacy) wrote this change to CHIM's relationship
     * affinity; CHIM has none a plugin can change, so the plugin keeps it and tells the speaker itself.
     *
     * @param array<string, array{value: int, changes: int}> $affinity counterpart key => plugin-local affinity
     * @param array<string, true> $present counterpart keys around the speaker now
     * @param callable(string): ?string $nameOf
     */
    private static function affinityLine(array $affinity, array $present, callable $nameOf): ?string
    {
        $parts = [];
        foreach ($affinity as $key => $entry) {
            $name = isset($present[$key]) && $entry['value'] !== 0 ? $nameOf($key) : null;
            if ($name === null || $name === '') {
                continue;
            }
            $parts[] = clipText($name, 40) . ' ' . self::affinityWord($entry['value']) . ' (' . sprintf('%+d', $entry['value']) . ')';
            if (count($parts) === self::AFFINITY_SHOWN) {
                break;
            }
        }
        return $parts === [] ? null : clipText('How past promises and grievances left your feelings: ' . implode('; ', $parts) . '.', MAX_NOTE_CHARS);
    }

    /** A plain word for an affinity value, for the prompt line and the pages. */
    public static function affinityWord(int $value): string
    {
        return match (true) {
            $value >= self::AFFINITY_STRONG => 'much warmer',
            $value > 0 => 'warmer',
            $value <= -self::AFFINITY_STRONG => 'much colder',
            $value < 0 => 'colder',
            default => 'unchanged',
        };
    }

    /**
     * The name shown for a counterpart key on the pages, or null when that NPC is gone.
     *
     * @param array<int, string> $npcNames CHIM names by character id
     */
    public static function counterpartName(string $key, string $playerName, array $npcNames): ?string
    {
        if ($key === 'player') {
            return $playerName;
        }
        if (str_starts_with($key, 'daedra:')) {
            return DAEDRA_NAMES[substr($key, 7)] ?? null;
        }
        return str_starts_with($key, 'npc:') ? ($npcNames[(int) substr($key, 4)] ?? null) : null;
    }

    /**
     * Counterpart keys whose name appears as a whole word in the text, as mentionedKeys() in server/hook.php.
     *
     * @param array<string, string> $candidates counterpart key => display name
     * @return list<string>
     */
    private static function mentionedKeys(string $text, array $candidates): array
    {
        $found = [];
        foreach ($candidates as $key => $name) {
            if ($name !== '' && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($name, '/') . '(?![\p{L}\p{N}])/iu', $text) === 1) {
                $found[] = $key;
            }
        }
        return $found;
    }

    /** What the status route and the page header show: the switch, the cast size and the queue. */
    public static function status(PluginContext $context, Store $store): array
    {
        $playthrough = $context->core()->playthrough();
        $status = [
            'enabled' => $context->setting('enabled') === true,
            'evaluator' => $context->setting('use_decision_model') === true ? 'decisions' : 'llm',
            'playthrough' => $playthrough === null ? null : (string) $playthrough['id'],
            'cast_count' => 0,
            'jobs' => ['pending' => 0, 'running' => 0, 'failed' => 0, 'due' => 0, 'errors' => []],
        ];
        if ($playthrough !== null) {
            $status['cast_count'] = count($store->cast((string) $playthrough['id']));
            $status['jobs'] = $store->jobCounts((string) $playthrough['id']);
        }
        return $status;
    }
}
