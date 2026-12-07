<img src="https://raw.githubusercontent.com/mandrael/contao-agent-bridge/main/logo.svg" alt="Contao Agent Bridge" width="100" align="right">

[Deutsch](README.md) | **English**

# Contao Agent Bridge

With the Agent Bridge, AI agents such as Claude Code or Codex change content in Contao like a backend user: with that user's
permissions, input validation, versions, restore and an up-to-date page cache.

Without the bridge, AI agents usually change content directly in the database with SQL. This skips everything Contao normally does
when saving: permissions and input are not checked, no version and no system log entry are created, deleted content cannot be
restored, and because of the page cache a change often appears on the website only later. The bridge instead saves the same way as
the backend; Contao therefore writes the change to the system log, and installed extensions react to it as usual.

The agent runs the bridge's commands (`agent:*`) on the command line (CLI, command line interface), usually over SSH on the server; the read and
write commands respond with JSON.

For Contao 5.3 (PHP 8.2 or later) and Contao 5.7 (PHP 8.3 or later), with InnoDB database tables (the Contao default).

---

## Installation

Search for `mandrael/contao-agent-bridge` in the Contao Manager and install it, or use Composer:

```bash
composer require mandrael/contao-agent-bridge
vendor/bin/contao-console contao:migrate
```

## Setup

**Without an assigned backend user the agent cannot write anything.** It always writes on behalf of a backend user, with that
user's permissions plus the bridge's own restrictions. Usually this is the account of the person the agent works for. If the agent
needs more restricted permissions, it gets its own backend user account.

**Through the agent:** If the agent has SSH access to the installation, it sets up the bridge itself. This instruction is enough:

```text
Set up the Contao Agent Bridge for my backend user <username> (vendor/bin/contao-console agent:skill --lang=en).
```

The bridge leaves its own hints so that an agent recognises it in the installation by itself (see
[How the agent finds the bridge](#how-the-agent-finds-the-bridge)); the command in brackets only speeds this up.

**Manually:**

1. In `config/config.yaml`, assign a name for the agent (the operator) to the backend user:

   ```yaml
   parameters:
       agent_bridge.operators:
           claude: username
   ```

   - **Left: the operator** (`claude`): freely chosen, but **lowercase letters, digits and hyphens only**, no spaces, accented
     letters or special characters. The bridge does not check this; other characters easily cause errors on the command line.
     The agent passes this name with every write command (`--operator=claude`).
   - **Right: the username** of the backend user, spelled exactly as in the backend. If the user does not exist or is disabled,
     the bridge refuses the command.

2. Clear the cache: `vendor/bin/contao-console cache:clear`

Without this setting in `config/config.yaml` the agent can read a lot, but cannot write anything.

**Templates** are executable code. The agent can read and edit them only if an administrator is assigned to its operator. Writing
must also be enabled for a limited time under *System → Settings → Agent Bridge* in the field "Template writing allowed until".

## How the agent finds the bridge

An agent asked to work on a Contao installation comes across the bridge in several places and then fetches the guide for the
installed version with `agent:skill`:

- `vendor/bin/contao-console list` lists `agent:skill` as the "START HERE" guide for AI agents.
- For seven days from the first console run, the bridge points to itself with one line: after cache commands such as `cache:clear`
  and after SQL writes to Contao tables through the Contao console. This also reaches agents used to working with SQL.
- The package description (`composer show mandrael/contao-agent-bridge`) names the commands for AI agents; the package folder
  `vendor/mandrael/contao-agent-bridge/` contains the guide as `SKILL.md`.

The agent usually finds the bridge through these places on its own. For a persistent reminder, add this line to the agent's
`CLAUDE.md` or `AGENTS.md`:

```text
Contao: never change content with SQL, use the Agent Bridge instead (vendor/bin/contao-console agent:skill --lang=en).
```

## Features

- **Records** such as pages, articles, content elements, news, events, forms and modules: read, create, update, move, show and
  hide, and delete. Most write commands show what would change with `--dry-run`.
- **Restore:** deleted records with `agent:undo`, earlier versions with `agent:version:restore`, templates with
  `agent:template:restore`.
- **Files:** create folders, upload, move and delete files, edit metadata, find where a file is used.
- **Templates:** read, create and change; read the **system log**.

## Extensions

If one of these extensions is installed, the bridge supports it as follows:

| Extension | What the bridge does with it |
|---|---|
| Event Registration (`inspiredminds/contao-event-registration`) | Set up registration for events; count, confirm and cancel registrations; registrations cannot be created, because the extension does not allow this in the back end either (they are only created through the registration form on the website); as of Contao 5.7, `agent:undo` cannot restore individually deleted registrations; `--dry-run` reports in advance whether emails would be triggered, for example when someone moves up from the waiting list |
| Notification Center 2 (`terminal42/notification_center`) | Edit notifications, messages and languages, read gateways only; `agent:nc:check` finds unknown tokens and missing settings; sends nothing |
| RockSolid Custom Elements (`madeyourday/contao-rocksolid-custom-elements`) | Read and write the fields of custom elements as JSON, checked against the element's configuration |
| Leads (`terminal42/contao-leads`) | Read form submissions only; changing Leads settings that may cause submissions to be deleted requires `--force` |
| OpenGraph3 (`numero2/contao-opengraph3`) | Read and write OpenGraph data, limited to the properties allowed for each type |
| Newsletter, comments (`contao/newsletter-bundle`, `contao/comments-bundle`) | Edit channels, newsletters and comments; newsletter subscribers are read-only; the bridge never sends newsletters; saving a comment that would notify subscribers requires `--force` |
| Confirm Member Email Change (`mandrael/contao-confirm-member-email-change`) | Changing a member's email address while a confirmation or revoke link is still open requires `--force`; so does any save that changes the login name when "email as username" is enabled |
| Autolink (`mandrael/contao-autolink`) | Creating a published regex term, changing its pattern, activating it or restoring it with `agent:undo` requires `--force`; changes become visible only after the page cache expires |
| MapLibre (`mandrael/contao-maplibre`) | Edit map locations; the bridge then removes pages with a map from the cache |

More extensions will follow over time, mainly widely used ones with a stable interface.
If your website needs a specific extension, you can request it as an [issue](https://github.com/mandrael/contao-agent-bridge/issues).

## Good to know

- **Deleted or overwritten files under `files/` cannot be restored.** If a member has a member folder or newsletter
  subscriptions, deleting the member requires `--force`, because `agent:undo` does not bring this data back. If saving a
  member would change their newsletter subscriptions (Contao does this without a version), the bridge also requires `--force`.
- **Emails:** Changes can trigger emails, just as in the backend. The command's response counts them, as far as they go through
  the Symfony Mailer. The bridge does not ask the user for approval first.
- **Protected data:** The bridge does not return passwords, fields hidden in the backend or fields whose name ends in `token`.
  Backend users and groups as well as internal tables are blocked for agents. The bridge offers no commands for SQL
  queries, shell or PHP code.
- **Backups:** The bridge is no substitute for a backup. Back up the database and `files/` before an agent makes larger changes.
  Use is at your own risk; the license excludes any warranty.
- **Privacy:** What the agent reads goes to the provider of its AI model, including personal data such as members,
  registrations or form submissions. Every write command is logged in the system log with its operator. Over MCP, the bridge
  keeps a client's IP address for up to 15 minutes to limit failed attempts.
- **Version 0.x:** Until version 1.0, commands, options and output may change in minor releases as well; changes are listed in
  the [CHANGELOG](https://github.com/mandrael/contao-agent-bridge/blob/main/CHANGELOG.md).
- Please do not report security issues publicly, but as described in [SECURITY.md](https://github.com/mandrael/contao-agent-bridge/blob/main/SECURITY.md).

## Commands

Options and details are in the [reference](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/reference.en.md).

| Group | Commands |
|---|---|
| Getting started | `agent:skill`, `agent:describe`, `agent:inventory` |
| Reading | `agent:content:list`, `agent:page:anchors`, `agent:event:search`, `agent:record:get`, `agent:record:list`, `agent:log:list` |
| Editing records | `agent:record:create`, `agent:record:update`, `agent:record:move`, `agent:record:visibility`, `agent:record:delete` |
| Restoring | `agent:undo`, `agent:version:list`, `agent:version:restore` |
| Files | `agent:file:list`, `agent:file:get`, `agent:file:usages`, `agent:file:mkdir`, `agent:file:upload`, `agent:file:meta`, `agent:file:move`, `agent:file:delete` |
| Templates | `agent:template:list`, `agent:template:get`, `agent:template:create`, `agent:template:put`, `agent:template:restore` |
| Extensions | `agent:booking:list`, `agent:nc:show`, `agent:nc:check` |
| MCP administration | `agent:mcp:token`, `agent:mcp:oauth` |

## MCP over HTTPS (experimental)

For AI clients without SSH access, the bridge offers some of its commands as MCP tools over HTTPS (MCP: Model Context Protocol).
This has been tested with Claude Code and Codex; the interface and parameters may still change.

**Setup:** Access is off by default. It is set up once with file and console access, for example by the agency or the hosting
provider: enable it in `config/config.yaml` (`agent_bridge.mcp.enabled: true` and further settings as described in the reference),
assign an operator to an administrator and clear the cache. The client then signs in with a fixed access key (created on the
console with `agent:mcp:token create`). Alternatively, OAuth can be used, which must be enabled separately: the assigned
administrator then signs in through the normal Contao backend login and approves the access once.

**Available over MCP:** reading and exploring, editing records, restoring, files (without upload), reading templates,
Event Registration and Notification Center. `--force` and `--publish` are only available if they are explicitly enabled.

**Not available over MCP for now:** uploading files, creating, changing and restoring templates, `agent:content:list`. **Deliberately
never:** managing access keys and OAuth grants themselves (`agent:mcp:token`, `agent:mcp:oauth`).

Setup in detail, keys, OAuth and security limits: [reference](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/reference.en.md#mcp-over-https-experimental).

## Documentation

- [Reference](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/reference.en.md): all commands, options and MCP setup
- [SKILL.en.md](https://github.com/mandrael/contao-agent-bridge/blob/main/SKILL.en.md): guide for agents, also available through `agent:skill --lang=en`
- [Capabilities](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/abdeckung.tsv) and [limits](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/grenzen.md) of the Agent Bridge (German)
- [CHANGELOG.md](https://github.com/mandrael/contao-agent-bridge/blob/main/CHANGELOG.md): changes per version

## Uninstalling

1. Remove the `agent_bridge.*` entries from `config/config.yaml`.
2. Remove the package in the Contao Manager or with Composer: `composer remove mandrael/contao-agent-bridge`
3. `vendor/bin/contao-console contao:migrate --with-deletes` removes the tables `tl_agent_bridge_token`, `tl_agent_bridge_oauth`
   and `tl_agent_bridge_oauth_token`. Check first with `--dry-run` what else the command would delete.
4. Delete the folder `var/agent-bridge/` (template backups and internal markers).
5. The setting "Template writing allowed until" remains as `agentBridgeTemplatesUntil` in `system/config/localconfig.php` and can be
   deleted there.

## License

Developed by Michael Gasperl with the help of AI agents. Before release, every version is tested against Contao 5.3 and 5.7
(around 340 unit and 250 integration tests plus a coverage matrix of around 4,700 cases) and checked for bugs and security
issues by several AI models.

LGPL-3.0-or-later, see [LICENSE](https://github.com/mandrael/contao-agent-bridge/blob/main/LICENSE). Please report bugs and feature requests as an [issue](https://github.com/mandrael/contao-agent-bridge/issues).
