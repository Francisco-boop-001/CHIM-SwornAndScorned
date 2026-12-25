<?php

/**
 * The experimental decision-model backend: each typed question goes to CHIM's decision model with llm()->decide().
 *
 * This takes the place of the OpenRouter Decisions API backend (Jev) of the CHIM (Legacy) version. The model, its
 * key and its confidence floor are CHIM's Decisions connector settings, so the plugin keeps no key of its own.
 */
declare(strict_types=1);

namespace SwornAndScorned;

use Chim\Managers\PluginManager\Api\PluginContext;

require_once __DIR__ . '/../lib/bootstrap.php';

final class DecideBackend implements DecisionBackend
{
    private const TIMEOUT_MS = 10000;
    private const MAX_INSTRUCTION = 2000;
    private const MAX_DESCRIPTION = 300;

    public function __construct(private readonly PluginContext $context)
    {
    }

    public function name(): string
    {
        return 'decisions:chim';
    }

    /**
     * Ask every question and keep the answers the model chose itself. A question the decision model cannot take (too
     * long, too many options) gets no answer, which the evaluator treats as not confident.
     */
    public function ask(array $state, array $questions): mixed
    {
        $answers = [];
        $unavailable = 0;
        $asked = 0;
        foreach ($questions as $question) {
            if (mb_strlen($question['text']) > self::MAX_INSTRUCTION) {
                continue;
            }
            $isYesNo = $question['type'] === 'noul';
            // "none" is the decision model's own answer for nothing, so a "none" option becomes allow_none.
            $options = array_values(array_filter($question['options'], static fn (string $option): bool => $option !== 'none'));
            $allowNone = !$isYesNo && count($options) !== count($question['options']);
            $choices = $isYesNo
                ? [['id' => 'yes', 'description' => 'Yes.'], ['id' => 'no', 'description' => 'No.']]
                : array_map(static fn (string $option): array => ['id' => $option, 'description' => mb_substr(str_replace("\n", ' ', $option), 0, self::MAX_DESCRIPTION)], $options);
            $fallback = match (true) {
                $isYesNo => 'no',
                $allowNone => 'none',
                in_array('no_change', $options, true) => 'no_change',
                in_array('unknown', $options, true) => 'unknown',
                default => $options[0] ?? 'none',
            };
            try {
                $result = $this->context->llm()->decide('evaluate', $question['text'], $state, $choices, $fallback, 'decision_connector', ['timeout_ms' => self::TIMEOUT_MS, 'allow_none' => $allowNone]);
            } catch (\InvalidArgumentException) {
                continue;
            } catch (\Throwable $error) {
                throw new DecisionBackendError('decision_request_failed', true, $error);
            }
            ++$asked;
            if ($result['source'] !== 'model') {
                if (in_array($result['reason'], ['disabled', 'no_connector'], true)) {
                    ++$unavailable;
                }
                continue;
            }
            $answers[$question['id']] = ['value' => $isYesNo ? $result['chosen'] === 'yes' : $result['chosen'], 'p' => (float) $result['probability']];
        }
        if ($asked > 0 && $unavailable === $asked) {
            // No decision model is set up: let the job move to the chat model, as the legacy fallback did.
            throw new DecisionBackendError('backend_unavailable', false);
        }
        return $answers;
    }
}
