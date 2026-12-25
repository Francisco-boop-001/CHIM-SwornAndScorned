<?php

/**
 * The Sworn & Scorned tab of CHIM's NPC editor: the open NPC's affinity changes and its own grievances and promises in
 * the active playthrough, read only. Mute and Dismiss stay on the plugin page.
 *
 * CHIM (Legacy) wrote affinity changes to CHIM's relationship map. CHIM has no affinity a plugin can write, so this
 * plugin keeps its own; this tab and the plugin's prompt line are the only places it shows.
 */
declare(strict_types=1);

use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginWebRequest;
use SwornAndScorned\Store;
use SwornAndScorned\SwornAndScornedPlugin;

use function SwornAndScorned\isOpen;

/** @var PluginWebRequest $web */
/** @var PluginContext $context */

require_once __DIR__ . '/../lib/bootstrap.php';
\SwornAndScorned\LogTarget::$context = $context;

$h = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$id = (int) ($_GET['character_id'] ?? 0);
$npc = $id > 0 ? $context->core()->npcs()->get($id) : null;
$store = new Store($context);
$playthrough = $store->playthrough();
?>
<link rel="stylesheet" href="<?= $h($web->baseUrl) ?>style.css">
<section class="sworn-and-scorned">
<?php if ($npc === null): ?>
    <p class="muted">No such NPC.</p>
<?php elseif ($playthrough === null): ?>
    <p class="muted">No save is loaded. Grievances, promises and affinity belong to a playthrough; load a save first.</p>
<?php else: ?>
    <?php
    $ledger = null;
    try {
        $ledger = $store->ledger($playthrough['id'], $id);
    } catch (\Throwable) {
    }
    $affinity = $store->affinity($playthrough['id'], $id)[$id] ?? [];
    $tracked = in_array($id, $store->cast($playthrough['id']), true);
    // Counterpart NPC names, read for the keys this NPC holds only.
    $names = [];
    foreach ([...array_keys($affinity), ...array_column($ledger['issues'] ?? [], 'counterpart')] as $key) {
        if (str_starts_with((string) $key, 'npc:') && !array_key_exists((int) substr((string) $key, 4), $names)) {
            $names[(int) substr((string) $key, 4)] = (string) ($context->core()->npcs()->get((int) substr((string) $key, 4))['name'] ?? '');
        }
    }
    $nameOf = static fn (string $key): string => SwornAndScornedPlugin::counterpartName($key, $playthrough['player_name'], array_filter($names)) ?? $key;
    ?>
    <p><?= $h((string) $npc['name']) ?> is <?= $tracked ? 'in' : 'not in' ?> the tracked cast. <span class="muted">Choose the cast on the Sworn &amp; Scorned page.</span></p>

    <h3>Affinity</h3>
    <p class="muted">Kept by this plugin only: CHIM has no affinity a plugin can change. Settled grievances and kept or broken promises move it, as CHIM (Legacy) moved relationship affinity, and the NPC is told of it when that person is nearby. It follows saves.</p>
    <?php if ($affinity === []): ?>
        <p class="muted">No change yet.</p>
    <?php else: ?>
        <table>
            <thead><tr><th scope="col">Toward</th><th scope="col">Affinity</th><th scope="col">Changes</th></tr></thead>
            <tbody>
            <?php foreach ($affinity as $key => $entry): ?>
                <tr><td><?= $h($nameOf((string) $key)) ?></td><td><?= $h(SwornAndScornedPlugin::affinityWord($entry['value'])) ?> (<?= $h(sprintf('%+d', $entry['value'])) ?>)</td><td><?= (int) $entry['changes'] ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <h3>Grievances And Promises</h3>
    <?php if ($ledger === null): ?>
        <p class="muted" role="status">Issue data unavailable because the saved ledger is invalid.</p>
    <?php elseif ($ledger['issues'] === []): ?>
        <p class="muted">None recorded.</p>
    <?php else: ?>
        <?php foreach ($ledger['issues'] as $issue): ?>
            <?php
            $counterpart = $nameOf($issue['counterpart']);
            $summary = match (true) {
                $issue['kind'] === 'grievance' => 'Grievance against ' . $counterpart,
                $issue['direction'] === 'owed_by_me' => 'Promised ' . $counterpart,
                default => $counterpart . ' promised',
            };
            ?>
            <div class="issue<?= isOpen($issue) ? '' : ' closed' ?>">
                <p><strong><?= $h($summary) ?></strong> · <?= $h($issue['status']) ?><?= $issue['dismissed'] ? ' · dismissed' : '' ?><?= $issue['muted'] ? ' · muted' : '' ?><?= $issue['origin'] === 'lore' ? ' · lore' : '' ?></p>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
<?php endif; ?>
</section>
