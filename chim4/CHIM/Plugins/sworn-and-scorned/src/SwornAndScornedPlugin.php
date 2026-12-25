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

use Chim\Managers\PluginManager\Api\Core\CoreService;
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
    // Recent lines read for names mentioned in the exchange, as the legacy hook read four.
    private const MENTION_LINES = 4;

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
        $registrar->on(Hooks::PLAYTHROUGH_DELETED, static fn (PlaythroughDeletedEvent $deleted) => $store->forgetPlaythrough($deleted->playthroughId));
        $registrar->route('GET', 'status', static fn (PluginRoute $route): ApiResponse => new ApiResponse(200, self::status($context, $store)));
        $registrar->worker(new EvaluateWorker($context));
    }

    /**
     * The speaking NPC's one reminder for this turn, or no line. The CHIM port of surfaceForSpeaker() in
     * server/hook.php: the same choice of issue, pacing and note, with CHIM's own readers for who is present.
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
        } catch (\Throwable) {
            return [];
        }
        $core = $context->core();
        $candidates = [];
        $playerName = null;
        foreach ($ledger['issues'] as $issue) {
            if (!isOpen($issue) || $issue['muted'] || isset($candidates[$issue['counterpart']])) {
                continue;
            }
            $playerName ??= $issue['counterpart'] === 'player' ? (string) $core->player()->summary()['name'] : null;
            $name = self::counterpartName($context, $issue['counterpart'], (string) $playerName);
            if ($name !== null) {
                $candidates[$issue['counterpart']] = $name;
            }
        }
        if ($candidates === []) {
            return [];
        }
        // The player is part of every turn kind this section runs for; NPCs come from the game's last scene.
        $present = ['player'];
        foreach ($core->world()->nearbyActors()['actors'] ?? [] as $actor) {
            if ($actor['characterId'] !== $npcId) {
                $present[] = 'npc:' . $actor['characterId'];
            }
        }
        $recent = $core->speech()->recent($npcId, self::MENTION_LINES);
        $playerText = $turn->turnKind() === TurnKind::PLAYER && ($recent[0]['speaker'] ?? null) === CoreService::PLAYER ? (string) $recent[0]['text'] : '';
        $text = implode("\n", array_map(static fn (array $line): string => (string) $line['text'], $recent));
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
        if ($issue === null || !isset($candidates[$issue['counterpart']])) {
            return [];
        }
        $store->notePacing($turn->playthroughId, $npcId, $issue, $now);
        sasLog('issue_surfaced', 'info', ['npc_id' => $npcId, 'issue_id' => $issue['id'], 'turn' => $turn->turnKind()]);
        return [renderNote($issue, (string) ($turn->npcName ?? ''), $candidates[$issue['counterpart']])];
    }

    /** The name shown for a counterpart key, or null when that NPC is gone. */
    public static function counterpartName(PluginContext $context, string $key, string $playerName): ?string
    {
        if ($key === 'player') {
            return $playerName;
        }
        if (str_starts_with($key, 'daedra:')) {
            return DAEDRA_NAMES[substr($key, 7)] ?? null;
        }
        if (str_starts_with($key, 'npc:')) {
            $npc = $context->core()->npcs()->get((int) substr($key, 4));
            return $npc === null ? null : (string) $npc['name'];
        }
        return null;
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
