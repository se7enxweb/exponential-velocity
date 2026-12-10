# The node module: server-side rendering in front of PHP, with a fallback

A host can have a URL prefix (`/react/`) rendered by a server-side-rendering
service, usually Node.js, while the server keeps serving everything else, and
serves the prefix too whenever the service cannot or will not answer. Nothing
the visitor sees depends on the service being up.

This page is the reference. For a walk-through (a React prefix, its service
under systemd, checking each fallback) see
[Server-side rendering a React prefix with the node module](node-guide.md).

## Switching it on

The module file, Debian style, in the configuration tree (`/etc/qbix`, or the
`/etc/vc` overlay of the vc distribution):

```sh
qbixctl mod:enable node            # or: qbixctl enmod node
qbixctl mod:disable node           # or: qbixctl dismod node (the link only; the file stays)
```

Enabling it installs the engine's own `mods-available/node.conf` when the tree
does not have one yet (a file already there is never replaced, so local edits
survive) and links it into `mods-enabled/`. The file the engine ships
(`packaging/etc/qbix/mods-available/node.conf`, also inside the phar and in the
deb/rpm packages as a `noreplace` config file) carries its own notes in a
`_comment` list and switches the module on:

```json
{ "Q": { "webserver": { "node": { "enabled": true, "timeout": 5 } } } }
```

Nothing goes to a service until a host names one. A configuration change takes
effect on restart (`qbixctl graceful` or the init system's restart).

## Module settings (`Q.webserver.node`)

| Key | Default | Meaning |
|---|---|---|
| `enabled` | `false` | The module is on. Without it no host's `node` block is read. |
| `timeout` | `5` | Seconds the service has to send its whole answer head; a host's own `timeout` wins. |
| `static` | built-in list | A regex alternation of file extensions never sent to the service (`css\|js\|png\|...`). `""` sends every extension. The service's own assets under `<prefix>_ssr/` always go, whatever they end in. |

## Per-host settings (`Q.webserver.hosts.<host>.node`)

In the site's file (`sites-available/<site>.conf`), beside the host's `root`:

```json
{ "Q": { "webserver": { "hosts": { "example.com": {
    "root": "/var/www/example.com",
    "node": {
        "upstream": "127.0.0.1:7390",
        "prefix": "/react/",
        "timeout": 5,
        "forwardCookies": false,
        "forwardAuthorization": false
    }
} } } } }
```

| Key | Required | Meaning |
|---|---|---|
| `upstream` | yes | `host:port`, `tcp://host:port` or `unix:/path.sock`. Keep it on loopback or a socket. |
| `prefix` | yes | The path the service renders. Read with a leading and trailing `/` (`react` is `/react/`); `/` itself is refused: the whole site is not a prefix. |
| `timeout` | no | Seconds for the answer head; else the module's. At least 0.2. |
| `forwardCookies` | no (`false`) | Pass the visitor's `Cookie` header to the service. Needed when the service draws anything per session (signed-in state, a basket, forms with a session token). |
| `forwardAuthorization` | no (`false`) | Pass the `Authorization` header to the service. |

The host name is compared without its port and in lower case.

## What goes to the service

A request goes to the service when all of these hold:

- the module is enabled and the host has a `node` block with `upstream` and `prefix`;
- the method is **GET or HEAD**, with no body (`Content-Length` above 0 or any
  `Transfer-Encoding` keeps it here);
- the path starts with the prefix and has no dot segment (`/./`, `/../`, also
  percent-encoded), no backslash (`\`, `%5c`) and no NUL;
- the path does not end in a static file extension (`static` above), unless
  it lies under `<prefix>_ssr/`;
- the request does not carry `X-Exp-SSR: off` (a test harness asks for the
  server's own page of the same URL that way);
- it arrived over HTTP/1.x (HTTP/2 requests are always served here).

What the service is sent:

- the request line and the request's own headers, **less**: the hop-by-hop
  headers (`Connection`, `Keep-Alive`, `TE`, `Trailer`, `Transfer-Encoding`,
  `Upgrade`, `Proxy-Authorization`, `Proxy-Connection`), every header the
  `Connection` header names, `Cookie` and `Authorization` (unless the host
  forwards them), `X-Real-IP` and `Forwarded`;
- `X-Forwarded-For`: the incoming chain only when the direct peer is a trusted
  proxy (`Q.webserver.proxy.trusted`, loopback by default), then the peer's
  address; from anyone else the chain starts at the peer, so a visitor cannot
  plant an address;
- `X-Forwarded-Proto` (as this server judges it, a trusted proxy's word
  included) and `X-Forwarded-Host` (the `Host`), each exactly once;
- `X-Request-Id`: the request's own when it is a plain token
  (`[A-Za-z0-9._:-]`, 8 to 128 characters), else a new random one;
- `Connection: close`.

The connect is asynchronous: the event loop never waits on the service, so a
service that hangs holds up only the requests sent to it.

## When the server serves the request itself

The request is given back and run again through the normal path (on the same
connection, keep-alive as usual, as if the module were not configured) when
the service:

- refuses the connection, or has not connected within `min(2, timeout)` seconds;
- has not sent its whole answer head within `timeout` seconds;
- answers any **5xx**, or a status line that is not HTTP;
- answers **`X-Exp-SSR: pass`** (it declines the page: a page type it does not
  render yet);
- answers with an **`X-Accel-Redirect`** header (nginx's way of handing a
  request back, so one service works behind nginx and behind this server
  alike);
- closes the connection before its answer head, or sends a head over 64 KB.

An `X-Accel-Redirect` is never followed. Its value is not read; the original
request is served here exactly as it came, by the same rules that would have
served it without the module. A service cannot use it to have the server send
a file or an internal location.

Any other answer (200, 3xx, 404 ...) is passed to the client as it arrives,
streamed (the server reads no faster than the client takes it, holding at
most about 1 MB per connection) and the connection is closed after it.

## Memory and state

The module keeps per-request state only while the service's answer head is
awaited (`Q_WebServer_Node::$pending`), and hands the connection to the relay
(`Q_WebServer_Upstream`) or back to the server when it ends; nothing is kept
per request after that. The relay runs in the server's event loop, never in a
PHP worker, so persistent workers are not involved.

## The service

It should listen on loopback only and answer `GET /_ssr/health` with 200 when
it is ready. On a Plesk node, `vcc node enable <site> --prefix=/react/
--entry=<server.js>` runs it under systemd as the site's own user, with a
health check that restarts it; there the routing is done by Plesk's nginx in
front of Velocity. This module is the route for an installation served by
Velocity alone, or one where the server in front should not route by path.

## Tests

- `php tests/unit-node-module.php`: which requests go, the headers the service
  is sent, which answers decline, enabling and disabling the module.
- `tests/node-module.sh`: a real server with a stand-in service (`php -S`) and
  a service that closes at once: every fallback path, HEAD both ways, static
  files, `X-Exp-SSR: off`, credentials, an `X-Accel-Redirect` naming a file, a
  connect that never completes (other requests answered meanwhile), an 8 MB
  answer to a slow client, keep-alive after a fallback, the service down,
  `qbixctl mod:enable node` and `mod:disable node`.
