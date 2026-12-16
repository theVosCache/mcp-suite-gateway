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
