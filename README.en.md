[Deutsch](README.md) · **English**

# Agent Bridge for Contao

Console commands for Contao that let AI agents (Claude Code, Codex via SSH) **read and write content
safely**: through Contao itself instead of raw SQL, with versioning, backend log, DCA checks and
callbacks. Every response is JSON.

**Status: version 0.2.0.** Reading, exploring, updating, creating, moving and deleting with undo and versions, files (find,
usages, folders, upload, metadata, move, delete), templates (with write switch) and task commands for registrations
(`inspiredminds/contao-event-registration`), the Notification Center, RockSolid Custom Elements, members, OpenGraph and form
submissions are done and tested against the Contao demo 5.3 and 5.7 (coverage: `docs/abdeckung.tsv`, limits: `docs/grenzen.md`).
MCP access over HTTPS is **experimental**: built and tested with Claude Code and Codex; acceptance with claude.ai is still
pending (section "MCP over HTTPS").

## Requirements

- PHP 8.2 or later
- Contao 5.3 or later within 5.x (`contao/core-bundle ^5.3`); tested with 5.3.53 and 5.7.16
- Access to the installation's console (`vendor/bin/contao-console`), e.g. over SSH

## Installation

```bash
composer require mandrael/contao-agent-bridge
```

Alternatively search for `mandrael/contao-agent-bridge` in the Contao Manager and install it. Then update the database:

```bash
vendor/bin/contao-console contao:migrate
```

**Never use `--with-deletes`:** it drops every table and column that is not part of the current database schema, including data of other or temporarily removed extensions. The bridge does not need it; it only adds its own tables and columns.

Without configuration the bridge writes nothing (fail-closed); only revoking MCP keys and OAuth grants (`agent:mcp:token revoke`, `agent:mcp:oauth revoke`) needs console access alone. Read commands need no operator: whoever may run the console may read. In the installation's `config/config.yaml`, define which operator name
maps to which backend user; empty = locked (see also the example under "Commands"):

```yaml
parameters:
    agent_bridge.operators:
        claude: redaktion-agent
```

Then run `vendor/bin/contao-console cache:clear` and call `vendor/bin/contao-console agent:skill`: it prints the guide for
agents in the installed version.

## Security notes

The bridge writes only through Contao's own save path and only as a backend user that is mapped to an operator in
`agent_bridge.operators` (no entry: everything is refused). It offers no SQL, shell or PHP endpoint; it never outputs passwords,
hidden fields or fields ending in `token`. Use a dedicated backend user for agents with exactly the permissions needed, never your
administrator account, check writes with `--dry-run` first and keep MCP access switched off as long as you do not need it.
Please do not report vulnerabilities publicly but as described in [SECURITY.md](SECURITY.md).

---

## Goals

- **Target versions:** Contao 5.3 and 5.7 (LTS).
- **Read:** events by location/calendar/period, content elements of a page with text excerpt, anchor targets.
- **Write through Contao:** show/hide content elements, write serialized fields (`headline`, `cssID`)
  correctly, insert elements at a given position, maintain records in bundle tables.
- **Safety net:** versions and undo like the backend, targeted HTTP cache invalidation, dry run (`--dry-run`) and
  protection against lost updates (`--if-match`).
- **No SQL/shell/PHP endpoint** and no unchecked mass assignment of DCA fields.

## Relation to other projects


## Commands

| Command | Purpose |
|---|---|
| `agent:content:list --page=<id\|alias> [--excerpt=200]` | Content elements of a page per article with text excerpt (read only) |
| `agent:record:update <table> <id> [--publish] [--force] [--if-match=<fingerprint>] --operator=<label> [--dry-run]` | Update a record through the backend save path, values as JSON on stdin |
| `agent:record:create <table> --into=<pid>\|--after=<id>\|--before=<id> [--ptable=] [--publish] [--force] --operator=<label> [--dry-run]` | Create a record and save it right away (like “New” and “Save” in the backend), values as JSON on stdin |
| `agent:record:move <table> <id> --into=<pid>\|--after=<id>\|--before=<id> [--ptable=] [--publish] [--if-match=<fingerprint>] --operator=<label>` | Move a record (like “Cut” and “Paste”) |
| `agent:record:visibility <table> <id> --show\|--hide [--publish] [--force] [--if-match=<fingerprint>] --operator=<label> [--dry-run]` | Show or hide a record, with version |
| `agent:record:delete <table> <id> [--force] [--if-match=<fingerprint>] --operator=<label> [--dry-run]` | Delete a record, restorable via `undo_id`; `cascade` lists the number of rows deleted with it per table (e.g. the registrations of an event), `--dry-run` shows it, rolls back the database and calls no `ondelete_callback` (cache tags are still invalidated); a notification in use (`tl_nc_notification`) only with `--force` (otherwise exit 4 with counts per table, also in a dry run) |
| `agent:undo <undo-id> [--publish] [--force] --operator=<label>` | Restore a deleted record with its original ID (like “Restore”); if the undo entry holds columns that no longer exist, exit 4 (Contao would discard their values and the entry), `--force` accepts the loss and names `dropped_fields` |
| `agent:version:list <table> <id>` | Stored versions of a record (read only) |
| `agent:version:restore <table> <id> <version> [--publish] [--force] --operator=<label> [--dry-run]` | Restore a version (like the backend version menu); reports beforehand `dropped_fields` (columns of the version that no longer exist), `reset_fields` (current values that would be emptied: columns added later, unique fields whose version value is now taken) and `skipped_fields` (not versioned or unique field already empty); non-empty `reset_fields` → exit 4, `--force` restores anyway |
| `agent:describe --types --operator=<label>` | Content element, module and form field types the user may use (read only) |
| `agent:describe <table> [--type=<palette>] [--ptable=] --operator=<label>` | Palettes of a table or fields of a palette with JSON format, mandatory flag, options and subpalettes (read only); `writable: false` for fields Contao does not save (`readonly`, `disabled`, password, widgets that submit nothing such as `dcaWizard`), with `reason` `secret` (name ending in `token`) or `unsupported_widget` (MultiColumnWizard, widget without class) for fields agents never write; `properties` for `og_properties` (allowed properties per `og_type`) |
| `agent:record:get <table> <id> [--palette --operator=<label>]` | Record with fingerprint in the format create/update accept; `--palette` the editable fields of the active palette without widgets that submit nothing (dcaWizard), plus `not_in_payload`, `not_in_payload_empty` (empty text) and `not_in_payload_count` (stored fields and columns outside the payload that a copy does not take over; never hidden fields), `do_not_copy` (`doNotCopy` and `fallback` fields that “Duplicate” resets) and `locked_fields` (palette fields agents cannot write; not in the payload) (read only) |
| `agent:record:list <table> [--where=field=value]… [--fields=a,b] [--limit=100]` | Records with equality filters (read only) |
| `agent:file:list <folder> [--deep] [--name=] [--ext=] [--type=file\|folder] [--limit=100] [--operator=<label>]` | Folder contents below `files/` or search through all subfolders, with UUID, size and modification time (read only) |
| `agent:file:get <path\|uuid> [--operator=<label>]` | File or folder with UUID, size, dimensions, hash, metadata per language, public yes/no, URL and fingerprint (read only) |
| `agent:file:usages <path\|uuid> [--operator=<label>]` | Where the file is used: directly, through descendants and indirectly through folders; free-text matches separately as `hints` (read only) |
| `agent:file:mkdir <path> [--public] --operator=<label> [--dry-run]` | Create a folder below `files/`, nested folders included; `--public` makes the new (deepest) folder public, below a public folder it is public anyway |
| `agent:file:upload <folder> <name> [--overwrite] --operator=<label> [--dry-run]` | Upload a file from stdin (raw bytes, `< file.jpg`) into an existing folder like the backend (name sanitized, `uploadTypes`, `maxFileSize`, SVG sanitized, large images scaled down to `imageWidth`/`imageHeight`, hooks such as image compression); active content (`html`, `js`, `php` …, also `x.php.jpg`) is always blocked; an existing target only with `--overwrite` (the UUID stays, the old content is gone, users of the file are purged from the cache); the result reports size before/after, dimensions, `compressed` and hook messages as `warnings`; with proper-filenames active only names the extension would not change (otherwise exit 2 with a suggestion in `fields.name`) |
| `agent:file:meta <path\|uuid> --operator=<label> [--if-match=] [--dry-run]` | Metadata per language (`{"meta": {"de": {"alt": "…"}}}`, `null` removes a language) and important part (`importantPart*`) as JSON on stdin; other languages are kept, with version |
| `agent:file:move <from> <to> --operator=<label> [--dry-run]` | Move and rename a file or folder (like "cut" and "rename"), the UUID stays (for all descendants too); not from or into `.nosync` folders, not a case-only change; refused while `tl_files` does not match the disk |
| `agent:file:delete <path\|uuid> [--recursive] [--force] --operator=<label> [--dry-run]` | Delete permanently like the backend (no undo); refused while the file or its content is in use, also through a folder as with galleries and downloads (without `--force`); folders with content only with `--recursive` |
| `agent:event:search [--calendar=<ids>] [--place=<text>] [--from=YYYY-MM-DD] [--to=YYYY-MM-DD] [--published] [--with-content] [--limit=100]` | Events by calendar, place (location or address) and period, recurring events resolved like on the website (read only) |
| `agent:page:anchors <id\|alias>` | Anchors of a page (articles, content elements with CSS ID) with a ready link `{{link_url::<id>}}#<anchor>`, duplicate IDs reported (read only) |
| `agent:log:list [--operator=] [--action=] [--source=BE\|FE] [--since=YYYY-MM-DD] [--search=] [--limit=50]` | System log, newest first, tokens in URLs and e-mail and IP addresses redacted (read only) |
| `agent:booking:list <event-id> [--with-data] [--limit=100]` | Registrations of an event (only with `inspiredminds/contao-event-registration`): the extension's own numbers (booked, waiting, cancelled, free, full), deadlines, `pending_advancement` (who moves up from the waiting list on the next save of a registration or cron run, with mail); form data only with `--with-data`, the cancellation key `uuid` never (read only) |
| `agent:nc:show <id> [--with-text] --operator=<label>` | Notification (only with `terminal42/notification_center`) with messages, gateway, languages (without text, all fields with `--with-text`), users (forms, modules, events; only counts from modules the user may not open) and tokens per field context, for forms with `form_<field>` (read only) |
| `agent:nc:check [<id>] --operator=<label>` | Checks without sending: tokens `unknown_token`/`unverified_token`, hidden message, missing language, fallback or gateway, language without recipients, no active message, type not matching the user, dangling references; exit 0 also with findings (read only) |
| `agent:template:list --operator=<label>` | Templates below `templates/` (only `.html5` and `.html.twig`) with type, SHA-256, size, whether they override a core template, and whether they could ever be writable (not: `templates/bundles/`, `be_*`, `backend/`); plus the write switch state; admin operators only (read only) |
| `agent:template:get <path> [--with-core] --operator=<label>` | Content and SHA-256 of a template below `templates/` and the core template it overrides (path and origin, with `--with-core` its content too); admin operators only, no `..`, no symlink (read only) |
| `agent:template:create <path> --from=<name> [--dry-run] --operator=<label>` | Creates a new template below `templates/` (raw content on stdin, otherwise a copy of the core template `--from`); only in existing folders, `.html5` in `templates/` or a theme folder, Twig before Contao 5.7 only without active APCu; then rebuilds the template hierarchy and clears Twig and HTTP cache; `template:restore` removes the file again; admin operators only while the switch is open |
| `agent:template:put <path> --expect-sha256=<sha> [--dry-run] --operator=<label>` | Replaces an existing template below `templates/` (raw content on stdin); admin operators only while the switch is open; lint (not a security filter), backup, atomic replacement, Twig and HTTP cache cleared; `--dry-run` shows diff and lint |
| `agent:template:restore <id> --operator=<label>` | Restores the state before a `template:put` byte for byte (ID from its result), only if the file is still as the bridge wrote it; admin operators only while the switch is open |
| `agent:inventory` | Building blocks of the installation as JSON: content elements, modules, form fields, backend modules, page types, hooks, DCA of all tables with callbacks (read only) |
| `agent:mcp:token create --operator=<label> [--expires=YYYY-MM-DD]`<br>`agent:mcp:token list`<br>`agent:mcp:token revoke <id>` | Access keys for the MCP endpoint (HTTPS, switch `agent_bridge.mcp.enabled`): `create` prints the key exactly once (only the hash is stored, valid 90 days by default, only for operators whose backend user is an administrator, bound to that user: a relabelled operator or a recreated user invalidates it), `revoke` takes effect immediately; never offered as an MCP tool |
| `agent:mcp:oauth list`<br>`agent:mcp:oauth revoke <grant_id>` | OAuth grants of the MCP endpoint (switch `agent_bridge.mcp.oauth.enabled`; given by administrators in the backend, never via CLI): `list` shows id, client, operator, user, status, expiry and last use, `revoke` takes effect at once on access and refresh tokens; never an MCP tool |
| `agent:skill [--lang=de\|en] [--format=text\|json] [--snippet]` | "START HERE": agent guide (`SKILL.md`) of the installed version as plain text with a header line (bundle and Contao version); `--format=json` in the usual envelope; `--snippet` prints a paragraph for the agent's `CLAUDE.md`/`AGENTS.md` instead (project path, PHP binary, operator labels only); no path argument, read from the package directory (read only) |

Positions: `--into` appends to the end of the children of `<pid>`, `--after` places behind, `--before` in front of the sibling.
Tables without parent records (e.g. `tl_member`, `tl_theme`, `tl_form`) are created without a position option; trees
(`tl_page`, `tl_node`) without a position as a new root at the end, only where the backend offers “paste into root”.
`--ptable` names the parent table for dynamic parents (`tl_content`: default `tl_article`, otherwise e.g. `tl_news`).
`--if-match=<fingerprint>` (update, visibility, move, delete) aborts with a conflict if the record changed since it was
read; every write response returns the fingerprint. Each write command runs in one transaction.
Contao 5.7: saving to tables with virtual fields discards stored JSON keys without a field definition (e.g. after removing an
extension); the bridge refuses with exit 4, `--force` (update, visibility, create) accepts it and names `dropped_fields`. On
`tl_member`, `--force` also accepts newsletter changes, pending e-mail changes and a changed login name, on `tl_autolink`
regular expressions (see "Own bundles"), on `tl_comments` notifying the subscribers (see "Newsletters and comments").

Read commands and write responses never output passwords, fields the backend hides (e.g. the 2FA secret), fields whose name
ends in `token` (also in form data and RSCE as `[redacted]`) or internal columns without an input field (tokens, log URLs);
agents never write token fields or MultiColumnWizard fields (exit 3); errors about duplicate values never name the value; `tl_user`, `tl_user_group`, `tl_undo`, `tl_version`, `tl_opt_in` and
`tl_preview_link` (preview links), the newsletter deny list `tl_newsletter_deny_list` and the comment subscribers `tl_comments_notify`
are not available to agents. Coverage and limits: [docs/abdeckung.tsv](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/abdeckung.tsv), [docs/grenzen.md](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/grenzen.md) (German).

Files: paths are relative to the project and lie exactly below `files/` (no `..`, no symlink, no `filesX/`); without
`--operator` the command reads without a user context, with an operator the backend user's `files` module and filemounts
apply. File fields (`singleSRC`, `multiSRC` …) accept a UUID or a path `files/…` in `record:create` and `record:update`;
an unknown file gives exit 2 naming the field. `record:list --where=singleSRC=<uuid>` filters on UUID columns.
Writing file commands change the disk and `tl_files` without a shared transaction and read the result back (mismatch: exit 1
`inconsistent`); `file:delete` is final (no undo) and refuses files in use without `--force`; upload only through stdin, active
content (`html`, `js`, `php` …) always blocked. Limits: [docs/grenzen.md](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/grenzen.md) (German). Agents fetch the guide that matches
the installed version with `agent:skill`.

Response is always one line of JSON: `{"status":"ok",...}` or `{"status":"error","code":"...","error":"...","fields":{...}}`.
Exit codes: 0 ok, 1 internal, 2 input or validation, 3 denied, 4 conflict (retry).
Write responses (`create`, `update`, `visibility`, also `--dry-run`) list notes on a record saved as in the back end (status ok)
under `warnings`: `contao_messages` (error messages Contao or an extension leaves for the next page while saving, e.g. failed
geocoding) and `emptied_fields` (sent, non-empty fields that are empty afterwards, e.g. an unknown icon key). Without notes,
`warnings` is absent. Messages from `onsubmit_callback`s (e.g. geocoding) only appear in the real run; a dry run does not run
these callbacks.
Write commands also report the mails the operation triggered, such as a waiting-list advancement notification (counts
only): `mails_triggered` (total), of which `mails_queued` (handed to Messenger) and `mails_sent` (handed to the transport
directly). They count attempts before sending; whether delivery succeeds is not shown. What matters is `mails_triggered > 0`.
Only mail through the Symfony Mailer is seen (Notification Center 2 with the "mailer" gateway); custom gateways or
transports without the event dispatcher are not. With `--dry-run` no mail sent through the Symfony Mailer goes out; for
registrations (`tl_event_registration`) the dry run includes the `onsubmit_callback` and so shows the mail the real save
would trigger.

Registrations (booking, only with `inspiredminds/contao-event-registration`): set up registration on an event (`reg_*` with
`reg_enable` and `reg_form` in one payload via `record:update tl_calendar_events`), count registrations with `agent:booking:list`,
confirm (`confirmed`) and cancel (`cancelled`, `--dry-run` first: `mails_triggered` shows the advancement mail) through
`record:update tl_event_registration`. There is no create and no export; `waiting` and `form_data` are not writable. The extension
decides who moves up from the waiting list: right away when a registration is saved, after changes to `reg_*` and after deleting
only with the hourly cron job (upcoming events only); `booking:list` shows it as `pending_advancement`. Deleting an event deletes its
registrations with it (`agent:undo` restores them). Details and evidence (German): [docs/grenzen.md](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/grenzen.md).

Notifications (Notification Center 2, only with `terminal42/notification_center`): edit through `record:*` (`tl_nc_notification` →
`tl_nc_message` → `tl_nc_language`), `agent:nc:show` first, `agent:nc:check <id>` after every text change. Saving sends no mail
but takes effect on the next real delivery. Gateways (`tl_nc_gateway`) are read only (writing: exit 3). `record:delete` refuses a
notification in use (exit 4 with its users); `--force` only after `agent:nc:show`, `agent:undo` restores it with its messages and
languages. `fallback: true` on a language takes the fallback from the previous fallback language without a version; the
response names it in `side_effects`. There is no send or preview command.

RockSolid Custom Elements (`madeyourday/contao-rocksolid-custom-elements` 2.5): `describe --type=rsce_<name>` shows the standard
fields and the schema of `rsce_data` (field types, mandatory, default, options, lists with `maxItems`, `dependsOn`, file fields)
with a sample object. `record:get` returns `rsce_data` of elements and
modules of type `rsce_*` as an object (every field of the configuration, lists as arrays, files with UUID and path).
`record:update` and `record:create` accept this object: single fields are merged with the stored data, lists are replaced as a
whole (every entry complete, otherwise exit 2), `maxItems` and unknown keys → exit 2. RSCE does not save fields behind an unmet
`dependsOn`; the response lists them (also with `--dry-run`) under `dropped`. Still blocked: `rsce_data` as text, `rsce_field_*`
directly, type changes to, from or between `rsce_*` and types without a configuration file (exit 2). Other fields, visibility,
moving, deleting with `agent:undo` and `agent:version:restore` leave `rsce_data` unchanged.

Example: `echo '{"rsce_data":{"buttonLabel":"Book now"}}' | vendor/bin/contao-console agent:record:update tl_content 42 --operator=claude --dry-run`

Example: `echo '{"headline":{"value":"New","unit":"h2"}}' | vendor/bin/contao-console agent:record:update tl_content 42 --operator=claude`

**Members and Member Directory** (`mandrael/contao-member-directory`, optional): anything that publishes a person or grants
access (`dirPublish`, `disable`, `start`, `stop`, `groups`, `dirAccessSetup`, `login`, new or moved locations, `--show`, `undo` and
`version:restore` of published states) needs `--publish` (exit 2 otherwise); retracting always works. Applications
(`dirApplication`) are decided in the back end only. `record:delete tl_member` with a member folder or newsletter subscriptions
needs `--force` (exit 4 otherwise, with files, bytes and subscriptions), because `agent:undo` does not bring that data back.
Independent of the bundle: if saving a member would change newsletter subscriptions (Contao does that by SQL without a version),
exit 4 without `--force`. Every response counts external HTTP requests (`http_requests`); a dry run never sends one (exit 2
`dry_run_network` otherwise).
With `mandrael/contao-confirm-member-email-change`: an e-mail change while a confirmation link or a revoke link to the previous
address is open needs `--force` (exit 4 otherwise: the link would later write the address back). With the setting "e-mail as
username" the bundle sets the login name on every save; if it changes, exit 4 without `--force` (the response then names
`side_effects.username_changed`, the new name only in `changed`), the dry run reports `side_effects.username_may_change`
beforehand.

**Own bundles** (`mandrael/contao-autolink`, `contao-maplibre`, `contao-event-tags`, optional): a `tl_autolink` term with `regex`
needs a pattern that compiles and does not already fail on an empty text (exit 2 on the field `tag` otherwise) and `--force`
(exit 3 otherwise) as soon as `regex` or `tag` changes, also on create, in a dry run and on `agent:undo`. After every effective write of a map location (`tl_maplibre_location`) the bridge removes all
pages with a map from the HTTP cache; changes to autolink terms stay invisible until the cache expires (the bundle sets no cache
tags). A key-value wizard without rows (`null` from `record:get --palette`) is saved as an empty list.

**OpenGraph and form submissions** (`numero2/contao-opengraph3` 4.3/5.0, `terminal42/contao-leads` 3.2/3.3, optional): the bridge
reads and writes `og_properties` as a list of `{property, value}`; `describe` lists the allowed properties per `og_type` under
`properties`, anything else is exit 2, an `og_type` change without matching rows exit 4. Submissions (`tl_lead`, `tl_lead_data`,
`tl_lead_export`) are read only (writing: exit 3); values of password fields and of fields ending in `token` appear as
`[redacted]`. Files uploaded with a submission count as usages; changing `leadEnabled`, `leadMain`, `leadPeriod` or
`leadPurgeUploads` on `tl_form` needs `--force` (exit 4 otherwise), because the extension deletes submissions afterwards.

**Newsletters and comments** (`contao/newsletter-bundle`, `contao/comments-bundle`, optional): channels (`tl_newsletter_channel`) and
newsletters (`tl_newsletter`) use the normal write path with the permissions of the mapped user; **the bridge can never send**
(no command and no MCP tool triggers a send), the send status `sent`/`date` is neither writable nor readable and stays put on
`version:restore`. Subscribers (`tl_newsletter_recipients`) are read only directly (writing: exit 3; exception: `record:update tl_member --force` lets Contao adjust that member's subscriptions), a channel that has subscribers cannot
be deleted (exit 3). The deny list and the comment subscribers are blocked (reading and writing: exit 3). Agents read, edit,
approve and delete comments (`tl_comments`) as in the backend; if saving would notify subscribers (approval, reply) it ends with
exit 4 `conflict` and the number of mails unless `--force` is given (also with `--dry-run`, which sends no mail). Background jobs
(`tl_job`, Contao 5.7 only) are read only, without `jobData`.

Write commands need a mapping operator → backend user in the Contao installation (`config/config.yaml`):

```yaml
parameters:
    agent_bridge.operators:
        claude: redaktion-agent
```

## MCP over HTTPS (experimental)

**Experimental:** MCP access is verified with Claude Code and Codex; acceptance with the claude.ai connector is still pending. Interface and parameters may still change.

The same commands as the CLI, as MCP tools over HTTPS (`https://example.com/_agent-bridge/mcp`) for clients without SSH
access. **Off by default:** without the switch the route is not registered (404). Every call starts the console command as a
child process (`--operator` comes from the key, never from the client); write path, permission checks and output are those of the CLI.

**Switch it on** in the Contao installation's `config/config.yaml`, then run `cache:clear` (the switch and every `agent_bridge.mcp.*`
take effect only after that):

```yaml
parameters:
    agent_bridge.operators:
        claude: redaktion-agent            # the backend user must be an administrator
    agent_bridge.mcp.enabled: true
    agent_bridge.mcp.php_binary: /usr/bin/php8.3
    agent_bridge.mcp.allowed_hosts: [example.com]
    agent_bridge.mcp.allowed_origins: []
```

| Parameter | Default | Meaning |
|---|---|---|
| `agent_bridge.mcp.enabled` | `false` | Register the route |
| `agent_bridge.mcp.php_binary` | empty | Absolute path to the CLI PHP; **required** as soon as the web PHP is not `cli` (PHP-FPM), otherwise 500 |
| `agent_bridge.mcp.allowed_hosts` | `[]` | Allowed Host headers; empty = no restriction, set it in production |
| `agent_bridge.mcp.allowed_origins` | `[]` | Allowed `Origin` headers; requests without `Origin` (Claude Code, Codex) are always allowed, others → 403 |
| `agent_bridge.mcp.timeout_binary`, `…flock_binary` | `/usr/bin/timeout`, `/usr/bin/flock` | Time limit and write lock run in the child; if the programs are missing the endpoint answers 500 and the log names the parameter |
| `agent_bridge.mcp.require_https` | `true` | `false` only for local instances without HTTPS (DDEV) |
| `agent_bridge.mcp.allow_force`, `…allow_publish` | `false` | Offer `--force` and `--publish` at all (see security limits) |
| `agent_bridge.mcp.rate_limit_failures`, `…rate_limit_calls` | `20`, `120` | Requests per IP in 15 minutes before authentication (a valid key resets it); calls per key and minute |
| `agent_bridge.mcp.oauth.enabled` | `false` | OAuth sign-in in addition to the fixed keys (only together with `agent_bridge.mcp.enabled`, see below) |
| `agent_bridge.mcp.oauth.issuer` | empty | **Required with OAuth:** public address of the installation, `https://<host>[:port]` without path and without trailing slash; otherwise `cache:clear` aborts |
| `agent_bridge.mcp.oauth.client_hosts` | `[claude.ai]` | Hosts clients may load their description (CIMD) from (exact match) |
| `agent_bridge.mcp.oauth.grant_days` | `90` | Lifetime of a grant in days, 1 to 1826 (otherwise `cache:clear` aborts) |

Contao detects HTTPS through `Request::isSecure()`: behind a reverse proxy set `TRUSTED_PROXIES` in the file `.env`, otherwise
every request counts as HTTP (403) and the rate limit counts the proxy's address. The child inherits no environment variables of
the web server (only `PATH`, `HOME`, `APP_ENV=prod`, `LANG`); it reads the file `.env` itself. If the server supplies the database
connection only through variables of the PHP pool, the child cannot boot.
List only the address of the proxy that PHP sees as its peer (never `REMOTE_ADDR` or whole networks): otherwise a made-up `X-Forwarded-For` of the client counts. If the web server already sets `REMOTE_ADDR` to the client address (Apache `mod_remoteip`) and Apache terminates TLS itself, nothing needs to be set.

**Keys** (only for operators whose backend user is an administrator; a disabled or demoted user disables the key at once; only
the SHA-256 is stored):

```bash
vendor/bin/contao-console agent:mcp:token create --operator=claude --expires=2027-01-31   # plaintext in the field "token", exactly once
vendor/bin/contao-console agent:mcp:token list                                            # id, operator, user, prefix, status, expires, last_used
vendor/bin/contao-console agent:mcp:token revoke 3                                        # effective at once, no cache:clear
```

Without `--expires` the key is valid for 90 days, at most about five years (1826 days). Rotation: create a new key, switch the
client, revoke the old one.

**Claude Code:**

```bash
export ACLI_MCP_KEY=abm_…    # from agent:mcp:token create
claude mcp add --transport http contao https://example.com/_agent-bridge/mcp --header "Authorization: Bearer ${ACLI_MCP_KEY}"
```

The reference `${ACLI_MCP_KEY}` is expanded at startup, so the key is not stored in `~/.claude.json`. Own CA (e.g. mkcert in
DDEV): set `NODE_EXTRA_CA_CERTS=/path/to/rootCA.pem`.

**Codex** (`~/.codex/config.toml`):

```toml
[mcp_servers.contao]
url = "https://example.com/_agent-bridge/mcp"
bearer_token_env_var = "ACLI_MCP_KEY"
```

Own CA: `CODEX_CA_CERTIFICATE=/path/to/rootCA.pem`. Both clients are verified with read and write calls (for Codex only its MCP
client without a model run).

**OAuth (sign-in without a fixed key):** For the claude.ai connector (browser, phone, Cowork) and for Claude Code without a key in
its configuration. **Off by default.** An administrator approves access once in the Contao backend; the client receives short-lived
tokens and renews them itself. Enable it in `config/config.yaml`, then run `contao:migrate` (two new tables
`tl_agent_bridge_oauth`, `tl_agent_bridge_oauth_token`) and `cache:clear`:

```yaml
parameters:
    agent_bridge.mcp.enabled: true
    agent_bridge.mcp.oauth.enabled: true
    agent_bridge.mcp.oauth.issuer: 'https://example.com'   # public address, no path
    agent_bridge.mcp.oauth.grant_days: 90                  # optional, 1 to 1826
```

The MCP address in the client must be `<issuer>/_agent-bridge/mcp` (otherwise `invalid_target`). The server provides: the metadata
`/.well-known/oauth-protected-resource` (also with the path `/_agent-bridge/mcp`) and `/.well-known/oauth-authorization-server`, the
approval page under the backend path (`/contao/agent-bridge/oauth/authorize`, depending on `contao.backend.route_prefix`) and the token
endpoint `/_agent-bridge/oauth/token`. Without sign-in the MCP endpoint answers 401 with `WWW-Authenticate`, which is how the client
starts the sign-in.

**Sign-in = Contao backend login** (with two-factor if enabled). Only an administrator who is mapped to an operator from
`agent_bridge.operators` can approve; it is not offered during "Switch user". The approval page names client, return address and user and lets
you pick the operator. Clients are accepted only through their description (CIMD) from `client_hosts`; there is no open registration.
A grant is as powerful as a fixed administrator key and is re-checked on every request (user, administrator right, mapping, expiry,
revocation).

**Claude Code with OAuth:** without `--header`; a fixed `Authorization` header switches OAuth off in Claude Code.

```bash
claude mcp add --transport http contao https://example.com/_agent-bridge/mcp
# in Claude Code: /mcp, choose "contao" and sign in (or: claude mcp login contao); the browser opens the approval page
```

Own CA (e.g. mkcert in DDEV): set `NODE_EXTRA_CA_CERTS` here too. **claude.ai:** create the connector with the MCP address and set
`agent_bridge.mcp.allowed_origins: ['https://claude.ai']`, otherwise the endpoint answers 403 before sign-in if claude.ai sends an
`Origin`. Whether it does is not yet verified (Claude Code sends none); the acceptance test with claude.ai is still open and needs a
publicly reachable instance. `allowed_hosts` must contain the host as well.

**Management:** `agent:mcp:oauth list` shows per grant `grant_id`, client, operator, user, status, expiry and last use;
`agent:mcp:oauth revoke <grant_id>` takes effect at once on access and refresh tokens (no `cache:clear`). The fixed keys (`abm_`) stay
valid in parallel. Lifetimes: code 5 minutes, access token 1 hour, refresh token 30 days (rolling, renewed on each refresh), grant
`grant_days` (then sign in again). The log (`tl_log`) shows `via=oauth grant=<grant_id>`, never a token. Limits (approval phishing,
rate limiting, reuse): [docs/grenzen.md](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/grenzen.md) (German).

**Tools** (names with underscore instead of colon, arguments like the command, payload (JSON object, only for write tools with stdin) in the field `values`): `skill`, `describe`,
`inventory`, `record_get`, `record_list`, `record_create`, `record_update`, `record_visibility`, `record_move`, `record_delete`,
`undo`, `version_list`, `version_restore`, `file_list`, `file_get`, `file_meta`, `file_usages`, `file_mkdir`, `file_move`,
`file_delete`, `event_search`, `page_anchors`, `log_list`, `template_list`, `template_get`, `template_restore`; with the
extensions also `booking_list` (`inspiredminds/contao-event-registration`) and `nc_show` and `nc_check`
(`terminal42/notification_center`). **Not a tool:** `agent:mcp:token`, `file:upload`, `template:put`, `template:create`
(raw bytes over stdin; CLI only).

**Security limits:** POST and DELETE only, HTTPS only, body at most 1 MB (413), one call per request (no batches), no cookies and
no session, response `Cache-Control: no-store`, no CORS headers. Rate limit (429 with `Retry-After`). Arguments only from a fixed
allow-list with patterns, `additionalProperties: false`; values starting with `-` are rejected before the process starts. Writes
run one after another per installation (up to 30 s wait, then `busy`), read tools up to two at a time; time limit 120 s, output at
most 8 MB. `--force` and `--publish` appear in the schema only if `allow_force`/`allow_publish` are set; otherwise they are
rejected. The log (`tl_log`) records label, tool, exit and duration per call, never values. More (German): [docs/grenzen.md](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/grenzen.md).

## Making the bridge discoverable for other agents

After `cache:clear`, `cache:warmup`, `fos:httpcache:clear`, `contao:automator`, `about` and after writing SQL
(`dbal:run-sql`, `doctrine:query:sql` on `tl_…` tables) the bridge, if the hint is switched on, prints **one line on stderr** that points to `agent:*` and
`agent:skill` (exit 0 only, never with `-q`, not inside Composer scripts; stdout and exit code stay the same).
The hint is **off by default**; switch it on in `config/config.yaml`: `parameters: { agent_bridge.console_hint: true }`. It takes
effect after the next container rebuild (run `cache:clear` twice). **Cron and wrappers:** with the hint on, calls with `>/dev/null`
still get the line on stderr (cron mail possible), so append `-q` or leave the hint off.

`vendor/bin/contao-console agent:skill --snippet` prints the paragraph for the agent's instruction file (add it to
`~/.claude/CLAUDE.md` or `~/.codex/AGENTS.md` for agents running on the server, otherwise to the agent's project file; the bridge
never writes these files). Limits: [docs/grenzen.md](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/grenzen.md) (German).

## Documentation

- [Limits](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/grenzen.md) (German): documented limits and behaviour in detail.
- [Coverage](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/abdeckung.tsv): matrix of the tested tables and fields.
- [Inventory](https://github.com/mandrael/contao-agent-bridge/tree/main/docs/inventar): Contao 5.3 and 5.7 as JSON per table, callback risks (`callback-risiken.tsv`),
  comparison `diff-5.3-5.7.txt`.
- [SKILL.en.md](SKILL.en.md): guide for agents (also via `agent:skill --lang=en`).
- [CHANGELOG.md](CHANGELOG.md): changes per version.

## License and contributing

LGPL-3.0-or-later (like Contao), see [LICENSE](LICENSE). Please report bugs and requests as an issue in the repository:
https://github.com/mandrael/contao-agent-bridge/issues. Pull requests are welcome; please open an issue first and back changes
with tests. Security vulnerabilities: see [SECURITY.md](SECURITY.md).
