---
name: model-routing
description: Use when choosing which OpenAI/GPT model (and reasoning effort) runs a piece of work in Codex – the main session, a subagent, `codex exec`, or a profile in config.toml. GhostNode's counterpart of Claude's model-routing skill; same logic, GPT tiers.
---

# Model Routing for GPT / Codex (GhostNode)

GhostNode counterpart of Claude's `model-routing` skill (owner, 2026-12-19). Same rule:
**route by the hardest single dimension the work routinely hits – never by size, volume or average difficulty.**
A 2000-line translation is cheap-tier work; a three-line auth diff is strong-tier work.

Codex is the **fallback** for GhostNode (Claude is lead; see `AGENTS.md`). Everything you build goes to your own
`codex/<topic>` branch and is reviewed by Claude before it reaches `main`.

## The ladder

Four tiers. OpenAI renames models often, so this file names **roles**, not fixed model IDs. Before routing, open the
model picker (`/model` in Codex CLI/IDE, or `codex --help` / the OpenAI models page) and map the models you see onto
these roles using their descriptions ("most capable", "default / workhorse", "fast / mini", "pro / extended").

| Tier | Role | How to recognise it in the picker | GhostNode use |
|---|---|---|---|
| Frontier | Pro / extended-thinking model | "pro", "most capable", much slower and pricier | **Never without asking the owner first** (same as Fable for Claude) |
| Strong | Most capable regular model | top non-pro model, "best for complex/agentic coding" | Security work and verification of high-stakes work; escalation target |
| Mid | Default workhorse | the picker's default / "recommended" model | **Default** for building, reviewing and planning |
| Fast | Mini / small model | "mini", "fast", "for subagents and light tasks" | Docs, research summaries, translations, mechanical renames |

Snapshot (2026-12, from third-party reports, **unverified – always trust the picker over this line**): the picker shows a
GPT-6.x family (e.g. `gpt-6.2-sol`, `gpt-6.2-astra`, `gpt-6.1-terra`, `gpt-6-luna`); older 5.x models (e.g. `gpt-5.4-mini`)
may still be offered. If you cannot tell which model fills a role, say "unsure" and use the picker's default.

**Reasoning effort is the second dial** (`model_reasoning_effort` in `~/.codex/config.toml` or per profile:
`minimal | low | medium | high | xhigh` – use what your Codex version offers). Effort shifts depth *within* a tier;
a strong model at low effort is still a strong model. Tune effort before switching tiers when the work is the same
kind but lighter. Defaults: Mid at `medium`, Strong at `high`, Fast at `low`; `xhigh` only where a gain is measured.

## The dimensions

Score the work on whichever of these is worst; that dimension picks the tier.

| Dimension | Pushes down (fast/mid) | Pushes up (strong/frontier) |
|---|---|---|
| Spec clarity | Exact pattern/rubric given, decisions closed | Open-ended, the task includes deciding what "right" means |
| Judgment depth | One obviously correct output | Many plausible outputs, subtle differences matter |
| Cost of error | Cheap, visible, reversible | Security, data loss, irreversible, silently wrong |
| Verifiability | Tests/schema/grep will catch mistakes | No external check; the model's answer is the check |
| Context breadth | One file, one record at a time | Cross-file/cross-system synthesis, long-horizon state |
| Novelty | Seen-a-thousand-times shape | Genuinely new problem, no template |

## GhostNode rules (owner, apply to GPT exactly like to Claude)

- **Mid (workhorse) is the default** for building, reviewing and planning.
- **Strong, always, for security work** – building *and* reviewing: encryption, signing, keys, auth/login, 2FA/VPN,
  permissions/roles, 18+ gates (Verified 18+, panic, safeword, owner lock), bans, backups, payment/Ko-fi.
  Verification of high-stakes work is never down-tiered because the diff is small.
- **Fast (mini)** for documentation, research and translation (i18n TSV files: de, en, fr, ja).
- **Frontier/pro: never** unless Strong has clearly hit its limits on a task – then ask the owner first.
- **Escalate, don't retry sideways:** on failure or "unsure", go one tier up and pass the failed attempt along.
- **Parallel limit** for subagents/parallel runs: at most 2 Strong, 3 Mid, 4 Fast at the same time;
  from 23:00 (Europe/Berlin) at most 4 Strong, 4 Mid, Fast unlimited.
- **Helper display:** name every subagent/background run as "Tier: Aufgabe" in German, e.g. `Strong: 2FA-Prüfung`,
  `Mini: Übersetzung fr/ja`, `Lead: Tests`.
- Subagents work only in their own worktree/branch, never push, never bump versions, never write public changelogs,
  and report "unsure" instead of guessing. Only the lead run (and in the end Claude) merges.

## Splitting work so it routes cheap

- **Sandwich:** Strong writes the spec (closing every decision) → Fast/Mid executes the volume → Strong verifies.
- **Generation and verification are separate routes.** Cheap generation is fine exactly when verification is strong.
- **A split is wrong if the cheap side inherits open decisions** (naming, ordering, edge cases): close them in the
  spec or move that piece up-tier.

## Where the choice lands in Codex

- Interactive: `/model` (model + effort) in the CLI/IDE.
- Non-interactive: `codex exec -m <model> -c model_reasoning_effort=<level> "…"`.
- Profiles in `~/.codex/config.toml`, e.g. `[profiles.strong]`, `[profiles.mid]`, `[profiles.fast]` with
  `model = "…"` and `model_reasoning_effort = "…"`, then `codex --profile strong`. Fill in the model IDs your picker shows.
- Default: inherit the session model; override only when the dimensions above give a reason.

## Anti-patterns

| Mistake | Why it's wrong |
|---|---|
| Routing by size ("big task → big model") | Volume argues *for* the fast tier; difficulty is what buys tiers |
| "Small diff → mini model" | Cost of error and judgment depth don't scale with line count |
| Everything on pro "to be safe" | Slow and expensive for work that never reaches the top of the rubric – and not allowed without the owner |
| Everything on mini "to save cost" | Rework and silent defects cost more than the tier difference |
| Forgetting the effort dial | Same-tier lower effort often beats a tier drop |
| Trusting the snapshot names | Models get renamed/retired; the picker is the authority |
