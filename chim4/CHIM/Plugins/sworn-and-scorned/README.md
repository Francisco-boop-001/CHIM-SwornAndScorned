# Sworn & Scorned for CHIM

The CHIM (CHIM 4.0.0 Beta) version of Sworn & Scorned. The CHIM (Legacy) version in [`server/`](../../../../server/)
is unchanged; this folder is an optional second version that runs on the new CHIM plugin system.

**PRE-ALPHA, like the original.** It tracks grievances and promises between NPCs and the player, judges them in the
background and adds at most one short reminder to an NPC's prompt. The llama's ledger, new filing cabinet.

## Install for CHIM

1. Install the repository's `chim4/` folder contents as one MO2 or Vortex mod, so the game sees
   `Data/CHIM/Plugins/sworn-and-scorned/`. There is no ESP, Papyrus or SKSE part.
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

Every judged exchange costs model calls: one or two chat calls, or many short decision calls. More cast means more
calls.

## How it maps to the CHIM (Legacy) version

| CHIM (Legacy) | CHIM |
|---|---|
| `context_pre.php` adds the note as `character_bottom` prompt injection | A `promptSection` after the character section, on player, Rechat and plugin turns |
| Own daemon (`worker.php`, `launcher.php`) scanning `eventlog` | The `evaluate` worker, run by CHIM's supervisor every 15 seconds, reading `core()->speech()` |
| Ledger in `core_npc_master.plugin_extended_data` | Ledger versions in the plugin's own table, rewound on `save.loaded` |
| Tables in `plugins.sworn_scorned_*` | Migrations in the plugin's schema `plugin_sworn_and_scorned` |
| Relationship LLM connector | **Evaluation Model** (`llm()->chat()`) |
| Jev on the OpenRouter Decisions API, with an optional encrypted key | **Use Decision Model** (`llm()->decide()`); the key and model are CHIM's Decisions connector |
| Web page with settings, cast, journal, Director view, mute/dismiss and Recent activity | Settings in `plugin.json`; the page keeps the cast, journal, Director View, Mute, Dismiss, Retry Failed Jobs and Recent Activity |
| Ten lore grudges in `lore_grudges.json` | The same file in `assets/`, seeded by the worker |

The domain files in `lib/` (evaluator, questions, ledger, apply, surfacing, lore and their helpers) are copies of the
files of the same name in `server/`, with only the namespace changed to `SwornAndScorned`. `lib/bootstrap.php` and
`lib/logging.php` are new. `src/` and `web/` hold the CHIM glue.

## Not ported yet, or different

- **Affinity.** CHIM has no NPC affinity a plugin can change, so fulfilled, broken, resolved and let-go issues change
  no opinion. The ledger still records the transition, and the log shows the delta it would have been.
- **Letters (written evidence).** CHIM has no written-evidence producer, so `written_evidence_v1` intake and its
  status endpoint are not ported. Spoken conversations work.
- **Dedicated Jev key, key encryption and `provision_key.php`.** Not needed: CHIM's connectors hold the keys.
- **Lore override file** (`<HerikaServer>/data/sworn_and_scorned_lore.json`). Not ported; edit
  `assets/lore_grudges.json` instead.
- **`NEVER_CLEAR_RELATIONSHIP_DATA` pause and the bounded foreground settle mode.** Not needed: ledger versions follow
  saves, and CHIM's supervisor runs the worker.
- **Audience.** CHIM's speech reader lists the lines an NPC was present for. A line addressed to someone else is not
  counted for a bystander, as before. The player counts as present on the turns the reminder is added to.
- **First read.** As before, talk from before a cast member's first scan is not judged.
- Ledger history keeps the newest 64 versions per NPC; loading a save older than that starts the NPC's ledger empty.

## Tested

On a local CHIM server: `plugins.php pack` passes with no warnings; the plugin links and loads; the page, the
status route, the settings form, cast saving, lore seeding, Mute, Dismiss, Director View, the save rewind, the
prompt reminder and one job through the evaluator and commit (with a scripted backend instead of a model) ran.
Gameplay, real model judgement, the decision-model path, dialogue and real sync from the game are not tested.
