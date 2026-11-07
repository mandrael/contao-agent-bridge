# Security Policy

## Supported versions

Security fixes are provided for the latest released minor version (currently 0.2.x). Older versions are not patched; please update.

The bundle supports Contao 5.3 and 5.7 (see `composer.json` for the exact constraints).

## Reporting a vulnerability

Please do not open a public issue for security problems.

Report them privately through GitHub Security Advisories of this repository:
https://github.com/mandrael/contao-agent-bridge/security/advisories/new

Include the affected version, the Contao version, steps to reproduce and the expected impact. Do not include credentials or personal data from a real installation. A fix is released first, details are published afterwards.

## Security model in short

- **Operator allow-list, fail-closed.** Commands act as an operator label that is mapped to a backend user in `agent_bridge.operators`. The list is empty by default and an unknown label is refused (`denied`), so without configuration nothing is allowed.
- **No SQL, shell or PHP endpoint.** There is no command that runs free SQL, shell commands or PHP code, and no path or `.env` arguments. Values are passed as JSON on stdin only.
- **Writing goes through Contao.** Changes use the backend save path (`DC_Table` in a rebuilt backend request with the permissions of the mapped user), including versions, backend log, DCA checks and callbacks, not raw SQL.
- **Protected data.** Passwords, fields hidden in the backend and fields whose name ends in `token` are not returned or written; `tl_user`, `tl_user_group`, `tl_undo`, `tl_version`, `tl_opt_in`, `tl_preview_link`, the newsletter deny list and the comment subscribers are blocked for agents. Newsletter subscribers, form submissions and background jobs are read only. No command and no MCP tool sends a newsletter; saving a comment that would mail its subscribers needs `--force`.
- **MCP is off by default and experimental.** The HTTPS endpoint is only registered with `agent_bridge.mcp.enabled: true` (otherwise 404). It requires HTTPS, a key or OAuth grant bound to an administrator user, a fixed allow-list of arguments, rate limiting and a request size limit. OAuth is a separate switch and also off by default.

Known limits are documented in [docs/grenzen.md](docs/grenzen.md).
