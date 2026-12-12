# omnichannel-addons

Business addons of **SEO-OPS** in one peer-addon monorepo (Composer package `omnichannel/addons`). Every folder with
`addon.json` is a peer addon: SEO, Content, Content Projects, Keyword Foundation, Media, WordPress, Publishing,
Site Sync, Search Intelligence, AI Prompt, Agent Runtime, Seeding, Social.

## Role in SEO-OPS

| Repo | Role |
| --- | --- |
| `omnichannel-client` | Laravel 12 application shell + `App\Core` runtime, External Agent MCP / Manager API |
| `omnichannel-addons` | Business addons (SEO, Content, Content Projects, Keyword Foundation, …) |
| `desktop-agent` | Native Manager Desktop (Electron) — native AI providers, Keyword Foundation Survey |
| `seo-ops-semantic` | Python semantic engine — embeddings, keyword grouping |

## Requirements

PHP 8.2+; runs inside `omnichannel-client` (no standalone app).

## Local setup

The client requires this repo as a Composer path package and discovers addons from the `addons/` junction
(`../omnichannel-addons`) or `OMNICHANNEL_ADDONS_PATH`.

## Tests

Run from the client: `php vendor/bin/phpunit --filter <TestName>` (each addon keeps its tests in `<addon>/tests`).

## Production

Deployed by file copy to `/www/wwwroot/seo-ops-addons` together with the client — see the client's
`docs/operations/DEPLOYMENT.md` (backup, migrations, rollback).

## Structure

Each addon: `src/`, `database/migrations/`, `routes/`, `resources/`, `config/`, `lang/`, `tests/`.
Owner per feature: [AGENTS.md](AGENTS.md). Compatibility shell: `seo-content-ai-compat/` (legacy slug `seo-content-ai`).

## Documentation

[AGENTS.md](AGENTS.md) (owners, rules) · [docs/modules/](docs/modules/) (module docs) · [design.md](design.md) (UI design).
