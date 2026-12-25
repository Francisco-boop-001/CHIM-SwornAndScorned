# Sworn & Scorned for CHIM

The CHIM (CHIM 4.0.0 Beta) version of Sworn & Scorned. The CHIM (Legacy) version in [`server/`](../../../../server/)
is unchanged; this folder is an optional second version that runs on the new CHIM plugin system.

**PRE-ALPHA, like the original.** It tracks grievances and promises between NPCs and the player, judges them in the
background and adds at most one short reminder to an NPC's prompt. The llama's ledger, new filing cabinet.

## Install for CHIM

1. No release ships the CHIM version yet, so the release ZIPs are CHIM (Legacy) only. Download this repository
   (**Code > Download ZIP**) and install its `chim4/` folder contents as one MO2 or Vortex mod, so the game sees
   `Data/CHIM/Plugins/sworn-and-scorned/`. There is no ESP, Papyrus or SKSE part. Until a release ships the CHIM
   version, Server Plugins may offer the latest CHIM (Legacy) release as an update; do not install it on CHIM.
2. Start Skyrim with CHIM. CHIM uploads the plugin to the CHIM server and turns it on when the game connects.
3. Open **CHIM menu > Plugins** in game, or **Settings > Tools > Server Plugins** on the server, and turn on
   **Track Unfinished Business**. It starts off.
4. Open the plugin's page (**Open** on Server Plugins), load a save, pick the cast and **Save Cast**.

For CHIM (Legacy), install the release files as before. Do not mix the two: CHIM (Legacy) runs on HerikaServer and
CHIM on the new CHIM server.

## Settings

| Setting | What it does |
|---|---|
| Track Unfinished Business | The on switch. Off by default. |
| Evaluation Model | The chat connector that judges conversations. Global uses the dialogue connector. Use one that answers in JSON. |
| Use Decision Model (Experimental) | Ask CHIM's decision model each question first; the evaluation model takes over when no decision model is set up. |
| Decision Connector | The decision connector for that. Global uses CHIM's Decisions connector. |
| Lore Grudge Overrides | Optional. A JSON document in the format of `assets/lore_grudges.json`. Its seeds replace built-in seeds with the same id and add new ones. Up to 8,000 characters. |

Every judged exchange costs model calls: one or two chat calls, or many short decision calls. More cast means more
calls.

## How it maps to the CHIM (Legacy) version

| CHIM (Legacy) | CHIM |
|---|---|
| `context_pre.php` adds the note as `character_bottom` prompt injection | A `promptSection` after the character section, on player, Rechat and plugin turns |
| Own daemon (`worker.php`, `launcher.php`) scanning `eventlog` | The `evaluate` worker, run by CHIM's supervisor every 15 seconds, reading `core()->speech()` |
| Ledger in `core_npc_master.plugin_extended_data` | Ledger versions in the plugin's own table, rewound on `save.loaded` |
| Affinity written to CHIM's relationship map (`extended_data.relationships`) | Plugin-local affinity in the plugin's own table, rewound on `save.loaded`. A prompt line tells the NPC how its feelings toward the people around it changed; the **Sworn & Scorned** tab of the NPC editor and the journal show the values |
| Letters: `written_evidence_v1` rows Sealed Fates wrote to `eventlog` | Letters read from the optional [Sealed Fates](https://github.com/Francisco-boop-001/CHIM-SealedFates) CHIM plugin's `written_evidence` service, judged like the legacy letters |
| Lore override file `<HerikaServer>/data/sworn_and_scorned_lore.json` | The **Lore Grudge Overrides** text setting, the same JSON format |
| Mention window: the newest 4 lines of the last 120 seconds, with exactly the same people | The newest 4 lines of the last 40 game minutes (120 seconds at Skyrim's default timescale), with exactly the same NPCs present |
| Tables in `plugins.sworn_scorned_*` | Migrations in the plugin's schema `plugin_sworn_and_scorned` |
| Relationship LLM connector | **Evaluation Model** (`llm()->chat()`) |
| Jev on the OpenRouter Decisions API, with an optional encrypted key | **Use Decision Model** (`llm()->decide()`); the key and model are CHIM's Decisions connector |
| Web page with settings, cast, journal, Director view, mute/dismiss and Recent activity | Settings in `plugin.json`; the page keeps the cast, journal, Director View, Mute, Dismiss, Retry Failed Jobs and Recent Activity |
| Ten lore grudges in `lore_grudges.json` | The same file in `assets/`, seeded by the worker |

The domain files in `lib/` (evaluator, questions, ledger, apply, surfacing, lore and their helpers) are copies of the
files of the same name in `server/`, with only the namespace changed to `SwornAndScorned`. `lib/bootstrap.php` and
`lib/logging.php` are new. `src/` and `web/` hold the CHIM glue.

## Not ported yet, or different

- **Affinity is plugin-local.** CHIM has no NPC affinity a plugin can write (its authored and learned relationships
  were removed), so the same changes as before (+2 resolved, +1 let go, +2 a promise to the NPC kept, -3 broken) are
  kept by this plugin, within -100..100. CHIM's own prompts, other plugins and CHIM's relationship pages do not see
  them; only this plugin's prompt line, page and NPC tab do. Profile and relationship locks no longer apply.
- **Letters need Sealed Fates for CHIM.** Without it, or with a version that does not offer the `written_evidence`
  service at version 1, letters are not judged; spoken conversations work. The CHIM (Legacy) status and enqueue
  calls (`writtenEvidenceStatus()`, `enqueueWrittenEvidence()`) are not offered: the worker reads new letters every
  15 seconds by itself. The letter's playthrough scope is a number derived from the playthrough id, and its receipt and
  operation ids are derived from the document id, because CHIM playthrough ids are UUIDs and Sealed Fates sends no
  receipt ids. Sealed Fates hands over an NPC's newest 50 letters with no cursor, so when more than 50 wait for one
  NPC, the older ones are never read.
- **Dedicated Jev key, key encryption and `provision_key.php`.** Not needed: CHIM's connectors hold the keys.
- **Lore overrides** hold up to 8,000 characters (the legacy file took 256 KiB), about 25 seeds.
- **`NEVER_CLEAR_RELATIONSHIP_DATA` pause and the bounded foreground settle mode.** Not needed: ledger versions follow
  saves, and CHIM's supervisor runs the worker.
- **Audience.** CHIM's speech reader lists the lines an NPC was present for. A line addressed to someone else is not
  counted for a bystander, as before. The player counts as present on the turns the reminder is added to, and the
  mention window compares the NPCs present, not the player.
- **First read.** As before, talk from before a cast member's first scan is not judged. Letters it already read are.
- **Save loads.** Every write is stamped with the newest event or the last load, whichever is later, so a load removes
  what was written after the loaded moment: ledger changes, affinity changes, Mute and Dismiss from the page, and lore seeds.
  An exchange from before the loaded moment that was judged after it is judged again.
- Ledger history keeps the newest 64 versions per NPC, and the newest 200 judged lines; loading a save older than
  that starts the NPC's ledger empty.

## Tested

On a local CHIM server, with probes instead of a game: see the pull request for the exact list. Gameplay, real
model judgement, the decision-model path, dialogue, real sync from the game and a real Sealed Fates letter are not
tested.
