---
name: contao-agent-bridge
description: Read and write Contao 5.3/5.7 through the agent:* console commands (content, pages, news, events, forms, modules, members, files) – like the backend, with versions, undo and cache invalidation. Use when an agent has to explore or change content of a Contao installation.
---

# Operating Contao through agent:*

German version (source): [SKILL.md](SKILL.md). Command overview: [reference](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/reference.en.md). This guide of the installed version is
printed by `vendor/bin/contao-console agent:skill [--lang=de|en]` (header line with bundle and Contao version). `agent:skill --snippet` prints a paragraph with project path, PHP binary and operator labels for the human to add to the agent's `CLAUDE.md`/`AGENTS.md`.

## Ground rules

- **Bridge missing or command missing: do not work around it, report it.** If `vendor/bin/contao-console list agent` shows no
  `agent:*` commands or there is no command for the task, do not use SQL, a PHP script, `curl` against the backend or changes to
  files (`cp`, `mv`, `rm`, writing into `files/`). That bypasses permissions, versions, log and cache. Report what is missing and
  let the human decide.
- Call: `vendor/bin/contao-console agent:<command> …` in the Contao directory (locally often `ddev exec contao-console …`).
  All options: [reference](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/reference.en.md) or `agent:<command> --help`.
- The response is always **one JSON line**: `{"status":"ok",…}` or `{"status":"error","code":"…","error":"…","fields":{…}}`.
- Values only as a **JSON object on stdin**, never as an argument: `echo '{"text":"<p>New</p>"}' | … record:update tl_content 42 --operator=claude`.
- Write commands need `--operator=<label>`; the installation maps the label to a backend user whose permissions apply.
  Never write SQL: no version, no log entry, no cache invalidation, no callbacks.
- Set up only when the user asks: if `agent:skill --snippet` names no operator, add `agent_bridge.operators: { <label>: <username> }`
  under `parameters` in `config/config.yaml` (label only lowercase letters, digits, hyphens; username exactly as in the backend, as
  given by the user), leave existing entries and parameters unchanged, then run `cache:clear`.
- Read first, then write: `record:get` returns a `fingerprint`; pass `--if-match=<fingerprint>` when writing.
- Unsure? `--dry-run` validates through the real save path and saves nothing. Before every `record:delete` on tables with child tables (event → registrations, article → elements) run `--dry-run` first: `cascade` shows what would be deleted with it.
- Never write to the same installation in parallel (deadlocks, exit 4). Work serially, retry once on exit 4.
- Always read `warnings` in a write response (status ok, saved as in the back end) and report them to the human:
  `contao_messages` are error messages the back end would show after saving (e.g. "Geocoding fehlgeschlagen");
  `emptied_fields` names sent, non-empty fields that are empty afterwards (the widget discarded the value, e.g. an unknown
  icon key). Correct the value or ask; do not report the task as done. A dry run does not show messages from `onsubmit_callback`s
  (e.g. geocoding), because they do not run there.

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
| 4 | `conflict` | fingerprint outdated, uniqueness violated, deadlock; for files: target exists, file in use; notification in use; `undo`, `version:restore` or saving would discard stored values for good | read again, then write again; for files, notifications and undo see there |
| 1 | `internal`, `callback_response`, `restore_failed` | error in Contao or a callback | report the message, do not retry blindly |
| 2 | `dry_run_network` | the dry run would have sent a network request (e.g. geocoding) | run without `--dry-run` if the task covers it |
| 1 | `inconsistent` | file operation: disk and `tl_files` differ after writing; deleting a member: files of the member folder lost, database rolled back; `fields` names the state found | do not retry; verify with `file:get` and `file:list`, report the state |

On exit 2, 3 and 4 nothing has been saved (for files: nothing written).

## Workflows

**Explore.** `describe --types --operator=…` (allowed types) → `describe tl_content --type=text --operator=…`
(fields, JSON format, mandatory, options) → `record:list tl_content --where=pid=12 --where=ptable=tl_article` →
`record:get tl_content 42`. `content:list --page=<alias>` shows a page as articles with elements. `inventory` returns the
installation's building blocks (elements, modules, hooks, DCA) as JSON; read only.

**Change text.** `record:get tl_content 42` → adjust the value → `record:update tl_content 42 --if-match=<fingerprint>
--operator=…` with only the changed fields. The response names `changed` and the new `version`.
Row fields (`rowWizard`, Contao 5.7): always send the whole list, every row with every column from `describe` (`null` for
empty, as `record:get` returns them); dates and times as text in the format given there (no timestamp). Other shapes, missing
or unknown columns, too many or too few rows → exit 2. Fields with file or page columns: exit 3.

**New element.** Get a template: `record:get tl_content <similar> --palette --operator=…` returns exactly the payload
`record:create` accepts. Adjust it, then `record:create tl_content --after=<id> --operator=…` (or `--into=<article>`,
`--before=<id>`; news content with `--ptable=tl_news`). Set selector fields (e.g. `addImage`) in the same payload,
otherwise `not_in_palette`. For a **copy** read the lists: `not_in_payload` names stored fields and columns outside the payload
(inactive subpalette, no field permission, column without field definition) with a value, `not_in_payload_empty` those holding
an empty text, `not_in_payload_count` the total; the copy gets the default there, not the original's value. `do_not_copy` names fields that
"Duplicate" in the backend resets (e.g. `published`, `alias`); the copy takes them over, so set them deliberately
(`"published":false`, `"alias":""`). `locked_fields` names palette fields no agent can write (multi-column input such as
MultiColumnWizard, widget without class); they are missing from the payload and the copy gets the default. Only a human in the
backend carries the original's value over.

**Move, show/hide.** `record:move <table> <id> --before=<id>`; `record:visibility <table> <id> --hide`.

**Undo.** Deleting returns `undo_id` → `undo <undo_id>` restores with the original ID. Older states:
`version:list <table> <id>` → `version:restore <table> <id> <version> --dry-run` → without `--dry-run`. What gets lost:
- `undo`: columns of the undo entry that no longer exist (extension removed) are discarded by Contao, which then deletes the undo
  entry. The bridge refuses beforehand: exit 4, `fields` names `table.column`, the entry stays.
- `version:restore`: `dropped_fields` (columns of the version that no longer exist; they stay in the version), `reset_fields`
  (current values that would be set to empty: columns added later, and unique fields whose version value another record now
  holds; the restore does not save the current state as a version), `skipped_fields` (left as they are: not versioned,
  passwords, 2FA data, fields ending in `token`, columns without a field definition, or a unique field that is already empty). If `reset_fields` is not empty: exit 4, nothing changed.
- Saving (Contao 5.7, tables with virtual fields): stored JSON keys without a field definition would be lost: exit 4.
- In all three cases use `--force` only if the human explicitly accepts the loss; the response then names `dropped_fields` or
  `reset_fields`. Here `--force` only means "accept this loss"; on `record:update`/`create`/`visibility` of members it also
  accepts newsletter changes, pending e-mail changes and a changed login name, on `tl_autolink` regular expressions (see "Own
  bundles"). On `undo` and `version:restore` it never replaces `--publish`.

**After installing or updating an extension** read `describe` again; do not reuse payloads from earlier runs (fields may have
moved, been replaced, removed or become mandatory). `record:update` checks only the fields sent: a new mandatory field only shows
up when it is sent. So check records with `record:get --palette` and fill empty mandatory fields (`describe`: `mandatory`).

**Find events.** `event:search --place=Vienna --from=2026-10-01 --to=2026-12-31 [--published] [--with-content]`
resolves recurrences (`occurrences`, `more_occurrences: true`: more were cut off); all-day events as dates, otherwise
ISO 8601 with time zone. At most `--limit` events (1-500, default 100).

**Link.** `page:anchors <page>` returns the ready link `{{link_url::<id>}}#<anchor>` for every article and every element
with a CSS ID and reports duplicate IDs.

**Verify.** `log:list --operator=<label> --limit=20` shows what this operator wrote (tokens, e-mail and IP addresses
redacted). Check the website: fetch the page; Contao invalidates the cache of affected pages itself.

**Files.** Paths always `files/…` (relative to the project, no `..`, no symlink); files can also be addressed by UUID. Reading
without `--operator` runs without a user context; with an operator the backend user's `files` module and filemounts apply.
- *Find:* `file:list files/folder [--deep] [--name=] [--ext=] [--type=file|folder]`, `file:get <path|uuid>` (UUID, dimensions,
  metadata per language, public, URL, `fingerprint`), `file:usages <path|uuid>` (where it is used: `direct`, `indirect` through
  folders, free-text matches separately as `hints`; `truncated: true`: match limit reached, list incomplete).
- *Folders:* `file:mkdir files/a/b [--public] --operator=…` (nested; below a public folder it is public).
- *Upload:* raw bytes on stdin, target folder and name separate: `file:upload files/folder photo.jpg --operator=… < photo.jpg`;
  `--dry-run` first. The target must not exist (otherwise exit 4); `--overwrite` replaces the file (the UUID stays, the old
  content is gone, users are removed from the cache). Active content (`html`, `js`, `exe`, `php*` …) is always blocked (exit 2).
  If `proper-filenames` would change the name, exit 2 answers with the suggestion in `fields.name`: upload again with it.
  `warnings` (e.g. compression for non-images) are not errors; read `size_before`, `size_after`, `sha256`, `compressed`.
- *Use:* `record:create`/`record:update` take a UUID or path in file fields (`singleSRC`, `multiSRC` …):
  `{"type":"image","singleSRC":"files/folder/photo.jpg","size":["","",""]}`; an unknown file gives exit 2 with the field name.
- *Metadata:* `echo '{"meta":{"de":{"alt":"…","title":"…"}}}' | file:meta files/folder/photo.jpg --operator=…`; other languages
  are kept, `null` removes a language; `--if-match=<fingerprint>` as with records.
- *Move and rename:* `file:move <from> <to> --operator=…` (the UUID stays, users follow). Exit 2 "not in sync" (mainly Contao
  5.7): let the human run `contao:filesync <path>`; do not change files yourself.
- *Deleting is final, there is no undo.* `file:usages` first, then `file:delete <path|uuid> --dry-run`, then delete. Exit 4: the
  file is in use (the response counts per table): adjust the users or ask the human; `--force` only on their explicit
  instruction. Folders with content need `--recursive` (right f4); otherwise exit 2 or 3. References in free text (`hints`
  in `file:usages`, e.g. `{{file::…}}` in a text) do not block deletion: if there are hints, ask the human.
- Never run file write commands in parallel; after every write check with `file:get`/`file:list` and `log:list --operator=…`.

**Registrations (booking, only with `inspiredminds/contao-event-registration`).** `booking:list <event-id>` shows booked,
waiting, free and `pending_advancement` (who moves up from the waiting list). Creating or exporting registrations is not
possible (they arise through the frontend form).
- *Mail counter.* Every write result reports `mails_triggered` (sum of `mails_queued` and `mails_sent`). Before any cancellation or
  confirmation run `--dry-run` first: for `tl_event_registration` the dry run is complete (including the waiting-list advance),
  rolls back and discards every mail. If `mails_triggered` is above 0, a real participant would get a mail; clear that with the
  human first. The counter only sees mail through the Symfony Mailer; if the installation uses another delivery system (custom
  gateway, Notification Center Pro), 0 proves nothing: ask the human.
- *Set up registration on an event:* all `reg_*` in **one** payload to `record:update tl_calendar_events <id>` (or
  `record:create`): `{"reg_enable":true,"reg_form":<form-id>,"reg_max":10,"reg_enableWaitingList":true,
  "reg_waitingListAdvancementNotification":<notification-id>}`. The fields sit behind `reg_enable` (and the advancement
  notification behind `reg_enableWaitingList`): without the switch in the same payload exit 2 `not_in_palette`. `reg_form` is
  mandatory (without a form no registration is possible). Create the notifications for confirmation, cancellation and advancement beforehand
  in `tl_nc_*` (`describe`); their recipient tokens are `##reg_<form field>##` (e.g. `##reg_email##`). Then read `booking:list`.
- *Confirm:* `record:update tl_event_registration <id> --dry-run` with `{"confirmed":true}`; with `mails_triggered` 0 repeat
  without `--dry-run`. The back end sends no confirmation mail; a waiting registration may still move up.
- *Cancel:* `{"cancelled":true}`; `--dry-run` first. `mails_triggered` 1 means a waiting registration moves up right away and gets
  the advancement mail (if `reg_waitingListAdvancementNotification` is set). The back end never sends a cancellation mail.
  Only `confirmed`, `cancelled`, `amount` are writable; `waiting` and `form_data` return exit 2 `not_in_palette`.
- *After changing `reg_*` (raising `reg_max`, `reg_requireConfirm`, `reg_enableWaitingList`) and after deleting a registration
  read `booking:list`:* `pending_advancement` above 0 means these registrations move up right away on the next save of a
  registration of the event, otherwise with the hourly cron job (published events that have not ended only, never in the past);
  they get a mail only if `reg_waitingListAdvancementNotification` is `true`. The bridge does not trigger the cron; tell the
  human that the mail follows later.
- *Deleting:* deleting a registration sends no mail, but from Contao 5.7 on it cannot be undone with `agent:undo` (only after
  asking the human); deleting an event deletes **all its registrations with it**, without
  confirmation. Run `record:delete <table> <id> --dry-run` first (reports the rows deleted with it per table under `cascade`, leaves the database unchanged, calls no `ondelete_callback`) and read `booking:list`; if registrations exist, ask the
  human. Undo with `agent:undo <undo_id>` (restores event and registrations).
- *Personal data:* form data only with `--with-data` and only when the task needs it. `record:get` and `record:list` return
  `form_data` without a switch; do not ask for `form_data` there unless the task needs it. The cancellation key `uuid` never
  appears.

### Notification Center (only with `terminal42/notification_center`)
- *Before changing* run `agent:nc:show <id> --operator=<label>`: chain notification → messages → languages with IDs, users
  (forms, modules, events) and the tokens per field context (`email` for recipients and sender, `text`, `html`, `file`).
  Edit with `record:*` on `tl_nc_language` (subject, text, recipients), `tl_nc_message` and `tl_nc_notification`. Saving sends
  no mail but takes effect on the next real delivery.
- *After every text change* run `agent:nc:check <id> --operator=<label>`: `unknown_token` is an error (a typo gives empty text),
  `unverified_token` only means "cannot be checked" (placeholders such as `reg_*`). Further findings (`code`): `message_unpublished`,
  `message_outside_period`, `no_active_message`, `message_without_language`, `message_without_fallback`, `gateway_missing`,
  `language_without_recipients`, `type_mismatch`, `unknown_type` (no extension provides the type), `dangling_reference`.
- *Fallback language:* `fallback: true` takes the fallback from the previous fallback language without a version; the response
  names it under `side_effects`. Tell the human.
- *Delete only after `agent:nc:show <id>`:* that tells who uses the notification. One in use ends with exit 4 (counts per
  table, also with `--dry-run`); `--force` only after asking the human (the references dangle, `nc:check` reports them), undo
  with `agent:undo <undo_id>`. Gateways (`tl_nc_gateway`) are read only (exit 3). There is no send and no preview: only
  `nc:check` checks texts and tokens; a test with a real mail is for the human.

### RockSolid Custom Elements (types `rsce_*`)
Workflow for elements and modules of type `rsce_*` (content, modules, form fields):
1. *Explore:* `describe tl_content --type=rsce_<name> --operator=…` (modules: `tl_module`). The palette shows the standard fields
   (headline, CSS ID, template, protection, visibility); the field `rsce_data` carries the schema of the RSCE configuration: per
   field the field type (`input`), `json` (format), `mandatory`, `default`, `options`, `dependsOn`; lists with `fields` (subfields,
   also lists in lists), `maxItems` and `minItems` (a hint only, not enforced); file fields take a path below `files/`, a UUID or
   `{uuid, path}`. `example` is a sample object in the format of `record:get`. A type without a configuration file or for another
   table → exit 2. `rsce_data` with `"writable":false, "reason":"unsupported_widget"`: the type contains a field agents cannot
   write (MultiColumnWizard, widget without class); `rsce_data` and new elements of that type only in the backend, other fields (visibility, CSS ID) stay writable.
2. *Read:* `record:get` shows `rsce_data` as an object with every field of the configuration (`null` without a value), lists
   as arrays, files as `{"uuid":…,"path":…}`, multiple values and image size as arrays, checkboxes as `true`/`false`. Texts appear
   as Contao stores them (`"` as `&#34;`, insert tags in URL fields with `|urlattr`); sending them back unchanged is safe.
3. *Send only the changed fields:* `{"rsce_data":{"buttonLabel":"New"}}`. The bridge merges them with the stored data; all other
   fields stay byte-identical. Files as path, UUID or the object that was read; new ones only from your own file mount (otherwise exit 3).
4. *Lists as a whole:* a list replaces the stored one completely. First `record:get`, then send the whole list with the change;
   every entry needs **all** fields (otherwise exit 2 with a path like `boxes[1].image`), unknown keys → exit 2, more entries than
   `maxItems` → exit 2 (also for existing lists: shorten them yourself).
5. *`--dry-run` first:* the response lists in `dropped` every path that had a value and would not be saved (field behind an unmet
   `dependsOn`, key the configuration no longer knows). If something unexpected is there: do not save.
6. *Create and copy:* `record:create` with `type` and `rsce_data` (missing fields get the configuration's default);
   copy: `record:get --palette` → `record:create`.
- *Blocked (exit 2):* `rsce_data` as text, `rsce_field_*` directly, type changes to, from or between `rsce_*`, types without a
  configuration file. Without the field permission `rsce_data` exit 3. Subfields ending in `token` read as `"[redacted]"`; sending
  them in `rsce_data` → exit 3 (`secret`), so leave them out: the stored value stays. A list with a token subfield where a stored
  entry holds a token is writable only unchanged (send it back without the token keys); any change → exit 3
  (`rsce_data.<list>`: `secret`), edit it in the backend. If all its tokens are empty, they stay empty. Do not work around it with SQL.

### Templates (`templates/`)
- *Admin operators only* (exit 3 otherwise): templates are executable code (`.html5` is PHP, Twig runs without a sandbox). Only
  `.html5` and `.html.twig` (exact, lower case) below `templates/` count; paths with `..`, a symlink, outside, other extensions,
  `templates/bundles/`, `be_*` and anything below `backend/` → exit 2.
- *Reading:* `template:list` shows per file path, type, `sha256`, size, `overridesCore`, `writable` (true exactly when `put` accepts
  it) and `writeSwitch` (`enabled`, `until`, `source`, `note`: why it is off). `template:get <path>` returns the content, `core` the overridden core
  template (`--with-core` with content, for comparing).
- *Writing only with the switch:* an admin sets “Templates writable until” in the back end under system settings → “Agent Bridge”
  (at most 7 days). If `writeSwitch.enabled` is false, exit 3: ask the human, do not work around it (no SQL, no shell, no
  `file:*`). A value in `config.yaml` does not count.
- *Changing:* `template:get` → new content raw on stdin → first `template:put <path> --dry-run --operator=…` (diff and syntax
  check), then `template:put <path> --expect-sha256=<sha256 from get> --operator=…`. Syntax error → exit 2, file unchanged; changed
  in the meantime → exit 4 (read again). The response names `backup` (the backup ID).
- *Creating:* `template:create <path> --from=<core-template> --operator=…` (without stdin a copy of the core template, otherwise the
  supplied content), only in existing folders: `.html5` as `templates/<from>.html5` or `templates/<from>_<name>.html5` (also in a
  theme's template folder), Twig as `templates/<from>.html.twig` or `templates/<from>/<name>.html.twig`. Existing file → exit 2
  (use `put`). Twig before Contao 5.7 only without active APCu (otherwise exit 2); ask the human then.
- *Way back:* `template:restore <backup> --operator=…` restores byte for byte or removes a created file; if someone changed the
  file since → exit 4. The switch must be open for this too.
- The syntax check is not a security filter. After each write the bridge clears the Twig and page cache (takes a few seconds);
  exit 1 `inconsistent` means: file written, cache not reliably cleared, backup ID in `fields`.
- *Code fields* (`tl_layout.head`/`script`, HTML element, HTML module) only on explicit request: they deliver JavaScript to every
  visitor.

### Members and Member Directory (`tl_member`, `tl_member_location`)
- *Personal data:* members are real people. Only read and write what the task needs; do not copy values into other files,
  prompts or reports.
- *Publish only on explicit request* (only with `mandrael/contao-member-directory`): changing `dirPublish`, `disable`, `start`,
  `stop`, `groups`, `dirAccessSetup` or `login` of `tl_member`, `record:visibility --show`, a new location without `published`
  (visible by default) or with `published: true`, moving a location to another member, `agent:undo` of a member that is not fully
  retracted (published, account active, login or access) or of published locations, `version:restore` with a publishing difference
  → exit 2 with `fields.<field>: "needs --publish"`. Use `--publish` only if the human explicitly asked for
  publishing or granting access; run `--dry-run --publish` first. Retracting (`dirPublish: false`, `disable: true`, `--hide`) needs no
  option. Send switches only as `true`/`false` (or `1`/`0`), `groups` only as a list of IDs; other spellings → exit 2.
- *Applications* (`dirApplication`) are decided in the back end only: creating, changing or deleting locations of an application,
  `undo` and a version with a different application status → exit 3.
- *Module permissions:* `tl_member` needs the back end module “Members” (`member`), locations need `member_directory`; `agent:undo`
  of a member needs `member` as well.
- *Newsletter:* when a member is saved, Contao changes subscriptions by SQL, without version and without undo (an e-mail change
  rewrites or deletes subscriptions, the account status switches them, the field `newsletter` creates new ones). If saving would
  change subscriptions → exit 4 `conflict` with counts, nothing saved. Ask the human; `--force` (on `update`, `visibility`, `create`) only on
  their request, the response then names `newsletter_changes`. On create Contao adds no subscription, even with `newsletter` set.
- *Deleting:* first `record:delete tl_member <id> --dry-run`. If the member has a folder below `files/member-directory/<id>/` or
  newsletter subscriptions, exit 4 with `files`, `bytes`, `folder`, `newsletter_recipients`: `agent:undo` does **not** bring this
  data back. Delete only with `--force` and an explicit request. Exit 1 `inconsistent` with `files_before`/`files_after`: files are
  lost, the database was rolled back; do not retry, report the state.
- *Network:* an address change of a published member queries a geocoding service (Nominatim) on save; the dry run reports
  `geocoding: "likely"` and sends nothing. Every response counts external requests under `http_requests` (host → count). A dry run
  that would have to send a request ends with exit 2 `dry_run_network` (also when a callback catches the blocked request;
  `http_blocked` names the host): then run it without `--dry-run` if the task covers it.
- *E-mail change* (only with `mandrael/contao-confirm-member-email-change`): if the member has an open confirmation link or a valid
  revoke link to the previous address, an e-mail change ends with exit 4 (`fields`: `confirmation_links` or `revoke_anchor`): the
  link would later write the address back. Ask the human; `--force` only on their request.
- *Login name* (same bundle, setting "e-mail as username"): the bundle sets `username` to the e-mail address on every save, also on
  a partial update without the e-mail. If it changes, exit 4 (`fields.username: "changed"`), nothing saved; the dry run reports
  `side_effects.username_may_change: true` beforehand. The member then logs in with the e-mail address: `--force` only on an
  explicit request, the response then names `side_effects.username_changed: true`, when creating also without `--force` (the new name appears only as a field name in
  `changed`, not in `values`). `version:restore` reports a restored login name the same way.

### Own bundles (`mandrael/contao-autolink`, `contao-maplibre`, `contao-event-tags`)
- *autolink regex:* a term (`tl_autolink`) with `regex` runs as a regular expression over the text of every page; a broken or slow
  pattern removes text on all pages. If a write results in `regex: true` and `regex` or `tag` changes, or `agent:undo` restores
  such a term: a pattern that does not compile or already fails on an empty text → exit 2 on the field `tag`; otherwise exit 3
  without `--force`. Use `--force` only if a human checked the pattern. New
  terms only as a child of an existing one (`--into=<id>`); the back end refuses the root as well.
- *Page cache:* after changes to autolink terms, pages show the old state until the cache expires (the bundle sets no cache tags;
  the bridge cannot determine the pages). Tell the human to clear the page cache. After changes to map locations
  (`tl_maplibre_location`) the bridge removes all pages with a map from the cache (after saving, only if something changed).
- *Maps:* a location without coordinates is geocoded on save; if that fails it is saved without coordinates and
  `warnings.contao_messages` says so (only the real run, not `--dry-run`): add coordinates (`latitude`, `longitude`) or ask the human. After changing `maplibre_inline`
  (inline markers) save the element a second time (e.g. the same partial update); only then does the bundle geocode the new text.
  Icon keys only from `describe`; an unknown one becomes empty (`warnings.emptied_fields`).
- *Deleting:* tags (`tl_event_tags`) and locations remain on events, module filters and maps as orphaned IDs (back end alike);
  `agent:undo` heals that. Check first where they are used (fields `event_tags` on events, `filter_event_tags` on modules,
  `maplibre_locations` on maps, via `record:get`).
- *Checking with `curl`:* with `mandrael/contao-form-csrf-fix`, pages with a form are never `fresh` (private).

### OpenGraph (`og_properties`, only with `numero2/contao-opengraph3`)
- `og_properties` on `tl_page`, `tl_news`, `tl_calendar_events`, `tl_faq` is a list of `{property, value}`, as `record:get` returns
  it. Always write back the whole list; order and repetitions (e.g. two `og_article_author`) are kept.
- `agent:describe` lists the allowed `property` per `og_type` under `properties` (key `''` = no type); `tl_news` only knows
  `article`, `tl_calendar_events` only `website`. Unknown property, wrong shape or a value that is not text → exit 2, nothing saved.
  Date properties also take a timestamp (Contao 5.7 returns them that way).
- *Changing og_type:* send `og_properties` in the same payload (without the rows the new type does not offer). Otherwise exit 4
  `outside_og_type`, because the backend drops those rows on its next save.
- An empty list or `null` clears the field. Exit 1 mentioning "specialchars()" (Contao 5.3): a bug of the extension with date
  properties; the record's backend form fails as well. With `og_properties` in the payload the bridge saves; tell a human.

### Form submissions (`tl_lead`, `tl_lead_data`, only with `terminal42/contao-leads`)
- Read only (personal data): every write command on `tl_lead`, `tl_lead_data`, `tl_lead_export` ends with exit 3. Export and
  deletion of submissions only in the backend. If the form field is gone (deleted, type changed), values stay redacted to be
  safe.
- `record:list tl_lead_data --where=pid=<lead>` shows `name` (field name), `value`/`label` per field; `field_id` is the form field, `main_id` the field in the main form. `tl_lead` shows `created` (time) and `language`. Values of password
  fields and of fields ending in `token` appear as `[redacted]`; `value`/`label` cannot be used as filters (exit 3). Other free text is
  plain: do not pass on anything the task does not require.
- *Form settings:* `leadEnabled`, `leadMain`, `leadPeriod`, `leadPurgeUploads` on `tl_form` control the daily deletion of
  submissions (and files). Changing them, creating or copying a form with a retention period and `agent:undo` of such a form →
  exit 4 `lead_purge`; `--force` only on a human's explicit instruction.
- Files uploaded with a submission count in `file:usages`; `file:delete` ends with exit 4 without `--force`. Deleting a form keeps
  its submissions.

### Newsletters, comments, background jobs (`tl_newsletter*`, `tl_comments*`, `tl_job`)
- *Newsletters:* channels (`tl_newsletter_channel`) and newsletters (`tl_newsletter`, parent = channel) are created, edited and deleted
  like other tables, with the operator's permissions (module `newsletter`, channel, field permissions). **Sending never works**: no
  command and no tool triggers a send, that stays in the backend; never promise to "send" a newsletter. `sent` and `date` are not
  writable (exit 2 `not_in_palette`), not readable, and stay put on `version:restore` (`skipped_fields`).
- *Subscribers* (`tl_newsletter_recipients`): read only (`email`, `active`), every write command exit 3. A channel with subscribers
  cannot be deleted (exit 3, also with `--dry-run`); only the human changes, imports or deletes subscribers, in the backend. The deny
  list (`tl_newsletter_deny_list`) is neither readable nor writable (exit 3). Deleting a channel leaves its deny list orphaned.
- *Comments* (`tl_comments`): read, edit, approve/block (`record:visibility`), delete with undo. `ip`, time, source and the
  notification flags are hidden, creating is not possible (comments come from the frontend). Approving and replying **notifies the
  subscribers of the page** (`tl_comments_notify`, not readable): `record:update`/`visibility` ends with exit 4 `conflict` unless
  `--force` is given, `fields.mails` names the number (also with `--dry-run`, which sends no mail). `--force` only on a human's
  explicit instruction; the mails then go into the queue (`mails_triggered` and `mails_queued` in the response).
- *Editors:* without module `newsletter` or `comments` exit 3; the user also needs the channel or the archive of the source and the
  fields among the allowed fields (Contao 5: fields not listed are excluded).
- *Background jobs* (`tl_job`, Contao 5.7 only): read only (`type`, `status`, `createdAt`), `jobData` stays hidden. Contao 5.3 has no
  such table (exit 2 `not_found`).

### Maintenance (Contao console commands, not the bridge)
- Contao itself maintains search index and caches, not this bridge: `contao:crawl` (rebuilds the search index, default subscribers
  `search-index` and `broken-link-checker`), `contao:automator <task>` (e.g. `purgeSearchTables`, `purgePageCache`,
  `purgeInternalCache`, `generateSitemap`), `cache:clear` and `cache:warmup`, `contao:cron`, `contao:filesync`, `contao:symlinks`,
  `contao:resize-images`, `contao:maintenance-mode`. Present in Contao 5.3 and 5.7 (`contao-console list`). They change the running
  installation outside permissions, versions and undo: only on explicit instruction; `purgeUndoTable`, `purgeVersionTable` and
  `purgeSystemLog` delete undo and log data for good. After `purgeSearchTables` the search index only fills again with
  `contao:crawl`.
- Not reachable through the bridge: the search index (`tl_search`, `tl_search_index`, not DC_Table, exit 2 `invalid_input`).
  Favorites (`tl_favorites`): readable; only the operator's own favorites are writable, others exit 3, creating only on 5.7 (the operator's favorite).

## MCP tools

If the bridge is connected as an MCP server (HTTPS, setup in the [reference](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/reference.en.md#mcp-over-https-experimental)), every tool corresponds to an
`agent:*` command (`record_get` = `record:get`, payload in the field `values`, the server sets `--operator` from the key). Response,
exit codes and error codes are those of the CLI (table above); exit 1 shows up only as a generic internal error, details are in the
backend log. Not available as a tool: `file:upload`, `template:put`, `template:create` (CLI only). `--force` and `--publish` exist
only if the operator has enabled them; otherwise do not try, ask a human.

- `busy` (exit 4): another write is running on the installation; **retry later**, not in parallel.
- "Status unknown" (time limit): the operation may have been executed. **Do not repeat it blindly**; first check the current state
  with `record_get` (or `file_get`).
- 429 (too many requests): wait for `Retry-After`.
- OAuth (sign-in in the backend instead of a fixed key) is a setup matter; do not set it up yourself. 401 with `WWW-Authenticate`: sign-in
  expired or revoked, **have a human sign in again**, do not retry. 403 `insufficient_scope`: the token lacks the scope `mcp`, sign in again.
  `agent:mcp:oauth` is not available as a tool.

## Limits

Blocked: `tl_user`, `tl_user_group` (read and write); not readable through the read commands: `tl_undo`, `tl_version`,
`tl_opt_in`, `tl_opt_in_related`, `tl_preview_link`, `tl_newsletter_deny_list`, `tl_comments_notify`; passwords, 2FA data and columns without an input field never appear in output.
Fields whose name ends in `token` (any case, also in form data and RSCE) are credentials: never readable (`[redacted]` or left
out, not as a filter either, not in `file:usages`), never writable (exit 3, `fields`: `secret`); `describe` shows them with
`"writable":false, "reason":"secret"` and no default. Fields with multi-column input (MultiColumnWizard, `multiColumnEditor`,
`eval.columnFields`) or a widget without class: readable (stored text), writing → exit 3 (`unsupported_widget`), also `create` and
`--dry-run`; change them in the backend only. `undo` restores both raw, like the backend; `version:restore` only the multi-column fields, it leaves token fields, passwords and 2FA data alone (`skipped_fields`). If the database
reports a duplicate value, the error names neither the value nor the index.
`record:*` for DC_Table tables only (files only through `file:*`, no settings `tl_settings`). Files: only below `files/`, no
copying, no source editing, no synchronization (the human runs `contao:filesync`). Members with login need a password and are
therefore created without login. All documented limits (German): https://github.com/mandrael/contao-agent-bridge/blob/main/docs/grenzen.md
