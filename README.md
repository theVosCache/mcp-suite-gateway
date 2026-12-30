# mcp-gateway

One local MCP entry for every client (Claude Code, Codex), with many upstream MCP servers behind it: stdio servers
started per session, HTTP servers with a fixed token or OAuth, whose tokens the gateway keeps fresh. Part of the
mcp-suite workspace (`theVosCache/mcp-suite-workspace`): the design is in its `docs/gateway/plan/mcp_gateway.md`, the build
plan in `docs/gateway/build_plan/mcp_gateway/`.

Status: 0.1.1 released (2026-12-16); phases 0 to 7 of the build plan are built (the TUI is not released yet). Not
yet in daily use: no servers are moved behind it yet.

## Install

Download `mcp-gateway` from the [latest release](https://github.com/theVosCache/mcp-suite-gateway/releases/latest), make
it executable and put it in a folder on your `PATH`, such as `~/.bin`. It needs PHP 8.3 or later. `mcp-gateway self-update`
installs later versions.

**Homebrew:** a cask in the tap `theVosCache/homebrew-tap` is planned, but not available yet. `mcp-gateway` then comes with
Homebrew's PHP, and `brew upgrade` updates it instead of `self-update`.

To move from `~/.bin` to the cask, once it is there:
1. Stop the service: `mcp-gateway service:uninstall` when launchd runs it (`setup` on macOS installs that), then
   `mcp-gateway serve:stop`.
2. Remove the old file: `rm ~/.bin/mcp-gateway`. Your servers, profiles and logins are in `~/.mcp-gateway` and stay.
3. Install the cask.
4. When launchd ran it before: `mcp-gateway service:install`.
5. An AI client whose configuration has the full path of the old file needs `mcp-gateway` there instead.

**Open AI sessions:** stopping or updating the service ends them, with every installation. Let the client connect again (in
Claude Code: `/mcp`, or a new session). The AI then picks its profile again with `gateway_use`.

## Use

```bash
mcp-gateway setup                                   # settings, and the launchd agent on macOS
mcp-gateway server:add notes --stdio=/usr/local/bin/notes --arg=mcp
mcp-gateway server:add search --http=https://search.example/mcp --bearer=search
mcp-gateway secret:set search                       # asked hidden
mcp-gateway server:add crm --http=https://crm.example/mcp --oauth
mcp-gateway login crm                               # in the browser; the gateway keeps the tokens fresh
mcp-gateway profile:add work notes search crm
mcp-gateway server:group crm production             # optional: shown per group in the TUI, and named to the AI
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

PHP 8.3 to 8.6; `composer.json` pins the platform to 8.3.0, so the lock file only holds packages that run on 8.3.
In a checkout the home is `storage/mcp-gateway`; the PHAR uses `~/.mcp-gateway`. `MCP_GATEWAY_HOME` overrides both.

## Build

```bash
php mcp-gateway build   # builds/mcp-gateway, the next patch as X.Y.Z-dev (on a clean version tag: X.Y.Z)
mv builds/mcp-gateway ~/.bin/mcp-gateway
```

Install a build with `mv`, not with `cp` over the file: a running service notices that its file changed and stops, and after
`cp` it cannot read its own code any more while it does.

## License

MIT, see [LICENSE](LICENSE).
