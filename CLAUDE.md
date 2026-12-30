# CLAUDE.md

## What this is
`mcp-gateway` (`thevoscache/mcp-suite-gateway`): one local MCP entry for every client, with upstream MCP servers
behind it. A sub-project of the mcp-suite workspace (`../../`, `theVosCache/mcp-suite-workspace`). Read its design
`../../docs/gateway/plan/mcp_gateway.md` and its build plan `../../docs/gateway/build_plan/mcp_gateway/` (phases, start requirements,
validation points; the service API in `service_api_v1.md`) before working here. The suite's rules are in
`../../docs/code_standards.md` and `../../docs/design_choices.md`.

## Working rules (from the user)
- Commit and push only when asked. Conventional Commit messages.
- Short, plain answers. Say what was verified and what was not.
- No secrets in config files, docs, logs or tool results. Never log tool arguments or results.
- The stdout of `mcp-gateway mcp` (and of a worker's MCP side) is the protocol: nothing else is written there.
- Tests never reach a real upstream: `tests/Support/fake-upstream.php`, `Http::fake()` (stray requests are refused),
  a temporary home per test.

## Commands
- `./vendor/bin/pest` and `composer check` (Pint, Larastan level 8, Rector dry-run) must pass before anything is
  reported as done. CI runs both on PHP 8.3, 8.4, 8.5 and 8.6.
- `./vendor/bin/pint` formats; `./vendor/bin/rector` applies Rector's changes (never in CI).
- `php mcp-gateway build` builds the PHAR (install it with `mv`, never `cp` over a running one): `X.Y.Z` on a clean checkout of a version tag, else the next patch as `X.Y.Z-dev`.

## Layout
Laravel Zero's own folders stay where they are: `app/Commands` (every command), `app/Console`, `app/Providers`. The
gateway's code is under `app/Gateway` (user, 2026-12-18); the tests mirror it (`tests/Unit/Gateway`,
`tests/Feature/Gateway`).
```
app/Gateway/
  Gateway.php   who the tool is (`Tool`), for the packages
  Config/       config.yaml: servers and profiles (used by Server and Mcp)
  Server/       the background service (`serve:start`): API methods (`Methods/`), state, sessions, tool cache (`Cache/`),
                OAuth (`OAuth/`) and its logs (`Logs/`)
  Mcp/          the MCP side: a worker per session (`Session/`) and its upstream clients (`Upstream/`)
  Tui/          `mcp-gateway tui`: screen, data, backend, and the tabs (`Tabs/`)
  Lifecycle/    hooks into the common package: setup and after-update
```

## Conventions
- PHP 8.3 to 8.6: `config.platform.php` is 8.3.0; no 8.4-only language features. `declare(strict_types=1)` in every
  file (a test checks it). Classes are `final` unless they are meant to be extended (user, 2026-12-16).
- `laravel/mcp` is the only MCP library; what it lacks is added on top of it.
- Shared parts come from the packages (`thevoscache/mcp-suite-common`, `-service`, `-tui`), never copied. Their
  providers are listed in `config/app.php` (Laravel Zero does not discover them).
- Tests: every test gets its own home (`$this->home`, `MCP_GATEWAY_HOME`, under `/tmp` so socket paths stay short);
  setup counts as done (`phpunit.xml.dist`), the setup tests turn it off. Every service API method has a test through
  a real socket.
