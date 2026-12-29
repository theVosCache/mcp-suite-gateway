# mcp-gateway

One local MCP entry for every client (Claude Code, Codex), with many upstream MCP servers behind it: stdio servers
started per session, HTTP servers with a fixed token or OAuth, whose tokens the gateway keeps fresh. Part of the
mcp-suite workspace (`theVosCache/mcp-suite-workspace`): the design is in its `docs/gateway/plan/mcp_gateway.md`, the build
plan in `docs/gateway/build_plan/mcp_gateway/`.

Status: 0.1.1 released (2026-12-16); phases 0 to 7 of the build plan are built (the TUI is not released yet). Not
yet in daily use: no servers are moved behind it yet.

## Use

```bash
mcp-gateway setup                                   # settings, and the launchd agent on macOS
mcp-gateway server:add notes --stdio=/usr/local/bin/notes --arg=mcp
mcp-gateway server:add search --http=https://search.example/mcp --bearer=search
mcp-gateway secret:set search                       # asked hidden
mcp-gateway server:add crm --http=https://crm.example/mcp --oauth
mcp-gateway login crm                               # in the browser; the gateway keeps the tokens fresh
mcp-gateway profile:add work notes search crm
```

Then one entry in the client: `{"command": "mcp-gateway", "args": ["mcp"]}`. A session picks a profile with the
`gateway_use` tool and gets that profile's tools as `<server>__<tool>`. The AI also
gives its session a name, so several sessions next to each other can be told apart. `mcp-gateway tui` shows and manages it all
(sessions, servers, profiles, secrets, logins, logs); `status`, `session:list` and `log:tail` do the same on the
command line. The service starts by itself; `serve:stop` stops it.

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
php mcp-gateway build   # builds/mcp-gateway, the next patch as X.Y.Z-dev (on a clean version tag: X.Y.Z)
```

## License

MIT, see [LICENSE](LICENSE).
