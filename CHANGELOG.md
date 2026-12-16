# Changelog

All notable changes to mcp-gateway. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/);
versions follow [semantic versioning](https://semver.org/).

## [Unreleased]

### Added
- The Laravel Zero app on the shared packages: the home folder (`~/.mcp-gateway`, `MCP_GATEWAY_HOME`), `setup` with
  the time zone, `build` with the build number, `self-update`.
- The service (`serve`, `stop`, `service:install`, `service:uninstall`) on the shared service package: the socket
  `<home>/run/gateway.sock`, API version 1, client kinds `cli`, `tui`, `web`, `worker` and `session`.
- `config.yaml` (servers and profiles), read and written only by the service; hand edits are picked up, a broken
  one keeps the last good config and shows in `status`. Secret values are refused: only `secret:<name>`.
- Service API: `status`, `server.list|add|update|remove`, `profile.list|add|update|remove`, event `config.changed`.
- CLI: `status`, `server:add|update|remove|list`, `profile:add|update|remove|list`; a client starts the service when
  it does not run.
- `setup` installs the launchd agent on macOS; `serve` and `stop` run before setup.
- `<home>/log/gateway.log`.
- Sessions (phase 2): `mcp-gateway mcp [--allow=…]` is the one MCP entry; the service starts a worker process per
  session (the session's socket as fd 3). The worker answers `initialize`, lists the gateway tools
  (`gateway_profiles`, `gateway_use`, `gateway_status`, `gateway_call`, always loaded) and the picked profile's tools
  as `<server>__<tool>`, and routes calls to stdio upstreams it starts on their first call, one per session.
- The tool cache `<home>/cache/tools/<server>.json`, kept as the upstream's JSON text, so empty objects stay `{}`
  (Claude Code drops a whole tool list when a schema's `properties` turns into `[]`).
- Service API: `session.open`, `session.list`, `session.close`, `worker.session`, `config.get`, `cache.tools`,
  `cache.store`, `refresh.failed`, `tools.refresh`, `call.log`, `log.tail`; events `session.*`, `upstream.*`,
  `tools.changed`, `call`. The call log `<home>/log/calls.jsonl` holds no arguments or results.
- CLI: `session:list`, `session:close`, `log:tail`, `tools <server> [--refresh]`.
- The upstream extension (phase 3) on top of laravel/mcp: `GatewayProtocol` keeps notifications and answers server
  requests; the worker reads upstreams between calls. An upstream's `tools/list_changed` refreshes the cache and
  reaches every session using it; `notifications/message` goes to the gateway log (and to a session that set a log
  level); progress of a running call reaches the session; elicitation, sampling and roots requests are forwarded to
  the session's client when it declared the capability, and refused clearly otherwise.
- A restarted upstream (crash, timeout) is noticed: the call that died says so, the next result starts with a note
  that the server lost its state, and the service sends `upstream.restarted`. A timeout ends only that call.
