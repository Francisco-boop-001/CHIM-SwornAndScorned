<?php
declare(strict_types=1);

namespace SwornAndScorned;

use Chim\Lib\Logger;
use Chim\Managers\PluginManager\Api\PluginContext;

// CHIM port of server/logging.php: the same safe record shape, written to CHIM's log under
// Plugin:sworn-and-scorned and to the plugin's own activity table for the Recent Activity list.

const LOG_FIELDS = [
    'job_id', 'owner_npc_id', 'npc_id', 'issue_id', 'outcome', 'reason', 'backend',
    'jobs', 'failures', 'status', 'addresses', 'p', 'turn', 'cast_count',
    'enabled', 'duration_ms', 'playthrough_id', 'source_event_id', 'source_result',
    'origin_event_count', 'origin_codepoints', 'transitions', 'affinity_delta',
];
const ACTIVITY_KEEP = 200;
// Written while the game waits for a prompt, so they go to CHIM's log only, never to the activity table.
const LOG_ONLY_EVENTS = ['issue_surfaced'];

/** Holds the plugin context for sasLog(); the entry class sets it in register(). */
final class LogTarget
{
    public static ?PluginContext $context = null;
}

/** Keep only known fields with scalar values, so no dialogue, prompt or credential reaches a log. */
function sasLogRecord(string $event, string $level, array $fields): array
{
    $record = ['event' => preg_match('/\A[a-z_]{1,40}\z/D', $event) === 1 ? $event : 'unknown_event', 'level' => $level];
    foreach (LOG_FIELDS as $field) {
        $value = $fields[$field] ?? null;
        if (is_int($value) || is_float($value) || is_bool($value)) {
            $record[$field] = $value;
        } elseif (is_string($value) && preg_match('/\A[A-Za-z0-9_.:\/>|~-]{1,80}\z/D', $value) === 1) {
            $record[$field] = $value;
        }
    }
    return $record;
}

function sasLog(string $event, string $level = 'info', array $fields = []): void
{
    $context = LogTarget::$context;
    if ($context === null) {
        return;
    }
    $level = in_array($level, ['debug', 'info', 'warning', 'error'], true) ? $level : 'warning';
    $record = sasLogRecord($event, $level, $fields);
    try {
        $json = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $context->log(match ($level) {
            'error' => Logger::ERROR,
            'warning' => Logger::WARN,
            'debug' => Logger::DEBUG,
            default => Logger::INFO,
        }, $json);
        if ($level === 'debug' || in_array($record['event'], LOG_ONLY_EVENTS, true)) {
            return;
        }
        $database = $context->database();
        $database->execute('INSERT INTO ' . $database->table('activity') . ' (level, event, fields) VALUES (?, ?, ?::jsonb)', [$level, $record['event'], $json]);
        $database->execute(
            'DELETE FROM ' . $database->table('activity') . ' WHERE id <= (SELECT id FROM ' . $database->table('activity') . ' ORDER BY id DESC OFFSET ' . ACTIVITY_KEEP . ' LIMIT 1)'
        );
    } catch (\Throwable) {
        // Logging never stops an evaluation or a prompt.
    }
}
