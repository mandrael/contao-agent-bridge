[Deutsch](README.md) · **English**

# Contao Agent CLI

Console commands for Contao that let AI agents (Claude Code, Codex via SSH) **read and write content
safely**: through Contao itself instead of raw SQL, with versioning, backend log, DCA checks and
callbacks. Every response is JSON.

**Status: early development.** One read and one write command available, more to follow (plan: `docs/plan.md`).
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
| `contao:agent:inventory` | Building blocks of the installation as JSON: content elements, modules, form fields, backend modules, page types, hooks, DCA of all tables with callbacks (read only) |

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
