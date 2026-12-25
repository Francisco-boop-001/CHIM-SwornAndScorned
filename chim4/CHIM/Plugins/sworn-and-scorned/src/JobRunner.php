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
    /** The stamp of the ledger version this job wrote, or null while it wrote none. */
    public ?int $committedAt = null;

    public function __construct(private readonly PluginContext $context, private readonly Store $store, private readonly array $job)
    {
    }

    /**
     * The job as processJob() gets it: its playthrough is the numeric scope of Store::scope(), the form lib/ checks a
     * letter's playthrough in. This runner turns the scope back into the CHIM playthrough id for every store call.
     */
    public function scopedJob(): array
    {
        return ['playthrough_id' => Store::scope($this->job['playthrough_id'])] + $this->job;
    }

    public function currentPlaythroughId(): ?string
    {
        $id = $this->context->core()->playthrough()['id'] ?? null;
        if ($id === null) {
            return null;
        }
        return (string) $id === $this->job['playthrough_id'] ? Store::scope((string) $id) : (string) $id;
    }

    /** The CHIM playthrough id of a playthrough processJob() names by its scope. */
    private function unscoped(string $playthroughId): string
    {
        return $playthroughId === Store::scope($this->job['playthrough_id']) ? $this->job['playthrough_id'] : $playthroughId;
    }

    public function linesFor(array $eventIds): array
    {
        return array_values(array_filter($this->store->jobLines($this->job), static fn (array $line): bool => in_array($line['event_id'] ?? null, $eventIds, true)));
    }

    public function ledgerFor(int $ownerNpcId, string $playthroughId): array
    {
        return $this->store->ledger($this->unscoped($playthroughId), $ownerNpcId);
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

    /**
     * Commit only while the plugin is on, the owner is still in the cast under the same name and the lines are kept.
     * The version is stamped with the moment it is written, not the moment of the lines, so a load between the two
     * removes it and the lines are judged again (Store::rewind()).
     */
    public function commitLedger(array $request, callable $mutate): string
    {
        $ownerId = (int) $request['owner_npc_id'];
        $playthroughId = $this->unscoped((string) $request['playthrough_id']);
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
        $status = $this->store->commit($playthroughId, $ownerId, null, $mutate, $check, (string) $request['counterpart_key'], $this->job['id']);
        if ($status === 'committed') {
            $this->committedAt = $this->store->lastStamp;
        }
        return $status;
    }
}
