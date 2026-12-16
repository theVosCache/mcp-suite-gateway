# mcp-gateway

One local MCP entry for every client (Claude Code, Codex), with many upstream MCP servers behind it: stdio servers
started per session, HTTP servers with a fixed token or OAuth, whose tokens the gateway keeps fresh. Part of the
mcp-suite workspace (`theVosCache/mcp-suite-workspace`): the design is in its `docs/plan/mcp_gateway.md`, the build
plan in `docs/build_plan/mcp_gateway/`.

Status: being built (phase 0 of the build plan).

## Develop

```bash
composer install
php mcp-gateway setup
./vendor/bin/pest
composer check   # Pint, Larastan (level 8), Rector
```

PHP 8.3 to 8.5; `composer.json` pins the platform to 8.3.0, so the lock file only holds packages that run on 8.3.
In a checkout the home is `storage/mcp-gateway`; the PHAR uses `~/.mcp-gateway`. `MCP_GATEWAY_HOME` overrides both.

## Build

```bash
php mcp-gateway build   # builds/mcp-gateway, version 0.0.1-dev+<date>.<n>
```
