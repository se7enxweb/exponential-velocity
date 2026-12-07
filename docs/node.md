# The node module: server-side rendering in front of PHP, with a fallback

A host can have a URL prefix (`/react/`) rendered by a server-side-rendering
service, usually Node.js, while the server keeps serving everything else, and
serves the prefix too whenever the service cannot or will not answer. Nothing
the visitor sees depends on the service being up.

## Switching it on

The module file, Debian style, in the configuration tree (`/etc/qbix`, or the
`/etc/vc` overlay of the vc distribution):

```sh
qbixctl mod:enable node            # or: qbixctl enmod node; exp:velocity mod enable node
```

Enabling it installs the engine's own `mods-available/node.conf` when the tree
does not have one yet (a file already there is kept) and links it into
`mods-enabled/`:

```json
{ "Q": { "webserver": { "node": { "enabled": true, "timeout": 5 } } } }
```

Then the host, in the site's file (`sites-available/<site>.conf`):

```json
{ "Q": { "webserver": { "hosts": { "example.com": {
    "root": "/var/www/example.com",
    "node": { "upstream": "127.0.0.1:7390", "prefix": "/react/", "timeout": 5 }
} } } } }
```

`upstream` is `host:port` or `unix:/path.sock`; `prefix` starts and ends with
`/` and is never `/` itself; `timeout` (seconds) defaults to the module's.
`Q.webserver.node.static` (a regex alternation of extensions) replaces the list
of static file extensions that never go to the service. Restart to apply.

## What goes where

To the service: **GET and HEAD** whose path starts with the prefix and does not
end in a static file extension (the service's own assets under `<prefix>_ssr/`,
such as its browser bundle, always go), unless the request carries `X-Exp-SSR: off`
(a test harness asks for the server's own page of the same URL that way). The
request goes with its own headers (`Cookie`, `Accept-Language` ...),
`X-Forwarded-For`, `X-Forwarded-Proto`, `X-Forwarded-Host` and an
`X-Request-Id` (the request's own, else a new one).

Served by the server itself, exactly as if the module were not configured (the
request is run again through the normal path; the connection is kept alive as
usual), when the service:

- refuses the connection, or does not connect within 2 seconds;
- has not sent its whole answer head within `timeout` seconds;
- answers any 5xx;
- answers `X-Exp-SSR: pass` (it declines the page, a page type it does not
  render yet), or `X-Accel-Redirect` (nginx's way of handing a request back,
  so one service works behind nginx and behind this server alike);
- closes the connection before its answer head.

Any other answer (200, 3xx, 404 ...) is passed to the client as it arrives; the
connection is closed after it. Everything else (other methods, other paths,
static files, HTTP/2 requests) never reaches the service.

## The service

It listens on loopback only and answers `GET /_ssr/health` with 200 when it is
ready. A service run by systemd as the site's own user, with a health check that
restarts it, is what `vcc node` sets up on a Plesk node; there the routing is
done by Plesk's nginx in front of Velocity instead (vcc's doc/design.md,
section 18). This module is the route for an installation served by Velocity
alone.

Test: `tests/unit-node-module.php` (which requests go, which answers decline,
enabling the module) and `tests/node-module.sh` (a real server and a stand-in
service: every fallback, keep-alive after a fallback, the service down).
