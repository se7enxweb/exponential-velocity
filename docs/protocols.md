## Protocols and features

What Velocity speaks on its own sockets, what it leaves to a server in front of
it, and how to offer HTTP/2 and HTTP/3 to visitors. Every line below was read
from the source named in the Notes column and checked against a running server
(engine v0.0.4.97, 2026-12-17).

- [Support matrix](#support-matrix)
- [HTTP/2 in Velocity](#http2-in-velocity)
- [HTTP/3 and QUIC](#http3-and-quic)
- [Recommended deployments](#recommended-deployments)
- [Checking it yourself](#checking-it-yourself)

### Support matrix

"Native" means Velocity does it on its own listener. "Through a front" means a
server in front of Velocity (a CDN, a load balancer, nginx, Apache, LiteSpeed)
does it for the visitor and talks HTTP/1.1 to Velocity.

| Feature | Native in Velocity | Through a front | Notes |
|---|---|---|---|
| HTTP/1.1 | Yes | Yes | Keep-alive (`Q.webserver.keepAlive.timeout` 15 s, `.max` 100 requests), pipelining, chunked request bodies. `src/Q/WebServer.php` (`handleRequest`, `parseRequest`) |
| HTTP/1.0 | Yes | Yes | Answered with `Connection: close` unless the client asks otherwise |
| HTTP/2 over TLS (h2, ALPN) | Yes, opt-in | Yes | Own implementation in PHP (`src/Q/WebServer/Http2/`: frames, HPACK, flow control, RFC 9113); no nghttp2 or extension. Offered in ALPN only when `Q.web.http2.enabled` is `true` (off by default; `mod:enable http2`) |
| HTTP/2 cleartext (h2c) | No | Front's choice | Neither the `Upgrade: h2c` path nor prior knowledge is accepted on the plain port; a front speaks HTTP/1.1 to Velocity |
| HTTP/2 server push | No | Front's choice | `SETTINGS_ENABLE_PUSH = 0`; browsers have dropped push |
| HTTP/3 / QUIC | No | Yes | No UDP listener and no QUIC stack in the engine. Offer it at the CDN or a QUIC-capable front: see below |
| TLS 1.2 and 1.3 | Yes | Yes | `STREAM_CRYPTO_METHOD_TLSv1_2_SERVER` \| `TLSv1_3_SERVER`; TLS 1.0/1.1 are not offered |
| SNI (a certificate per name) | Yes | Yes | `SNI_server_certs` from `Q.web.https.domains` and autohost/ACME ([https.md](https.md)) |
| Certificates: own files, Let's Encrypt, self-signed fallback, live renewal | Yes | Front's choice | [https.md](https.md) |
| TLS session resumption | No | Yes | PHP's stream server gives each connection its own SSL context, so every handshake is a full one (`tests/tls-session-resumption.php`). A TLS front resumes sessions |
| WebSockets (RFC 6455) | Yes | Yes (front must pass `Upgrade`) | `src/Q/WebSocket.php`, rooms, Socket.IO, GraphQL over `graphql-transport-ws` ([websocket.md](websocket.md)). Over HTTP/1.1; WebSockets over HTTP/2 (RFC 8441) are not offered |
| Server-Sent Events / streamed responses | Yes | Yes (front must not buffer: `X-Accel-Buffering: no`) | `text/event-stream`, `X-Accel-Buffering: no` or `Q_WebServer_State::setStreaming(true)`: chunked over HTTP/1.1, DATA frames over HTTP/2 (`src/Q/WebServer/Pool.php`) |
| gzip | Yes | Yes | Text types, with `Vary: Accept-Encoding`; on the fly or from the precompressed cache (`Q.webserver.precompress`) |
| brotli | Yes, when the `brotli` PHP extension is loaded | Yes | `Q_WebServer_Headers::encode()`: br first, then gzip |
| zstd | No | Front's choice | |
| Range requests (206) | Not for static files | Yes | Static files are always sent whole (200). A PHP application may answer `Range` itself (Exponential's download handlers do) |
| Conditional requests (ETag, 304) | Yes | Yes | [static-files.md](static-files.md) |
| Early Hints (103) | No | Front's choice | |
| PROXY protocol (v1/v2) | No | Use forwarded headers | Velocity reads `X-Forwarded-For`/`-Proto`/`-Host` from addresses in `Q.webserver.proxy.trusted` only (`src/Q/WebServer/Proxy.php`). A front that receives PROXY protocol ends it and sets these headers |
| Unix domain socket listener | Yes | Yes | `Q.webserver.socket` (and `socketMode`); upstreams may be `unix:` addresses |
| X-Accel-Redirect | Yes | Yes | [headers.md](headers.md) |

### HTTP/2 in Velocity

HTTP/2 is negotiated during the TLS handshake. With `Q.web.http2.enabled` set to
`true`, the TLS listener offers `h2,http/1.1` in ALPN; a client that picks h2 is
handed to `Q_WebServer_Http2_Connection`, every other client is served over
HTTP/1.1 on the same port.

```json
{ "Q": { "web": { "http2": { "enabled": true } } } }
```

or, in the Debian-style layout, `qbixconsole mod:enable http2`. Limits per
connection are under `Q.web.http2.limits` (`concurrentStreams`, `idleSeconds`
and the rest; see `src/Q/WebServer/Http2/Connection.php`).

It is off by default on purpose: a client that has chosen h2 does not fall back
to HTTP/1.1, so a server should only offer it when it means to. The frame
validation and its tests are described in [security.md](security.md).

Two things do not take the HTTP/2 path: hosts relayed to another server
(`Q.webserver.upstreams`, HTTP/1.1 only, answered with 502 over h2) and
cleartext h2c.

### HTTP/3 and QUIC

Velocity does not implement HTTP/3. It has no UDP listener, and PHP has no QUIC
stack to build one on. HTTP/3 reaches visitors through whatever terminates
QUIC in front of Velocity:

- **A CDN** (Cloudflare and others): turn HTTP/3 on in the CDN. The CDN answers
  the visitor over h3 and connects to the origin over HTTP/1.1 or HTTP/2.
- **A load balancer or proxy with QUIC**: HAProxy built with `USE_QUIC=1`, or
  nginx 1.25+ with `listen 443 quic` and `http3 on`. It ends QUIC, sends
  `Alt-Svc: h3=":443"` on its TCP responses, and forwards each request to
  Velocity over HTTP/1.1 (or over TLS to Velocity's HTTPS port).
- **Caddy** in front, which speaks HTTP/3 by default, forwarding to Velocity.

The visitor sees HTTP/3; the PHP application behind it sees the same request it
would over any other protocol.

### Recommended deployments

| Goal | Deployment |
|---|---|
| A single server, HTTPS and HTTP/2, nothing else in front | Velocity's own TLS listener with `Q.web.http2.enabled` |
| HTTP/2 and HTTP/3 for visitors | A CDN, or nginx / HAProxy / Caddy with QUIC, ending TLS and QUIC and forwarding HTTP/1.1 to Velocity on loopback or a Unix socket |
| Many sites on one host (Plesk and similar) | The host's nginx (or Apache/LiteSpeed) in front with HTTP/2 and HTTP/3, one Velocity instance per site on `127.0.0.1:<port>` |
| Real client addresses behind any of these | List the front's addresses in `Q.webserver.proxy.trusted` |

Behind a front, leave compression to one of the two: the front compresses for
the visitor, and Velocity compresses only when the request asks for it.

### Checking it yourself

```sh
# HTTP/2 negotiated by Velocity itself (TLS port, ALPN)
curl -sk -o /dev/null -w '%{http_version}\n' --http2 https://example.com:8443/
openssl s_client -connect example.com:8443 -servername example.com -alpn h2,http/1.1 </dev/null | grep ALPN

# h2c is not offered: this fails on the plain port
curl --http2-prior-knowledge http://127.0.0.1:8080/

# HTTP/3 through the front: the Alt-Svc header on TCP, then a QUIC request
curl -sI https://example.com/ | grep -i alt-svc
curl -sI --http3 https://example.com/        # needs a curl built with HTTP/3
```

---
[← Back to README](../README.md)
