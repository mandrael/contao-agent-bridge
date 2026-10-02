---
name: contao-agent-cli
description: Read and write Contao 5.3/5.7 through the contao:agent:* console commands (content, pages, news, events, forms, modules, members) – like the backend, with versions, undo and cache invalidation. Use when an agent has to explore or change content of a Contao installation.
---

# Operating Contao through contao:agent:*

German version (source): [SKILL.md](SKILL.md). Command overview: [README.en.md](README.en.md).

## Ground rules

- Call: `vendor/bin/contao-console contao:agent:<command> …` in the Contao directory (locally often `ddev exec contao-console …`).
- The response is always **one JSON line**: `{"status":"ok",…}` or `{"status":"error","code":"…","error":"…","fields":{…}}`.
- Values only as a **JSON object on stdin**, never as an argument: `echo '{"text":"<p>New</p>"}' | … record:update tl_content 42 --operator=claude`.
- Write commands need `--operator=<label>`; the installation maps the label to a backend user whose permissions apply.
  Never write SQL: no version, no log entry, no cache invalidation, no callbacks.
- Read first, then write: `record:get` returns a `fingerprint`; pass `--if-match=<fingerprint>` when writing.
- Unsure? `--dry-run` validates through the real save path and saves nothing.
- Never write to the same installation in parallel (deadlocks, exit 4). Work serially, retry once on exit 4.

## Exit codes and error codes

| Exit | Code | Meaning | Reaction |
|---|---|---|---|
| 0 | – | ok | check the result (`changed`, `version`) |
| 2 | `invalid_input` | wrong argument, option or JSON | fix the call |
| 2 | `unknown_field` | the table has no such field | read `describe <table> --type=<type>` |
| 2 | `not_in_palette` | field not in the active palette or read-only | also set the selector field (e.g. `addImage`) or use `record:get --palette` |
| 2 | `validation` | Contao rejected the value; `fields` names field and message | fix the value |
| 2 | `not_found` | record, page or table missing | check the ID |
| 3 | `denied` | permissions of the backend user, blocked table or hidden field | do not work around it; ask a human |
| 4 | `conflict` | fingerprint outdated, uniqueness violated or deadlock | read again, then write again |
| 1 | `internal`, `callback_response`, `restore_failed` | error in Contao or a callback | report the message, do not retry blindly |

On exit 2, 3 and 4 nothing has been saved.

## Workflows

**Explore.** `describe --types --operator=…` (allowed types) → `describe tl_content --type=text --operator=…`
(fields, JSON format, mandatory, options) → `record:list tl_content --where=pid=12 --where=ptable=tl_article` →
`record:get tl_content 42`. `content:list --page=<alias>` shows a page as articles with elements.

**Change text.** `record:get tl_content 42` → adjust the value → `record:update tl_content 42 --if-match=<fingerprint>
--operator=…` with only the changed fields. The response names `changed` and the new `version`.

**New element.** Get a template: `record:get tl_content <similar> --palette --operator=…` returns exactly the payload
`record:create` accepts. Adjust it, then `record:create tl_content --after=<id> --operator=…` (or `--into=<article>`,
`--before=<id>`; news content with `--ptable=tl_news`). Set selector fields (e.g. `addImage`) in the same payload,
otherwise `not_in_palette`.

**Move, show/hide.** `record:move <table> <id> --before=<id>`; `record:visibility <table> <id> --hide`.

**Undo.** Deleting returns `undo_id` → `undo <undo_id>` restores with the original ID. Older states:
`version:list <table> <id>` → `version:restore <table> <id> <version>`.

**Find events.** `event:search --place=Vienna --from=2026-10-01 --to=2026-12-31 [--published] [--with-content]`
resolves recurrences (`occurrences`); all-day events as dates, otherwise ISO 8601 with time zone.

**Link.** `page:anchors <page>` returns the ready link `{{link_url::<id>}}#<anchor>` for every article and every element
with a CSS ID and reports duplicate IDs.

**Verify.** `log:list --operator=<label> --limit=20` shows what this operator wrote (tokens, e-mail and IP addresses
redacted). Check the website: fetch the page; Contao invalidates the cache of affected pages itself.

## Limits

Blocked: `tl_user`, `tl_user_group` (read and write); not readable through the read commands: `tl_undo`, `tl_version`,
`tl_opt_in`, `tl_opt_in_related`, `tl_preview_link`; passwords, 2FA data and columns without an input field never appear in output.
DC_Table tables only (no files `tl_files`, no settings `tl_settings`). Members with login need a password and are
therefore created without login. All documented limits (German): [docs/grenzen.md](docs/grenzen.md).
