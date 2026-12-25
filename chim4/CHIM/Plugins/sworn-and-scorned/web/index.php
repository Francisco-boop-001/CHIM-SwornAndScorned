<?php

/**
 * The Sworn & Scorned page at /ui/plugin/sworn-and-scorned/web/: worker status, the cast, the journal with its
 * Director View, mute and dismiss, and recent activity. The CHIM port of server/index.php and its page_*.php files.
 *
 * Settings (the on switch and the evaluator) are not here: Server Plugins and the in-game Plugins window draw them
 * from plugin.json. Forms post back to this page with a token kept in the plugin's global store.
 */
declare(strict_types=1);

use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginWebRequest;
use SwornAndScorned\EvaluateWorker;
use SwornAndScorned\Store;
use SwornAndScorned\SwornAndScornedPlugin;

use function SwornAndScorned\isOpen;
use function SwornAndScorned\sasLog;

/** @var PluginWebRequest $web */
/** @var PluginContext $context */

require_once __DIR__ . '/../lib/bootstrap.php';
\SwornAndScorned\LogTarget::$context = $context;

$store = new Store($context);
$h = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$token = (string) $context->globalStore()->get('page_token', '');
if ($token === '') {
    $token = bin2hex(random_bytes(16));
    $context->globalStore()->set('page_token', $token);
}
$playthrough = $store->playthrough();
$director = ($_GET['director'] ?? '') === '1';
$self = $web->baseUrl . ($director ? '?director=1' : '');

// A form posts one action, then the browser is sent back here so a reload does not post it again.
if ($web->method() === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $valid = hash_equals($token, (string) ($_POST['token'] ?? ''))
        && $playthrough !== null && ($_POST['playthrough'] ?? '') === $playthrough['id'];
    if (!$valid) {
        sasLog('form_rejected', 'warning', ['reason' => 'form_invalid']);
    } elseif ($action === 'save_cast') {
        $ids = is_array($_POST['cast'] ?? null) ? $_POST['cast'] : [];
        $store->saveCast($playthrough['id'], $ids);
        sasLog('settings_saved', 'info', ['cast_count' => count($store->cast($playthrough['id']))]);
    } elseif ($action === 'retry_failed') {
        $store->retryFailed($playthrough['id'], $context->setting('use_decision_model') === true ? 'decisions' : 'llm');
        $context->wakeWorker(EvaluateWorker::NAME);
    } elseif ($action === 'wake') {
        $context->wakeWorker(EvaluateWorker::NAME);
        sasLog('worker_restart_requested', 'info');
    } elseif (in_array($action, ['mute', 'unmute', 'dismiss'], true)) {
        $ownerId = (int) ($_POST['owner_id'] ?? 0);
        $issueId = (string) ($_POST['issue_id'] ?? '');
        $status = $store->commit($playthrough['id'], $ownerId, null, static function (array $ledger) use ($action, $issueId): array {
            foreach ($ledger['issues'] as $index => $issue) {
                if ($issue['id'] !== $issueId) {
                    continue;
                }
                if ($action === 'dismiss') {
                    if (!isOpen($issue)) {
                        return ['status' => 'unchanged'];
                    }
                    $ledger['issues'][$index]['dismissed'] = true;
                } else {
                    $ledger['issues'][$index]['muted'] = $action === 'mute';
                }
                return ['status' => 'applied', 'ledger' => $ledger, 'affinity_delta' => 0];
            }
            return ['status' => 'issue_missing'];
        });
        sasLog('settings_saved', $status === 'committed' ? 'info' : 'warning', ['npc_id' => $ownerId, 'issue_id' => $issueId, 'status' => $action, 'outcome' => $status]);
    }
    header('Location: ' . $self, true, 303);
    return;
}

$status = SwornAndScornedPlugin::status($context, $store);
$cast = $playthrough === null ? [] : $store->cast($playthrough['id']);
$npcs = [];
if ($playthrough !== null) {
    for ($offset = 0; $offset < 5000; $offset += 500) {
        $page = $context->core()->npcs()->list('', 500, $offset);
        $npcs = [...$npcs, ...$page];
        if (count($page) < 500) {
            break;
        }
    }
    // Save Cast replaces the whole cast with the ticked boxes, so every cast member is listed, even one past the cap.
    $listed = array_flip(array_map(static fn (array $npc): int => (int) $npc['characterId'], $npcs));
    foreach ($cast as $castId) {
        $npc = isset($listed[$castId]) ? null : $context->core()->npcs()->get($castId);
        if ($npc !== null) {
            $npcs[] = ['characterId' => $castId, 'name' => (string) $npc['name']];
        }
    }
    usort($npcs, static fn (array $a, array $b): int => [mb_strtolower((string) $a['name']), (int) $a['characterId']] <=> [mb_strtolower((string) $b['name']), (int) $b['characterId']]);
}
$names = [];
foreach ($npcs as $npc) {
    $names[(int) $npc['characterId']] = (string) $npc['name'];
}
$ledgers = $playthrough === null ? [] : $store->ledgers($playthrough['id']);
$evaluations = $playthrough === null ? [] : $store->jobCountsByOwner($playthrough['id']);
$affinity = $playthrough === null ? [] : $store->affinity($playthrough['id']);
$activity = $store->activity(50);
$hidden = static fn () => '<input type="hidden" name="token" value="' . $h($token) . '"><input type="hidden" name="playthrough" value="' . $h($playthrough['id'] ?? '') . '">';
$wantsLabel = ['explanation' => 'An explanation', 'apology' => 'An apology', 'restitution' => 'Amends', 'keep_promise' => 'The promise kept', 'thanks' => 'To give thanks', 'unknown' => 'Unclear'];
$nameOf = static fn (string $key): string => SwornAndScornedPlugin::counterpartName($key, $playthrough['player_name'] ?? '', $names) ?? $key;
// The source line of a quote: who said or claims to have written it, and the event it came from.
$source = static fn (array $source): string => (isset($source['written']) ? 'Claimed sender ' : 'Stated by ') . $source['speaker'] . ' · Source: ' . $source['ref'];
// A letter behind the evidence, as server/page_view.php showed it. Sealed Fates' receipt ids are derived here.
$letter = static function (array $written) use ($h): string {
    $items = array_map(static fn (array $item): string => $item['quantity'] . ' ' . $item['form_id'], $written['attachments']);
    return '<li>Letter · Claimed sender ' . $h($written['claimed_sender']['name']) . ' · Recipient ' . $h($written['recipient']['name'])
        . ' · Exposure ' . $h($written['receipt']['exposure']) . ' · Document ' . $h($written['document_id'])
        . ' · Confirmed received: ' . $h($items === [] ? 'none' : implode(', ', $items))
        . '. Authorship, payer and body claims are not independently confirmed.</li>';
};
?>
<link rel="stylesheet" href="<?= $h($web->baseUrl) ?>style.css">
<section class="sworn-and-scorned">
    <h2>Status</h2>
    <p>
        Tracking is <strong><?= $status['enabled'] ? 'On' : 'Off' ?></strong>.
        <?php if (!$status['enabled']): ?>Turn on <strong>Track Unfinished Business</strong> in this plugin's Settings on Server Plugins.<?php endif; ?>
        Evaluator: <strong><?= $status['evaluator'] === 'decisions' ? 'Decision Model (Experimental)' : 'Chat Model' ?></strong>.
    </p>
    <?php if ($playthrough === null): ?>
        <p class="muted">No save is loaded. The cast and the journal belong to a playthrough; load a save first.</p>
    <?php else: ?>
        <p>
            Jobs: <?= (int) $status['jobs']['pending'] ?> pending, <?= (int) $status['jobs']['running'] ?> running, <?= (int) $status['jobs']['failed'] ?> failed.
            <?php if ($status['jobs']['errors'] !== []): ?><span class="muted">Failure codes: <?= $h(implode(', ', $status['jobs']['errors'])) ?></span><?php endif; ?>
        </p>
        <form method="post" class="inline"><?= $hidden() ?><button name="action" value="wake">Run Worker Now</button></form>
        <?php if ($status['jobs']['failed'] > 0): ?>
            <form method="post" class="inline"><?= $hidden() ?><button name="action" value="retry_failed">Retry Failed Jobs</button></form>
        <?php endif; ?>

        <h2>Cast</h2>
        <p class="muted">Only conversations these NPCs witness are judged. More tracked NPCs mean more model calls.</p>
        <form method="post" class="cast" data-cast>
            <?= $hidden() ?>
            <p>
                <button type="button" data-select-all>Select All</button>
                <button type="button" data-clear>Clear Selection</button>
                <span data-count><?= count($cast) ?></span> selected
            </p>
            <div class="cast-list">
                <?php foreach ($npcs as $npc): ?>
                    <label><input type="checkbox" name="cast[]" value="<?= (int) $npc['characterId'] ?>"<?= in_array((int) $npc['characterId'], $cast, true) ? ' checked' : '' ?>> <?= $h((string) $npc['name']) ?></label>
                <?php endforeach; ?>
                <?php if ($npcs === []): ?><p class="muted">CHIM knows no NPCs in this playthrough yet.</p><?php endif; ?>
            </div>
            <button name="action" value="save_cast">Save Cast</button>
        </form>

        <h2>Journal</h2>
        <p><a href="<?= $h($web->baseUrl . ($director ? '' : '?director=1')) ?>"><?= $director ? 'Hide Director View' : 'Director View' ?></a>
            <span class="muted">Director View shows the recorded details and what each NPC wants.</span></p>
        <?php if (!array_filter($ledgers, static fn (array $entry): bool => $entry['ledger'] === null || $entry['ledger']['issues'] !== [])): ?>
            <p class="muted">No recorded issues to reveal yet. Turn on tracking and save a cast; issues appear after relevant conversations are evaluated. Director View reveals recorded issues; it does not invent any.</p>
        <?php endif; ?>
        <?php
        // Cast members whose first evaluations still wait have no ledger yet; they get a card with the count only.
        foreach (array_diff_key($evaluations, array_flip(array_column($ledgers, 'owner_id'))) as $ownerId => $counts) {
            $ledgers[] = ['owner_id' => $ownerId, 'ledger' => ['issues' => []]];
        }
        ?>
        <?php foreach ($ledgers as $entry): ?>
            <?php $waiting = $evaluations[$entry['owner_id']]['pending'] ?? 0; ?>
            <?php if ($entry['ledger'] !== null && $entry['ledger']['issues'] === [] && $waiting === 0) { continue; } ?>
            <article class="owner">
                <h3><?= $h($names[$entry['owner_id']] ?? ('NPC ' . $entry['owner_id'])) ?></h3>
                <?php if ($waiting > 0): ?><p class="muted"><?= (int) $waiting ?> evaluation<?= $waiting === 1 ? '' : 's' ?> waiting</p><?php endif; ?>
                <?php if ($entry['ledger'] === null): ?>
                    <p class="muted" role="status">Issue data unavailable because the saved ledger is invalid.</p>
                    </article>
                    <?php continue; ?>
                <?php endif; ?>
                <?php $count = count($entry['ledger']['issues']); ?>
                <p class="muted"><?= $count ?> tracked issue<?= $count === 1 ? '' : 's' ?>
                    <?php foreach ($affinity[$entry['owner_id']] ?? [] as $key => $feeling): ?>
                        · <?= $h($nameOf($key)) ?>: <?= $h(SwornAndScornedPlugin::affinityWord($feeling['value'])) ?> (<?= $h(sprintf('%+d', $feeling['value'])) ?>)
                    <?php endforeach; ?>
                </p>
                <?php foreach ($entry['ledger']['issues'] as $issue): ?>
                    <?php
                    $counterpart = $nameOf($issue['counterpart']);
                    $summary = match (true) {
                        $issue['kind'] === 'grievance' => 'Grievance against ' . $counterpart,
                        $issue['direction'] === 'owed_by_me' => 'Promised ' . $counterpart,
                        default => $counterpart . ' promised',
                    };
                    $substance = $issue['substance'] ?? null;
                    $matter = is_array($substance) ? ($substance['matter'] ?? null) : null;
                    $settlement = is_array($substance) ? ($substance['settlement'] ?? null) : null;
                    ?>
                    <div class="issue<?= isOpen($issue) ? '' : ' closed' ?>">
                        <p><strong><?= $h($summary) ?></strong> · <?= $h($issue['status']) ?><?= $issue['dismissed'] ? ' · dismissed' : '' ?><?= $issue['muted'] ? ' · muted' : '' ?><?= $issue['origin'] === 'lore' ? ' · lore' : '' ?></p>
                        <details<?= $director ? ' open' : '' ?>>
                            <summary>Issue Details</summary>
                            <p>Wants: <?= $h($wantsLabel[$issue['wants']] ?? $issue['wants']) ?> · Trajectory: <?= $h($issue['trajectory']) ?></p>
                            <?php if ($issue['kind'] === 'promise'): ?>
                                <p><?= $h($issue['direction'] === 'owed_by_me' ? 'Owes ' . $counterpart : 'Owed by ' . $counterpart) ?>
                                    · Commitment: <?= $h(match ($issue['strength']) { 'will' => 'Will', 'will_try' => 'Will try', default => 'Unknown' }) ?></p>
                            <?php endif; ?>
                            <p>Interpreted nature: <?= $h((string) ($substance['nature'] ?? 'unknown')) ?></p>
                            <p>Matter: <?= is_array($matter) ? '<q>' . $h($matter['text']) . '</q>' : 'unknown' ?></p>
                            <?php if (is_array($matter)): ?><p class="muted"><?= $h($source($matter)) ?></p><?php endif; ?>
                            <p>Settlement: <?= $h(match ($settlement['mode'] ?? 'unknown') {
                                'explicit' => $settlement['source']['text'],
                                'complete_obligation' => 'Completion of the stated obligation (supported expectation)',
                                default => 'unknown',
                            }) ?></p>
                            <?php if (($settlement['mode'] ?? null) === 'explicit'): ?><p class="muted"><?= $h($source($settlement['source'])) ?></p><?php endif; ?>
                            <?php if (!empty($substance['context'])): ?>
                                <p>Originating exchange (supporting evidence; may include other matters):</p>
                                <ul>
                                    <?php foreach ($substance['context'] as $line): ?>
                                        <li><?= isset($line['written']) ? 'Claimed sender ' : '' ?><?= $h($line['speaker']) ?>: <q><?= $h($line['text']) ?></q> <span class="muted">Source: <?= $h($line['ref']) ?></span></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                            <p>Evidence:</p>
                            <ul>
                                <?php foreach ($issue['evidence'] as $evidence): ?>
                                    <?php if (isset($evidence['written'])): ?><?= $letter($evidence['written']) ?><?php endif; ?>
                                    <li><?= $h($evidence['speaker']) ?>: <q><?= $h($evidence['quote']) ?></q>
                                        <span class="muted"><?= $h(implode(' · ', array_filter([(string) $evidence['label'], (string) ($evidence['backend'] ?? '')], static fn (string $part): bool => $part !== ''))) ?>
                                            · Source: <?= $h((string) ($evidence['ref'] ?? 'unknown')) ?><?= is_int($evidence['p'] ?? null) || is_float($evidence['p'] ?? null) ? ' · ' . $h((string) $evidence['p']) : '' ?></span></li>
                                <?php endforeach; ?>
                            </ul>
                        </details>
                        <form method="post" class="inline">
                            <?= $hidden() ?>
                            <input type="hidden" name="owner_id" value="<?= (int) $entry['owner_id'] ?>">
                            <input type="hidden" name="issue_id" value="<?= $h($issue['id']) ?>">
                            <button name="action" value="<?= $issue['muted'] ? 'unmute' : 'mute' ?>"><?= $issue['muted'] ? 'Unmute' : 'Mute' ?></button>
                            <?php if (isOpen($issue)): ?><button name="action" value="dismiss">Dismiss (Out-Of-Character)</button><?php endif; ?>
                        </form>
                    </div>
                <?php endforeach; ?>
            </article>
        <?php endforeach; ?>
    <?php endif; ?>

    <h2>Recent Activity</h2>
    <?php if ($activity === []): ?>
        <p class="muted">Nothing yet.</p>
    <?php else: ?>
        <table>
            <thead><tr><th scope="col">Time (UTC)</th><th scope="col">Event</th><th scope="col">Details</th></tr></thead>
            <tbody>
            <?php foreach ($activity as $row): ?>
                <?php $details = array_diff_key($row['fields'], ['event' => true, 'level' => true]); ?>
                <tr class="<?= $h($row['level']) ?>"><td><?= $h($row['created_at']) ?></td><td><?= $h($row['event']) ?></td>
                    <td><?= $h(implode(', ', array_map(static fn (string $key, mixed $value): string => $key . '=' . (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value), array_keys($details), $details))) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
<script>
(function () {
    var form = document.querySelector('[data-cast]');
    if (!form) { return; }
    var boxes = form.querySelectorAll('input[name="cast[]"]');
    var count = form.querySelector('[data-count]');
    function update() { count.textContent = Array.prototype.filter.call(boxes, function (box) { return box.checked; }).length; }
    form.querySelector('[data-select-all]').addEventListener('click', function () { boxes.forEach(function (box) { box.checked = true; }); update(); });
    form.querySelector('[data-clear]').addEventListener('click', function () { boxes.forEach(function (box) { box.checked = false; }); update(); });
    boxes.forEach(function (box) { box.addEventListener('change', update); });
}());
</script>
