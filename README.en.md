[Deutsch](README.md) · **English**

# Contao Agent CLI

Console commands for Contao that let AI agents (Claude Code, Codex via SSH) **read and write content
safely**: through Contao itself instead of raw SQL, with versioning, backend log, DCA checks and
callbacks. Every response is JSON.

**Status: early development.** First read command available, write commands to follow.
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

Response is always JSON: `{"status":"ok",...}` or `{"status":"error","error":"..."}` with exit code 1.

## Documentation

- [Inventory and plan](docs/bestand-und-plan.md) (German): inventory of `contao-mcp` (local and on the server),
  requirements with derived commands, open decisions, sources.

## License

MIT, see [LICENSE](LICENSE).
