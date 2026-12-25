<?php

/**
 * Gives one queued job what processJob() in lib/jobs.php needs: its lines, the owner's ledger, a backend and a guarded
 * commit. This is the CHIM port of PgJobDeps in server/queue.php.
 */
declare(strict_types=1);

namespace SwornAndScorned;

use Chim\Managers\PluginManager\Api\PluginContext;

require_once __DIR__ . '/../lib/bootstrap.php';

final class JobRunner implements JobDeps
{
    public function __construct(private readonly PluginContext $context, private readonly Store $store, private readonly array $job)
    {
    }

    public function currentPlaythroughId(): ?string
    {
        $id = $this->context->core()->playthrough()['id'] ?? null;
        return $id === null ? null : (string) $id;
    }

    public function linesFor(array $eventIds): array
    {
        return array_values(array_filter($this->store->jobLines($this->job), static fn (array $line): bool => in_array($line['event_id'] ?? null, $eventIds, true)));
    }

    public function ledgerFor(int $ownerNpcId, string $playthroughId): array
    {
        return $this->store->ledger($playthroughId, $ownerNpcId);
    }

    public function counterpartKey(string $counterpartName): ?string
    {
        return $counterpartName === $this->job['counterpart_name'] ? $this->job['counterpart_key'] : null;
    }

    public function backend(string $kind): ?array
    {
        if ($kind === 'decisions') {
            return $this->context->setting('use_decision_model') === true
                ? [new DecideBackend($this->context), POLICY_DECISION_MODEL]
                : null;
        }
        $context = $this->context;
        $complete = static fn (array $messages): string => $context->llm()->chat($messages, 'evaluator_connector', ['json' => true, 'max_tokens' => 1024, 'temperature' => 0]);
        return [new LlmFallbackBackend($complete, 'chim'), POLICY_LLM_FALLBACK];
    }

    /** Commit only while the plugin is on, the owner is still in the cast under the same name and the lines are kept. */
    public function commitLedger(array $request, callable $mutate): string
    {
        $ownerId = (int) $request['owner_npc_id'];
        $playthroughId = (string) $request['playthrough_id'];
        $eventIds = $request['event_ids'];
        $check = function () use ($ownerId, $playthroughId, $request, $eventIds): ?string {
            if ($this->context->setting('enabled') !== true) {
                return 'disabled';
            }
            if (!in_array($ownerId, $this->store->cast($playthroughId), true)) {
                return 'cast_changed';
            }
            if (($this->context->core()->npcs()->get($ownerId)['name'] ?? null) !== $request['owner_name']) {
                return 'owner_changed';
            }
            return count($this->linesFor($eventIds)) === count($eventIds) ? null : 'events_missing';
        };
        return $this->store->commit($playthroughId, $ownerId, $this->job['gamets'], $mutate, $check);
    }
}
