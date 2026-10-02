[Deutsch](README.md) · **English**

# Contao Agent CLI

Console commands for Contao that let AI agents (Claude Code, Codex via SSH) **read and write content
safely**: through Contao itself instead of raw SQL, with versioning, backend log, DCA checks and
callbacks. Every response is JSON.

**Status: early development.** Read, update, create, move, delete with undo and versions available,
more commands to follow (plan: `docs/plan.md`).
Private repository (`mandrael/contao-agent-cli`); no publication and no Packagist registration
without explicit instruction.

---

## Goals

- **Target versions:** Contao 5.3 and 5.7 (LTS); 4.13 only if it works without significant effort.
- **Read:** events by location/calendar/period, content elements of a page with text excerpt, anchor targets.
- **Write through Contao:** show/hide content elements, write serialized fields (`headline`, `cssID`)
  correctly, insert elements at a given position, maintain records in bundle tables.
- **Safety net:** backup with `ROLLBACK.md` before writing, clear the HTTP cache after writing,
  check the page after writing.
- **No SQL/shell/PHP endpoint** and no unchecked mass assignment of DCA fields.

## Relation to other projects

- **`contao-mcp`** (private, `mandrael/contao-mcp`): predecessor with research, roadmap and staging infrastructure
  for an MCP server. It contains no Contao code. `contao-agent-cli` adopts its principles
  (write contract, rollback) and replaces the
  MCP server with console commands over SSH. `contao-mcp` remains unchanged.

## Commands

| Command | Purpose |
|---|---|
| `contao:agent:content:list --page=<id\|alias> [--excerpt=200]` | Content elements of a page per article with text excerpt (read only) |
| `contao:agent:record:update <table> <id> --operator=<label> [--dry-run]` | Update a record through the backend save path, values as JSON on stdin |
| `contao:agent:record:create <table> --into=<pid>\|--after=<id>\|--before=<id> [--ptable=] --operator=<label> [--dry-run]` | Create a record and save it right away (like “New” and “Save” in the backend), values as JSON on stdin |
| `contao:agent:record:move <table> <id> --into=<pid>\|--after=<id>\|--before=<id> [--ptable=] --operator=<label>` | Move a record (like “Cut” and “Paste”) |
| `contao:agent:record:visibility <table> <id> --show\|--hide --operator=<label> [--dry-run]` | Show or hide a record, with version |
| `contao:agent:record:delete <table> <id> --operator=<label>` | Delete a record, restorable via `undo_id` |
| `contao:agent:undo <undo-id> --operator=<label>` | Restore a deleted record with its original ID (like “Restore”) |
| `contao:agent:version:list <table> <id>` | Stored versions of a record (read only) |
| `contao:agent:version:restore <table> <id> <version> --operator=<label>` | Restore a version (like the backend version menu) |
| `contao:agent:describe --types --operator=<label>` | Content element, module and form field types the user may use (read only) |
| `contao:agent:describe <table> [--type=<palette>] [--ptable=] --operator=<label>` | Palettes of a table or fields of a palette with JSON format, mandatory flag, options and subpalettes (read only) |
| `contao:agent:record:get <table> <id> [--palette --operator=<label>]` | Record with fingerprint in the format create/update accept; `--palette` only the editable fields of the active palette (read only) |
| `contao:agent:record:list <table> [--where=field=value]… [--fields=a,b] [--limit=100]` | Records with equality filters (read only) |
| `contao:agent:event:search [--calendar=<ids>] [--place=<text>] [--from=YYYY-MM-DD] [--to=YYYY-MM-DD] [--published] [--with-content]` | Events by calendar, place (location or address) and period, recurring events resolved like on the website (read only) |
| `contao:agent:page:anchors <id\|alias>` | Anchors of a page (articles, content elements with CSS ID) with a ready link `{{link_url::<id>}}#<anchor>`, duplicate IDs reported (read only) |
| `contao:agent:log:list [--operator=] [--action=] [--source=BE\|FE] [--since=YYYY-MM-DD] [--search=] [--limit=50]` | System log, newest first, tokens in URLs and e-mail and IP addresses redacted (read only) |
| `contao:agent:inventory` | Building blocks of the installation as JSON: content elements, modules, form fields, backend modules, page types, hooks, DCA of all tables with callbacks (read only) |

Positions: `--into` appends to the end of the children of `<pid>`, `--after` places behind, `--before` in front of the sibling.
Tables without parent records (e.g. `tl_member`, `tl_theme`, `tl_form`) are created without a position option.
`--ptable` names the parent table for dynamic parents (`tl_content`: default `tl_article`, otherwise e.g. `tl_news`).
`--if-match=<fingerprint>` (update, visibility, move, delete) aborts with a conflict if the record changed since it was
read; every write response returns the fingerprint. Each write command runs in one transaction.

Read commands and write responses never output passwords, fields the backend hides (e.g. the 2FA secret) or internal
columns without an input field (tokens, log URLs); `tl_user`, `tl_user_group`, `tl_undo`, `tl_version`, `tl_opt_in` and
`tl_preview_link` (preview links) are not available to agents. Coverage and limits: [docs/abdeckung.tsv](docs/abdeckung.tsv), [docs/grenzen.md](docs/grenzen.md) (German).

Response is always one line of JSON: `{"status":"ok",...}` or `{"status":"error","code":"...","error":"...","fields":{...}}`.
Exit codes: 0 ok, 1 internal, 2 input or validation, 3 denied, 4 conflict (retry).

Example: `echo '{"headline":{"value":"New","unit":"h2"}}' | vendor/bin/contao-console contao:agent:record:update tl_content 42 --operator=claude`

Write commands need a mapping operator → backend user in the Contao installation (`config/config.yaml`):

```yaml
parameters:
    contao_agent_cli.operators:
        claude: redaktion-agent
```

## Documentation

- [Inventory](docs/inventar/): Contao 5.3 and 5.7 as JSON per table, callback risks (`callback-risiken.tsv`),
  comparison `diff-5.3-5.7.txt`; generated with `tools/inventar.sh <DDEV instance>` or `tools/inventar.sh --diff 5.3 5.7`.
- [Inventory and plan](docs/bestand-und-plan.md) (German): inventory of `contao-mcp` (local and on the server),
  requirements with derived commands, open decisions, sources.

## License

MIT, see [LICENSE](LICENSE).
