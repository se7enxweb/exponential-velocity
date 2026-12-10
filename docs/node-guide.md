# Server-side rendering a React prefix with the node module

This guide puts a React server-side-rendering (SSR) service in front of one URL
prefix of a site that Velocity already serves, here `/react/` of
`example.com`, an Exponential installation with a `react` siteaccess. Pages
under `/react/` are drawn by Node.js; everything else, and every `/react/`
page Node cannot or will not draw, is served by the site's PHP exactly as
before. The reference for every setting is [node.md](node.md).

## 1. The service

Any HTTP/1.1 server works. What the module expects of it:

- it listens on loopback (`127.0.0.1:7390`) or a Unix socket, never on a
  public address;
- it answers `GET /_ssr/health` with 200 once it can draw pages;
- its own browser assets (bundle, styles) are served under `<prefix>_ssr/`
  (`/react/_ssr/...`), which the module always sends to it, whatever the
  extension;
- a page it does not draw yet is answered with the header `X-Exp-SSR: pass`
  (or `X-Accel-Redirect`, if it was written for nginx); the server then serves
  that URL itself. A 5xx does the same, so a crash never reaches a visitor.

A systemd unit, as the site's own user, for an Exponential React theme's
service (the environment names are that service's own):

```ini
# /etc/systemd/system/example-ssr.service
[Unit]
Description=SSR service for example.com /react/
After=network.target

[Service]
User=example
Group=example
WorkingDirectory=/var/www/example.com/extension/<react-theme>/ssr/dist
Environment=NODE_ENV=production
Environment=EXP_SSR_LISTEN=127.0.0.1:7390
Environment=EXP_SSR_SITE_URL=https://example.com
Environment=EXP_SSR_SITEACCESS=react
Environment=EXP_SSR_PATH_PREFIX=/react
ExecStart=/usr/bin/node server.js
Restart=always
RestartSec=2
NoNewPrivileges=true
ProtectSystem=strict
ReadWritePaths=/var/www/example.com/var

[Install]
WantedBy=multi-user.target
```

```sh
systemctl daemon-reload && systemctl enable --now example-ssr
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:7390/_ssr/health   # 200
```

On a Plesk node, `vcc node enable example.com --prefix=/react/
--entry=<path>/server.js --siteaccess=react` writes such a unit
(`vcc-node@example.com`) and a health check; there Plesk's nginx routes the
prefix. Follow the rest of this guide when Velocity itself should route it.

## 2. The module

```sh
qbixctl mod:enable node
```

This installs `mods-available/node.conf` (unless one is there) and links it.

## 3. The host

In the site's file, beside its `root`:

```json
{ "Q": { "webserver": { "hosts": { "example.com": {
    "root": "/var/www/example.com",
    "node": {
        "upstream": "127.0.0.1:7390",
        "prefix": "/react/",
        "timeout": 5,
        "forwardCookies": true
    }
} } } } }
```

`forwardCookies` is off by default: the service then sees no session and
draws every page as for an anonymous visitor. An Exponential React theme
draws signed-in state, the basket and account forms from the visitor's own
session, so it needs the cookie. Turn it on only for a service you run
yourself on loopback. `forwardAuthorization` stays off unless the service
itself checks HTTP authentication.

Check the configuration and apply it:

```sh
qbixctl -t
qbixctl graceful
```

## 4. Checking each path

```sh
H='Host: example.com'; U=http://127.0.0.1:8080

# Drawn by the service (its own headers come through):
curl -s -D - -o /dev/null -H "$H" $U/react/ | head -20

# The server's own page of the same URL:
curl -s -D - -o /dev/null -H "$H" -H 'X-Exp-SSR: off' $U/react/ | head -20

# Static files under the prefix are served from disk, never by the service:
curl -s -o /dev/null -w '%{http_code}\n' -H "$H" $U/react/favicon.ico

# The service stopped: every /react/ page still answers, from PHP, at once.
systemctl stop example-ssr
curl -s -o /dev/null -w '%{http_code} %{time_total}\n' -H "$H" $U/react/
systemctl start example-ssr
```

POST and every other method under `/react/` always go to PHP (forms post to
the kernel), as do requests carrying a body, HTTP/2 requests and paths with
dot segments.

## 5. Operating it

- A page that should not be drawn by Node yet: answer it with
  `X-Exp-SSR: pass` in the service. No server change is needed.
- A slow service costs a visitor at most `timeout` seconds before the PHP
  page is served; keep `timeout` well below the client's patience and above
  the service's slowest real page.
- Restarting or deploying the service needs no server restart: while it is
  down, its pages are served by PHP.
- To stop routing to the service, remove the host's `node` block (or
  `qbixctl mod:disable node` for every host) and restart.
