# Changelog

All notable changes to mcp-gateway. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/);
versions follow [semantic versioning](https://semver.org/).

## [Unreleased]

## [0.8.0] - 2026-12-30

### Added
- Servers can be in a group, such as `dev` and `production`: `server:add --group=dev`, `server:group <server> <group>`, or
  `g` in the Servers tab. The Overview, Servers and Profiles tabs show the servers per group, `server:list` has a column for
  it, and `gateway_profiles` and `gateway_status` tell the AI. A group is only a label: it allows or blocks nothing.
- The overview checks the status of the servers while it is on screen, as the Servers tab did. On both tabs a server
  that was connected is checked again after five minutes.
- The Servers tab shows a server's tool filter.

### Changed
- On the overview "Needs you" is beside the service instead of under it, from 80 columns on. The servers keep their place
  while they are checked; problems come first only when the servers with their groups do not fit.
- A list in the TUI that is longer than its pane moves along with the chosen entry.

### Fixed
- The form that changes a server (`e` in the Servers tab) keeps what it does not show, such as the client ID and scopes of a
  login, `env` and `timeout`. It dropped them, and it changed arguments that hold a quote or are empty.

### Updating
- Older versions refuse a `config.yaml` with groups. Before going back to one, take the `group` lines out.

## [0.7.0] - 2026-12-30

### Added
- Ready for Homebrew: in a cask `self-update` changes nothing and names the `brew upgrade` command, and `service:install`
  saves paths that stay the same after an upgrade. The cask itself is not available yet.
- The service stops itself within a few seconds when its own file is removed or replaced, with its sessions and their
  servers. The next command, client or launchd starts the installed version.
- The tests run on PHP 8.6 too.

### Changed
- `serve:stop` waits until the service is gone, 30 seconds at most, and fails when it still runs. Before, it always said
  "Stopped" after 5 seconds. It succeeds when nothing runs. With launchd it says that launchd starts the service again.
- The common package is 0.6.0 and the service package 0.5.1.
- The license is MIT, see `LICENSE`. It was `proprietary`.

### Fixed
- The processes of an open session end cleanly when the file of `mcp-gateway` is removed or replaced meanwhile.

### Updating
- Where `service:install` or `setup` was used with Homebrew's PHP: run `mcp-gateway service:install` again after the update.
- Put your own build in place with `mv`, not with `cp` over the running one.

## [0.6.1] - 2026-12-29

### Changed
- Versions are plain `X.Y.Z`, without a build number: `mcp-gateway --version` shows `mcp-gateway 0.6.1` instead of
  `mcp-gateway 0.6.0+2026.12.28.3`. A local build is the next patch as `X.Y.Z-dev`. `self-update` from an older version
  works as before.
- The common package is 0.5.0. A release no longer commits a build number to master.

## [0.6.0] - 2026-12-28

### Changed
- `mcp-gateway serve` and `mcp-gateway stop` are now `serve:start` and `serve:stop`, as in the other tools. The old
  names still work, but are no longer in the list of commands. A launchd agent of an older version runs `serve`; `setup` or
  `service:install` writes the new name.
- `self-update` goes through the `gh` CLI when it is installed and logged in, so it no longer runs into GitHub's limit for
  requests without a login. Without `gh` it works as before, and then says until when that limit lasts. The update to this
  version still runs the old updater.
- The common package is 0.4.0, the service package 0.4.1 and the TUI package 0.5.0. The home, the socket and the service
  API stay the same.

### Fixed
- The service keeps running when the terminal of the TUI or command that started it closes, or at Ctrl+C there. Before,
  that ended every open session. It works from the first start of the service by this version.

### Updating
- As with every update, `self-update` stops the running service, which ends the open sessions; the next command, client or
  launchd starts the new version. Close an open `mcp-gateway tui` first: it ends with an error once the update is done.

## [0.5.0] - 2026-12-28

### Added
- A stdio server gets the name of the session with each call, in `_meta` as `mcp-gateway/session-name`, so it can show the
  user which session it is. HTTP servers do not get it.

### Fixed
- A stdio or HTTP server on the newest protocol (2026-07-28) gets the progress token of a call again, so its progress
  reaches the session.
- Closing a session, or stopping the service, also works at once while a call runs. It waited until the call was done.
- TUI: after the service restarted, an open screen went on showing the old sessions.
- TUI: control characters in the name of a tool or client, or in a message of a server, no longer reach the terminal.
- TUI: a long session name no longer runs out of its pane on the Sessions tab, and accents no longer shift a border.
- `session:list` shows a name with `<tags>` as it is, also with `--json`.
- A session in a folder whose name is not valid UTF-8 can be opened.

## [0.4.1] - 2026-12-28

### Changed
- TUI: the Overview tab shows only sessions that made a call (or were opened) in the last 15 minutes, nine at most, and
  counts the others. The Sessions tab still has all of them.

### Fixed
- TUI: at some widths of the screen the "Servers" block on the Overview had empty lines and left servers out.

## [0.4.0] - 2026-12-26

### Added
- Sessions have a name, so several of the same client can be told apart. The AI gives it with `gateway_use`
  (`session_name`) and can change it with the new tool `gateway_name`. Without a name a session shows its project folder
  and id. The TUI and `session:list` show it; it is never written to disk.
- `session.list` tells per session which call runs now, how many calls and errors there were, and the last 20 calls.

### Changed
- TUI: the Overview tab shows a card for each session instead of "Recent calls": its name, client, profile, folder,
  whether a call runs now and how long, and its last calls. The calls of all sessions are on the Logs tab.
- TUI: the Sessions tab shows the sessions as the same cards, and scrolls. The choice stays on the same session when others
  open or close. "Allowed" shows only when a session is limited with `--allow`.

## [0.3.0] - 2026-12-26

### Added
- TUI: the Overview tab shows every server with its status, between "Needs you" and "Recent calls". Problems come first
  and in colour; the words and colours are those of the Servers tab.

## [0.2.8] - 2026-12-23

### Fixed
- TUI: "Recent calls" on the Overview tab fills its pane; it stopped at 8 calls, also on a tall screen.

## [0.2.7] - 2026-12-22

### Fixed
- A stdio server that changes its tools during a session (such as togglmultitimer after `workspace_start`) changes them
  for that session only. The changed list went to the tool cache all sessions share: a new session saw tools it could
  not use yet, and a refresh of the cache took the tools away from the session that had them. The session goes back to
  the cached list when the server is started again. HTTP servers keep one list for all sessions.

## [0.2.6] - 2026-12-22

### Fixed
- TUI: a server can be renamed in its form; it said there was no server of the new name. Its profiles, cached tools and
  OAuth login follow (`server.update` takes `new_name`). An open session uses the new name after `gateway_use`.

## [0.2.5] - 2026-12-22

### Changed
- TUI: the Profiles list shows how many servers a profile holds instead of their names, which are on the right.

### Fixed
- `profile.list` answers a profile's name as text, also when it is digits only.

## [0.2.4] - 2026-12-22

### Added
- The TUI's Servers tab shows how the last contact with each server went: green connected, yellow needs a login or
  secret, red not connected, grey not known yet; the reason and the time are on the right. Servers nothing is known of
  are checked while the tab is shown, and those that were not there again after a minute (`server.check`, the results as
  `server.status` events). A check is stopped after 30 s. `server.list` answers it as `connection`.

### Changed
- TUI: the columns of the server list line up, also with long names.
- A call to an HTTP server that takes too long says so, instead of that the server could not be reached.
- `tools.refresh` refreshes the OAuth token once after a 401, as a call does.

## [0.2.3] - 2026-12-19

### Added
- The TUI's Servers tab lists a server's cached tools, and `mcp-gateway tools <server>` prints them. `server.list`
  answers them as `tool_names`.

### Changed
- TUI: the Sessions list is narrower and a session's calls show the server with the tool. In Logs, a call takes two
  lines (who, then server, tool, result and time), and the chosen line is shown as indented JSON.

## [0.2.2] - 2026-12-19

### Fixed
- Installed from the PHAR, the launchd agent never started: launchd has no `php` on its PATH. Service package 0.1.3
  starts the PHAR with the full path of the PHP that installed it, and gives the agent the installer's PATH. After a
  PHP upgrade that moves PHP, run `service:uninstall` and `service:install` again.

### Changed
- The token store is the common package's `SecretStore` (common 0.2.0), no longer the gateway's own copy. The files
  (`secrets.json`, `secret.key`) keep the same format, so the secrets and OAuth logins of an earlier version still
  read.
- Service package 0.1.1: the service also stops cleanly on SIGHUP, and a stop signal that comes while it starts no
  longer leaves it running.
- The code is grouped under `app/Gateway` (Config, Server, Mcp, Tui, Lifecycle), and the tests follow it. No change
  in behaviour.

## [0.2.1] - 2026-12-16

### Fixed
- Symfony 7.4.27, which clears 23 security advisories in the Symfony packages.
- Every release repeated the build number: the release workflow now commits the raised `builds/.build-number` back
  to master.

## [0.2.0] - 2026-12-16

### Added
- `mcp-gateway tui` (phase 7): Overview, Sessions, Servers, Profiles, Secrets and Logs tabs on the shared TUI
  package, live from the service's events, every change through the service API. Servers are added and changed in a
  form (the service's error shows under it), removals ask first, logins open the browser, secrets are typed hidden
  and never drawn. `log.tail` also reads the refresh log (`kind: refresh`).
- `mcp-gateway selfupdate`, without the dash, does the same as `self-update` (common 0.1.3).

## [0.1.1] - 2026-12-16

### Added
- `status` warns when the running service is another release than the command (after `self-update`, before the
  service restarted).

## [0.1.0] - 2026-12-16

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
- The token store (phase 4): `<home>/secrets.json`, every value encrypted with libsodium XChaCha20-Poly1305 (the name
  as additional data), with the key in `<home>/secret.key` (0600), made by the first secret and never over secrets
  that need another key. Service API `secret.set`, `secret.forget`, `secret.list` (names, set time, last four
  characters) and `token.get` (workers only); CLI `secret:set` (hidden input or `--stdin`), `secret:forget`,
  `secret:list`. The client kinds have explicit method lists now.
- HTTP upstreams with a bearer token or headers from the store, asked for on every request (a changed secret is used
  at once); 60 s timeout by default; stdio `env:` values may be `secret:<name>`. A refused token or a missing secret
  is said plainly. A request a server sends inside an SSE answer (elicitation, sampling) is forwarded too.
- OAuth (phase 5): `mcp-gateway login <server>` (or `gateway_login` in a session) discovers the authorization
  server, registers a native client the first time (its loopback port kept with the registration), and logs in with
  PKCE; the service takes the callback on `127.0.0.1` for at most five minutes and checks `state` (and `iss`). The
  token set is kept encrypted in the token store. The service refreshes every token 10 minutes before it expires (at
  half its life when that is shorter), on its own timer, one at a time; a rotated refresh token is stored first; a
  401 gets one refresh and one retry; a refused refresh marks the login as needed (`login_needed`, `login.needed`)
  and is not tried again. `logout <server>`; `status`, `server:list` and `gateway_status` show logins that are
  needed. Every refresh is in `<home>/log/refresh.jsonl`, never a token.
- Limits and release (phase 6): `--allow` and `tools: {only|except}` hold for listing and calling, also through
  `gateway_call`; a tool name that would pass Claude Code's 128 characters is shortened with a short hash; the
  release workflow builds and publishes the PHAR; `self-update` stops the running service after the swap, so launchd
  starts the new version.

[Unreleased]: https://github.com/theVosCache/mcp-suite-gateway/compare/0.1.1...HEAD
[0.1.1]: https://github.com/theVosCache/mcp-suite-gateway/compare/0.1.0...0.1.1
[0.1.0]: https://github.com/theVosCache/mcp-suite-gateway/releases/tag/0.1.0
