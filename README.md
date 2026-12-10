# Documentation Index

This index lives at `admin/README.md`. Start here when looking for project documentation. Open only the document relevant to the current task.

## Core

- [ADMIN_Readme.md](/admin/ADMIN_Readme.md) — Operational rules and shared API guidance for agents working in this repository.
- [API.md](/admin/API.md) — API routes, including the root `/game-api/` endpoints, methods, access rules, fields, responses, and game-module behavior.
- [AGENT.md](/admin/AGENT.md) — Project conventions, API inventory, and implementation guidance.
- [ARCHITECTURE.md](/admin/ARCHITECTURE.md) — Application structure, the Games module, and separate game/blog databases.
- [Chat integration](/admin/CHAT-INTEGRATION.md) — AI fallback, agent/player presence, WebSocket setup, and frontend integration.
- [Odds API](/admin/plugin/odds-api/README.md) — API settings, sports registry, free logo enrichment and daily aaPanel jobs, bookmaker odds iframe, caching, and deployment guide.

- [Plugins](/admin/plugin/README.md) — Independent Games and Odds API folders, navigation, removal and retained storage.

## Development

- [AI llms.txt generator](/admin/scripts/README.md#generate-llmsphp) — Generate or update public `llms.txt` from sitemaps with OpenRouter (`nvidia/nemotron-3.5-super-vl:free`).
- [Scripts guide](/admin/scripts/README.md) — Utility script requirements, commands, and maintenance precautions.
- [Cron guide](/Cron_Setup.md) — Utility script requirements, commands, and maintenance precautions.
- [Google AI Studio Frontend & SEO Prompt](/SYSTEM_IMPLEMENTATION_PROMPT.md) — Copy-paste prompt for Google AI Studio Apps (`aistudio.google.com/apps`) to build an SEO-focused frontend integrated with this CMS's public APIs.

## Deployment

- [Database configuration](/admin/ARCHITECTURE.md#database-configuration) — Default SQLite setup and optional MySQL settings.
- [Update guide](/admin/UPDATE.md) — Two-file updates, game database migration, backups, and daily game cron setup.

## SEO

- [Index Checker setup](/admin/scripts/INDEX-CHECKER.md) — Configure Search Console, IndexNow, daily checks, and sitemap discovery.

## Starting Guide
- using vs code change https://bygame.ph to the base url or domain of the website

## Prod deployment
- [AAPanel setup](/admin/AAPanelHelp.md)
