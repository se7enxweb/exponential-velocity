## ⚙️ Configuration

Create `config/server.json` next to your `web/` directory, or pass `--config=path/to/config.json`:

```json
{
    "Q": {
        "webserver": {
            "keepAlive": {
                "max": 100,
                "timeout": 15
            },
            "maxConnections": 1024,
            "fileCache": {
                "maxSize": 67108864,
                "maxFile": 1048576,
                "checkInterval": 1
            },
            "rateLimit": {
                "enabled": true,
                "requests": 100,
                "window": 60
            }
        }
    }
}
```

| Key | Default | What it does |
|---|---|---|
| `keepAlive.max` | 100 | Max requests per keep-alive connection. The last one is answered with `Connection: close`, and so is any `5xx`; the header always says what the server does next. See [http.md](http.md#keep-alive) |
| `keepAlive.timeout` | 15 | Seconds before closing an idle connection |
| `maxConnections` | 1024 | Max simultaneous connections, HTTPS included; one more is answered 503, over HTTPS closed. The system's limit for open files (`ulimit -n`, `LimitNOFILE` of a systemd service) counts too: an eighth of it, at least 32, is kept for the requests already there, and further connections are refused in the same way. Then the log says so. For 1024 connections allow at least 4096 files |
| `fileCache.maxSize` | 64MB | Total memory for cached file responses. When full, the file asked for longest ago makes room for the new one. Each file counts twice (a keep-alive and a closing form of its response). |
| `fileCache.maxFile` | 1MB | Largest file to cache in memory |
| `fileCache.checkInterval` | 1 | Seconds between file modification checks |
| `rateLimit.enabled` | false | Enable per-IP rate limiting |
| `rateLimit.requests` | 100 | Requests per window |
| `rateLimit.window` | 60 | Window in seconds |
| `rateLimit.burstRequests` | 20 | Requests one address may make within `burstWindow` |
| `rateLimit.burstWindow` | 1 | Burst window in seconds |
| `webserver.proxy.trusted` | `["127.0.0.1", "::1"]` | Addresses and CIDR ranges of the reverse proxies whose forwarded headers are believed. Only a connection from one of them sets the client address (`REMOTE_ADDR`) from the `ip` header, and `HTTPS` and `REQUEST_SCHEME` from the `proto` header, `CloudFront-Forwarded-Proto` or Cloudflare's `CF-Visitor`; from any other client those headers are ignored. A TLS connection is HTTPS whoever sent it. No CDN or load balancer is in the default: list Cloudflare's published ranges, your load balancer's or your private network's |
| `webserver.proxy.headers.ip` | `X-Forwarded-For` | Header a trusted proxy gives the client address in; the rightmost address that is not itself trusted is the client |
| `webserver.proxy.headers.proto` | `X-Forwarded-Proto` | Header a trusted proxy gives the visitor's protocol in, read before `CloudFront-Forwarded-Proto` and `CF-Visitor`; of a comma-separated value the first entry counts |
| `webserver.requestTimeout` | 30 | Seconds a request may run before the client gets 504 and its worker is killed and replaced -- a pooled worker or a forked one alike; the request is not run again (0 = no limit). A streaming response follows `streamTimeout` instead |
| `webserver.streamTimeout` | 300 | Seconds a streaming response (`text/event-stream`, `X-Accel-Buffering: no`, or `Q_WebServer_State::setStreaming(true)`) -- or a request with `Accept: text/event-stream` before its first byte -- may run, instead of `requestTimeout`; the stream is then ended cleanly and its worker replaced (0 = no limit). See [workers.md](workers.md#streaming-responses) |
| `webserver.streamShare` | 0.25 | Share of `webserver.workers` that requests for an event stream may hold at once (at least one); past it they are answered 503 with `Retry-After` (0 = refuse them all) |
| `webserver.maxStreams` | 0 | The same cap as an absolute number of workers; 0 uses `streamShare` |
| `webserver.maxQueue` | 256 | Requests that may wait for a free worker. Past it a request is answered 503 with `Retry-After` at once (0 = no limit). A queued request whose client has hung up is dropped (logged 499) instead of being handed to a worker |
| `webserver.graphqlWs.paths` | `[]` | Paths where a WebSocket offering the subprotocol `graphql-transport-ws` is accepted and each subscription bridged to the application's event stream of the same path. See [websocket.md](websocket.md#graphql-subscriptions-graphql-transport-ws) |
| `webserver.graphqlWs.initTimeout` | 10 | Seconds a client has to send `connection_init` (then close 4408) |
| `webserver.graphqlWs.idleTimeout` | 60 | Seconds a connection may stay open without a subscription (0 = no limit) |
| `webserver.graphqlWs.pingInterval` | 30 | Seconds between two `ping` messages to the client (0 = none) |
| `webserver.graphqlWs.maxSubscriptions` | 20 | Subscriptions one connection may have open at once |
| `webserver.retryWithin` | 10 | Seconds after reaching its worker within which a `GET`, `HEAD` or `OPTIONS` whose worker died without answering is run again, once; never an event stream or a response that had started |
| `webserver.requestTimeoutGrace` | 5 | Seconds between the SIGTERM a pooled worker past `requestTimeout` is sent (it ends at the next point where PHP code runs, outside APCu's lock) and the SIGKILL that follows if it is still there (0 = SIGKILL at once). See [workers.md](workers.md#how-a-worker-is-stopped) |
| `webserver.postMaxSize` | PHP's `post_max_size` | The largest request body, for example `64M`; more is answered 413. `0`: no limit of its own, `body.totalMemory` still holds. |
| `webserver.body.inMemory` | `1M` | The largest request body the server keeps in memory. A larger one goes to a file while it arrives and the worker reads it there: `php://input`, `$_POST` and `$_FILES` are as always. `php-cgi`, scripts of `freshProcess` and hosts of `upstreams` are given it from the file too; `php-cgi` has a `post_max_size` of its own in its php.ini. |
| `webserver.body.totalDisk` | `10G` | All request bodies in files, together. A larger body is answered 413, one there is no room for at the moment 503. `0`: no files, everything within `body.totalMemory`. |
| `webserver.body.keepFree` | `512M` | What stays free on that disk; past it 503. An uploaded file is written a second time, for `$_FILES`: when PHP's temporary directory is on the same disk, twice the size of the bodies is reckoned with. |
| `webserver.body.dir` | PHP's `upload_tmp_dir`, or the system's temporary directory | Where the files go. Each server makes a directory `qbix-bodies-...` there that only it can list, removes a file as soon as its request is over, and when it starts removes what a server that was killed left. What a script prints goes there too once it is over 4 MB (`qbix-answer-...`): the worker is free as soon as the script is over, and the server sends the file at the client's speed. When there is no room for it (`body.keepFree`), the answer is 503. The server empties its own output buffer at 1 MB: a script that prints more than that without a buffer of its own (`ob_start()`) gets only the rest from `ob_get_contents()` and `ob_get_length()`, as under PHP-FPM with `output_buffering` set to a size. |
| `webserver.body.totalMemory` | a quarter of `memory_limit`, `256M` without one | All request bodies held in memory, together: those up to `body.inMemory`, and larger ones that cannot go to a file or are for an address the server answers itself. Without a `memory_limit` it also bounds what a worker reads whole: a form that is not multipart, JSON, and the fields (not the files) of one that is. With a `memory_limit`, a worker answers 413 when these do not fit. A quarter of it is kept for bodies of up to 64 KB; larger ones share the rest. A body larger than its share is answered 413, one there is no room for at the moment 503 with `Retry-After: 5`. Keep it well below `memory_limit`: a body takes up to about twice its size while it is handed on. |
| `webserver.timeout.read` | 30 | Seconds a client may be silent while it sends a request. In the middle of a body the answer is then 408. |
| `webserver.timeout.body` | 300 | Seconds any request body may take in all, plus one for each `body.minRate` bytes that have arrived; then 408. |
| `webserver.timeout.send` | 60 | Seconds a client may take nothing of an answer that waits for it. Then its connection is closed. One that reads slowly, but reads, is not affected. What does not fit in memory (4 MB for one client, 64 MB or an eighth of `memory_limit` for all) waits in a temporary file without a name, in PHP's `sys_temp_dir`: `/tmp` unless set. Where that is a file system in memory (`tmpfs`), point `sys_temp_dir` in the server's php.ini, or `TMPDIR` in its environment, at a directory on disk. |
| `webserver.body.minRate` | `32K` | See `timeout.body`. `0`: no upper time for a body that keeps arriving. |
| `webserver.opcacheSweep` | `opcache.revalidate_freq` | Seconds between the server's checks of every script the opcode cache holds, dropping the compile of each whose file changed or is gone. Only with `opcache.revalidate_freq` above 0 and no compat file wrapper (uopz mode, or compat off): a worker's request time is when it started, so the cache's own check never comes round again and a PHP file rewritten while the server runs would keep its first compile until a restart. `0` turns it off. See [lessons.md](lessons.md) |
| PHP `max_execution_time` | none for the server | The server process runs with no time limit whatever `max_execution_time` it is started with: PHP counts that limit in CPU seconds for the whole process, so a busy server died once it had spent that much. Requests are limited by `requestTimeout`; an application's `ini_get('max_execution_time')` still reports the value the server was started with. |
| `webserver.shutdownTimeout` | 15 | Seconds a graceful stop (SIGTERM, SIGINT) may take before the server and every process it started are killed with SIGKILL, even when it is blocked where no signal of its own reaches it (0 = no bound). See [workers.md](workers.md#reload-and-stop) |
| `webserver.workerMemoryCeiling` | 256, or ¾ of `memory_limit` if lower | Heap size in MB past which a persistent worker answers its current request and is then replaced, with the reason logged. `0` disables. See [reset.md](reset.md#a-worker-that-grows-is-replaced) |
| `webserver.recycleAfterErrors` | 0 (off) | Server errors in a row (any 5xx but 503, which neither counts nor ends the run) after which a persistent worker answers and is replaced; 5 is a good value. See [reset.md](reset.md#a-worker-whose-connection-broke-is-replaced) |
| `webserver.connectionLost.recycle` | true | A worker whose uncaught exception (or one of its previous exceptions) says a connection is gone -- MySQL/MariaDB "server has gone away", libpq "no connection to the server", `SQLSTATE[08...]`, ORA-03113, Redis "went away" -- answers 500 and is replaced at once |
| `webserver.connectionLost.patterns` | [] | More messages for the check above, next to the built-in list (`Q_WebServer_Pool::CONNECTION_LOST`) |
| `webserver.trimMemory` | `false` | After each request a persistent worker hands the memory manager's cached, unused chunks back to the system (`gc_mem_caches()`), so a quiet worker holds what its warm state needs, not what its largest request needed (measured: 55.9 MB -> 18.5 MB after a request that built 40 MB of data). Costs a few microseconds a request. The warm-up hands its chunks back before the workers fork, whatever this says |
| `webserver.warmup` | (none) | Script run once in the parent, after the source transform and before forking, to warm the application copy-on-write. See [reset.md](reset.md). A file it loaded that a restart is needed to pick up again can be named with `Q_WebServer_WarmupStamp::watch($file, $label)`: the parent checks it every ten seconds and logs `warm-up stale` once per new content |
| `webserver.eventLoop` | `"auto"` | Event loop backend: `auto` (`revolt` if installed, else `select`), `iopoll` (native `Io\Poll`; opt-in, not yet tested against the real API), `revolt` or `select` (`stream_select`). The `QBIX_EVENT_LOOP` environment variable overrides it. Revolt needs the `ev`, `event` or `uv` extension to gain anything, and measured no faster than `select` up to 2,000 connections. See [architecture.md](architecture.md#event-loop-backends) and [Revolt](architecture.md#revolt) |
| `webserver.reusePort` | `false` | Sets `SO_REUSEPORT` on the HTTP and HTTPS listeners, so several server processes can listen on the same port and the kernel spreads connections across them: cached answers then use more than one core. Every process sharing the port must set it. See [architecture.md](architecture.md#several-servers-on-one-port) |
| `webserver.instances` | `1` | With more than 1, the server started forks that many servers in all (itself included) on the same ports before binding them, so they share one opcode cache and one APCu segment; implies `reusePort`. Each writes its own pid file (`server.1.pid` ...). See [architecture.md](architecture.md#one-start-shared-caches-qwebserverinstances) |
| `webserver.debug` | false | What an uncaught error in a request shows. Off: the application's own exception handler runs, as in PHP (set_exception_handler), and without one the designed 500 page -- never the exception's message, which often names a database user, a path or a query. On (or `--debug`): the message, its class, file and line, the trace and every previous exception, as plain text. The error log always gets the file and line of each exception in the chain |
| `webserver.headers` | `{}` | Headers added to every response the server builds itself -- static files, image variants, its own error pages, redirects and 304s -- as `{"X-Content-Type-Options": "nosniff"}`. A header the response already carries is never replaced or sent twice; framing headers (`Content-Length`, `Content-Type`, `Connection`, `Date` ...) and `Strict-Transport-Security` cannot be set here. See [security.md](security.md#headers-on-every-response) |
| `webserver.headersOnScripts` | `false` | Also add `webserver.headers` to a script's response, each only where the script did not send that header itself |
| `webserver.hsts` | (none) | `Strict-Transport-Security` on every response sent over TLS, a script's included, without a domain record: a number is the max-age (`300`), an object takes `maxAge`, `includeSubDomains` and `preload`, a string is sent as it is. A domain's own HSTS record in the panel store wins. Never over plain HTTP |
| `dashboard` | (enabled) | Set to `false` to disable `/Q/dashboard`, `/Q/health`, and `/Q/ws` entirely |
| `dashboard.token` | (none) | When set, dashboard requires `?token=VALUE` in the URL |
| `dashboard.hidePanelRequests` | false | Leave the server's own `/Q/` requests (the dashboard and panel themselves, health checks, icons) out of the dashboard's counts, top paths and live log. See [dashboard.md](dashboard.md#hiding-the-panels-own-requests) |
| `autoload.psr-4` | `{}` | PSR-4 namespace mappings: `{"App\\": "src/"}` |
| `autoload.psr-0` | `{}` | PSR-0 prefix mappings: `{"Legacy_": "vendor/"}` |
| `socket.io` | `"/socket.io"` | Socket.IO endpoint. Protocol detection + client JS at `{path}/socket.io.js`. `false` to disable. |
| `socket.js` | `"/Q/socket.js"` | Path to serve the minimal bare-WebSocket client (3KB). `false` to disable. |
| `app` | `""` | App name — prefixes handler function names (e.g. `"Chess"` → `Chess_chat_message()`) |
| `webserver.fallback` | null | Catch-all: `"index.html"`, `{"handler":"app/notfound"}`, or `{"file":"404.html"}` |
| `webserver.hotReload` | `false` | Watch `classes/`, `handlers/`, `config/` for changes. Auto-restarts on class/config changes. |
| `webserver.cgi.patterns` | [] | Regex patterns for scripts that use php-cgi (legacy compatibility); a lone `"*"` means every script |
| `webserver.cgi.binary` | auto | Path to php-cgi binary (auto-detected if not set) |
| `webserver.cgi.timeout` | `30` | Seconds such a script may run. Then the visitor is answered 504, and the script and the programs it started get SIGTERM and, a second later, SIGKILL. `0` for no limit |
| `webserver.cgi.processes` | `16` | How many such scripts run at once; further requests wait their turn (`maxWaiting`, `waitTimeout`). One whose visitor left keeps its place until it ends |
| `webserver.maxProcesses` | `64` | How many processes forked for one request each (the pages of handlers: `Q.routes`, `fallback.handler`) may run at once. `0`: no limit. A page that streams keeps its place until it ends, at the latest at `requestTimeout`: 64 open streams make every other handler page wait. With many streams raise this number, or stream from a script, which runs in the pool (`streamShare`). php-cgi has its own, `cgi.processes` |
| `webserver.maxWaiting` | `512` | How many requests may wait for one of these processes to end. A waiting request holds no process. More are answered 503 with `Retry-After` |
| `webserver.waitTimeout` | `10` | Seconds such a request waits at most; then 503 with `Retry-After` |
| `webserver.scripts` | (all) | Scripts that run when asked for by name, relative to the root (`["/index.php"]`). Any other `.php` goes to the front controller. See [Only the entry points run](#only-the-entry-points-run) |
| `web.static.paths` | (all) | Patterns on a file's path below the root; only a matching file is sent as it is, any other goes to the front controller. See [Only the entry points run](#only-the-entry-points-run) |
| `webserver.frontControllers` | `{}` | Path patterns to scripts, checked in order (`{"^/api/": "index_rest.php"}`); anything else goes to `index.php` |
| `webserver.freshProcess.scripts` | `[]` | Entry scripts that run in a fresh PHP process (php-cgi of the server's own build, as the worker's user) instead of the warm worker: scripts written for a process of their own, such as Exponential's SOAP and WebDAV servers. Also `.binary`, `.timeout`, `.ini`. See [Entry scripts in a fresh process](#entry-scripts-in-a-fresh-process) |
| `webserver.zygote` | `true` | Fork workers started after the pool from a zygote -- a process forked before the first connection was accepted -- so a worker forked under load inherits no visitor's connection. Needs the `sockets` extension (SCM_RIGHTS), `pcntl` and `posix`; ignored without them, and if the zygote fails the pool forks from the server as before. Set `false` to always fork from the server (the behavior before it existed). See [workers.md](workers.md#forking-from-a-zygote) |
| `webserver.workers` | (auto) | Size of the worker pool, forked or portable, when `--workers` is not given; unset or 0 sizes it automatically. See [workers.md](workers.md#how-many-workers) |
| `webserver.poolMode` | `"auto"` | `fork`, `portable` (workers started with `proc_open`, as on Windows) or `auto`; `--pool-mode`, `QBIX_POOL_MODE`. See [windows.md](windows.md#the-portable-pool) |
| `webserver.user`, `webserver.group` | owner of the document root | Who the workers run as when the server is started as root; `--user`, `--group`, `QBIX_RUN_USER`, `QBIX_RUN_GROUP`. See [workers.md](workers.md#the-user-the-workers-run-as) |
| `webserver.dropMaster` | `false` | The server process itself gives up root once its ports are bound and its certificates read; `--drop-master`. See [running-without-root.md](running-without-root.md) |
| `webserver.keepGlobals` | `[]` | Globals a worker keeps between requests; `--keep-globals`. See [reset.md](reset.md) |
| `webserver.pools` | `{}` | Worker pools that run as other users, chosen by host. See [multiuser.md](multiuser.md) |
| `webserver.upstreams` | `{}` | Hosts passed on to another server (`"unix:/path"` or `"host:port"`). See [multiuser.md](multiuser.md#upstreams-by-host) |
| `webserver.upstreamTimeout` | 300 | Seconds an upstream may take before it starts answering (then 504) |
| `webserver.hostFallback` | (none) | Hands a failing host back to the server that served it before. See [host-fallback.md](host-fallback.md) |
| `webserver.hosts.<host>.access`, `.rewrite`, `.errorDocuments` ... | (none) | What a site's `.htaccess` does: access control, rewrite rules, error documents. See [multiuser.md](multiuser.md#access-control-and-url-rules-per-host-what-a-sites-htaccess-does) |
| `webserver.hosts.<host>.publicPaths` | (all) | One site's own list of what is sent as a file: patterns, as in `web.static.paths`. Any other file goes to the site's front controller. See [static-files.md](static-files.md#a-sites-own-list-publicpaths) |
| `webserver.followSymlinks` | `false` | Serve and run files reached through a symbolic link that leads out of the document root |
| `web.static.roots` | `[]` | More directories a static path (one `web.static.paths` serves as a file) is looked for in when it is not under the document root: `"/mnt/shared"` or `{"dir": "/mnt/shared", "match": "^/var/storage/"}`. For a cluster's shared storage. See [static-files.md](static-files.md#a-clusters-shared-files-qwebstaticroots) |
| `webserver.watchdog` | `false` | Restart the server after a crash; `--watchdog`. See [running.md](running.md#watchdog) |
| `webserver.stateDir` | the tree's (`/var/lib/vc`) | Where state kept between runs goes; `QBIX_STATE_DIR`. See [layout.md](layout.md#the-state-directory) |
| `webserver.pidFile` | `/run/qbix/qbixserver.pid` | The pid file `qbixctl` uses when `--pid` is not given. See [console.md](console.md#qbixconsole) |
| `webserver.log` | (off) | Access and error logs. See [deploy.md](deploy.md#logging) |
| `compat.statTtl` | `0` | Seconds (at most 10) a worker keeps what it knows about files -- whether a path exists, a file's mtime and size -- across requests, like `opcache.revalidate_freq`. `0` forgets at every request boundary. The worker's own writes, `clearstatcache()` and a program it runs are seen at once either way. See [compatibility.md](compatibility.md#remembered-file-facts) |

### Virtual hosts

Serve multiple domains from one server. Each host can have its own document root:

```json
{
    "Q": {
        "webserver": {
            "hosts": {
                "example.com": {
                    "root": "/var/www/example/web"
                },
                "api.example.com": {
                    "root": "/var/www/api/web"
                },
                "staging.example.com": {
                    "root": "/var/www/staging/web"
                }
            }
        }
    }
}
```

The `Host` header selects the root. Requests for unconfigured hosts use the default `--root` directory. WebSocket, rooms, handlers, and static files all respect the per-host root.

#### Per-host logs

A host can keep its own access and error log, by adding a `log` key to the same entry:

```json
{
    "Q": {
        "webserver": {
            "hosts": {
                "example.com": {
                    "root": "/var/www/example/web",
                    "log": true
                },
                "api.example.com": {
                    "root": "/var/www/api/web",
                    "log": {
                        "dir": "/var/log/api",
                        "accessName": "web.log",
                        "errorName": "web-error.log"
                    }
                }
            }
        }
    }
}
```

`"log": true` names the files after the host — `example.com-access.log` and `example.com-error.log`, in the server's own log directory. The object form overrides the directory, either filename, or all three; whatever is left out is named after the host.

A host with no `log` key writes to the server's access log, as before, and so does a request that arrives without a `Host` header. The default format, `vhost`, ends each line with the Host as one quoted field, so one log can still be split by domain (the control panel's Logs tab filters on it). `qbix` is the same line without that field, as this server wrote it before; ask for it, or any custom format, to keep the older shape:

```json
"log": { "format": "qbix" }
```

A host can also set `fileMode` and `dirMode`, and inherits the server's when it does not. That is what makes per-host logs useful where each site runs as its own user — the host writing the file is the one that owns it:

```json
"a.example.com": {
    "root": "/srv/a",
    "log": { "dir": "/var/log/a", "fileMode": "0660", "dirMode": "2770" }
}
```

See [deploy.md](deploy.md) for what those two do and the order to set them up in.

Each host's files rotate, archive and prune on the same terms as the server's own, and the dashboard's log viewer takes `?host=` to show one of them.

#### Server-side rendering a prefix (`node`)

A host can send GET and HEAD under one URL prefix to a server-side-rendering
service (Node.js) first, and serve the request itself whenever the service is
down, slow, answers a 5xx or declines the page (`X-Exp-SSR: pass`). Switched on
by the node module (`qbixctl mod:enable node`), configured per host:

```json
"example.com": {
    "root": "/var/www/example.com",
    "node": { "upstream": "127.0.0.1:7390", "prefix": "/react/", "timeout": 5,
              "forwardCookies": false, "forwardAuthorization": false }
}
```

`Cookie` and `Authorization` reach the service only when the host forwards
them. Every key, what is sent and every fallback: [node.md](node.md); a
walk-through: [node-guide.md](node-guide.md).

### HTTPS

`Q.web.https` chooses where the certificate comes from — your own files, an
archive or `.p12` from your CA, Let's Encrypt (built in), certbot, a URL, or a
self-signed certificate — and the server checks, renews and swaps it by itself:

```json
"https": { "port": 443, "mode": "letsencrypt", "acme": { "email": "admin@example.com", "domains": ["example.com"] } }
```

Every setting, Let's Encrypt in depth, the supported file formats and
troubleshooting: [HTTPS and Certificates](https.md).

### Hot reload

Watch `classes/`, `handlers/`, and `config/` for file changes:

```bash
php sbin/qbixserver.php --hotreload
```

Or via config:

```json
{
    "Q": {
        "webserver": {
            "hotReload": true
        }
    }
}
```

Handler changes take effect immediately — handlers are lazy-loaded, so the next request or connection picks up the new code. Class or config changes trigger a graceful restart (the server re-execs itself with the same arguments).

Changes are logged to stderr:

```
14:32:07 hot-reload: ~ handlers/chat/message.php
14:32:09 hot-reload: + classes/MyApp/NewFeature.php
14:32:09 hot-reload: restarting server...
```

Polls every 2 seconds. Recommended for development.

Even without `--hotreload`, handler changes take effect naturally: HTTP requests fork fresh and load handlers on demand, so the next request gets the new file. WebSocket connections and rooms keep the old code for their lifetime — new connections pick up the change. A natural rolling deploy with no interruption. The `--hotreload` flag adds automatic restart for class and config changes, which are preloaded in the parent process.

If `Q.handlers.preload` is `true` (production mode), handlers are also loaded in the parent — use `--reload` to pick up handler changes in that case.

### Scheduler

Run tasks on intervals or at specific times. Handlers are forked like HTTP requests — they don't block the event loop and respect `requestTimeout`.

```json
{
    "Q": {
        "scheduler": {
            "cleanup": {
                "handler": "tasks/cleanup",
                "every": 3600
            },
            "daily-report": {
                "handler": "tasks/report",
                "times": ["09:00"]
            },
            "business-check": {
                "handler": "tasks/check",
                "times": ["09:00", "12:00", "17:00"],
                "weekdays": ["mon", "wed", "fri"]
            },
            "monthly-invoice": {
                "handler": "tasks/invoice",
                "times": ["00:00"],
                "monthdays": [1]
            }
        }
    }
}
```

| Field | What it does |
|---|---|
| `handler` | Handler path — dispatched via `Q::event()`, same as HTTP handlers |
| `every` | Run every N seconds from startup |
| `times` | Run at specific `HH:MM` times (24h format) |
| `weekdays` | Only fire on these days: `mon`, `tue`, `wed`, `thu`, `fri`, `sat`, `sun` |
| `monthdays` | Only fire on these days of the month: `[1]`, `[1, 15]`, etc. |

The handler receives `$params['task']` (the task name) and `$params['scheduled'] = true`:

```php
<?php
// handlers/tasks/cleanup.php
function tasks_cleanup(&$params, &$result) {
    MyApp\Sessions::expireOld();
    MyApp\Logs::rotate();
}
```

On restart, tasks scheduled for the current minute are skipped to avoid double-firing. Interval tasks wait one full interval before their first run.

### Only the entry points run

By default every `.php` file inside the document root runs when its path is
requested. An application that keeps its entry points to a few scripts --
and ships libraries, installers and command-line tools beside them -- says
which ones may:

```json
{
    "Q": {
        "web": {
            "static": {
                "paths": ["^/(design/[^/]+/(stylesheets|images|javascript|fonts)/|var/([^/]+/)?storage/images/)"]
            }
        },
        "webserver": {
            "scripts": ["/index.php", "/index_rest.php"],
            "frontControllers": {
                "^/api/": "index_rest.php",
                "^/([^/]+/)?content/treemenu": "index_treemenu.php"
            }
        }
    }
}
```

A request for any other script, `/lib/tool.php` or `/lib/tool.php/extra`
alike, a directory's own `index.php` included, is treated as though the file
were not there: it goes to the front controller, as it would behind an
`.htaccess` that serves the assets and sends everything else to `index.php`.

`web.static.paths` does the same for files: with it set, only a file whose
path matches one of the patterns is sent as it is -- the `- [L]` rules of
such an `.htaccess`. Any other goes to the front controller, so an upload the
application hands out through a script that checks who is asking cannot be
fetched past it by its path. The path is judged after its dot segments are
resolved. A server with several sites gives each its own list with
[`publicPaths`](static-files.md#a-sites-own-list-publicpaths).

`frontControllers` is how a rule such as `RewriteRule ^api/ index_rest.php`
is said to the server. A pooled worker runs the script the server hands it
and does not read `.htaccess`, so a rewrite to a script other than
`index.php` has to be decided here. The first pattern that matches, and
whose script exists inside the root, wins. Both keys apply to HTTP/1.1 and
HTTP/2, in either worker mode.

A few things to know when setting them:

- **Anchor every pattern.** A pattern is matched anywhere in the path unless
  it says otherwise, so `/images/` also matches
  `/var/storage/original/images/secret.pdf`. Start each one with `^/`.
- **Names are compared exactly.** `/Index.php` is not `/index.php`, and a
  script whose extension is written in capitals is still a script: it runs
  only when listed as written. On a filesystem that ignores case, list the
  spelling your URLs use.
- **The lists hold for the whole server.** Every domain served from it,
  with its own document root or not, is judged by the same lists, relative
  to that domain's root.
- **Changing them drops stored pages.** The reverse cache is looked up before
  these checks, so a page stored while a script could still run would
  otherwise be answered after it no longer may. When the lists differ from
  those the stored entries were made under, the server starts a new cache
  generation at start-up, and every earlier entry is a miss from then on.
- **Server paths are not affected.** `/Q/`, the ACME challenge under
  `/.well-known/acme-challenge/` and a directory listing you have switched on
  for a path answer as before. Any other file under `/.well-known/` is a file
  like the rest, so list `^/\.well-known/` if you serve one.

A script is judged by the name the request gave it, as Apache judges it: in a
document root made of links into another directory (`soap.php ->
../install/soap.php`, an installation that shares its sources), a listed name
runs although the file it leads to lies outside the root. Whether a file
outside the root may run at all is `webserver.followSymlinks`' question (or
the host's own `followSymlinks`).

### Entry scripts in a fresh process

A pooled worker includes the script it is handed into a process that is
already warm: the warm-up (`webserver.warmup`) loaded the application, and
everything a request leaves behind is put back before the next. The front
controller is written for that. Some other entry scripts are not: they
declare at the top level a function the warm-up has declared already, or
rely on starting from nothing. Exponential's SOAP and WebDAV servers
(`index_soap.php`, `index_webdav.php`, and their old names `soap.php` and
`webdav.php`) end at their first line in a warm worker with "Cannot
redeclare function eZUpdateDebugSettings()".

List them in `webserver.freshProcess.scripts` and each runs as PHP-FPM
would run it, in a process of its own:

```json
{
    "Q": {
        "webserver": {
            "scripts": ["/index.php", "/index_soap.php", "/soap.php", "/index_webdav.php", "/webdav.php"],
            "freshProcess": {
                "scripts": ["/index_soap.php", "/soap.php", "/index_webdav.php", "/webdav.php"]
            }
        }
    }
}
```

- **What runs it:** `php-cgi` beside the PHP that runs the server
  (`PHP_BINARY`'s directory), so the same version and extensions; never one
  from `PATH`. `freshProcess.binary` names another. Without one the script
  runs in the worker as before, and the log says so once.
- **Who and where:** started by the worker, so as the worker's user (a host
  in a pool of its own user runs it as that user), in the script's
  directory, while the server's event loop goes on serving.
- **What it gets:** the CGI variables of the request (`SCRIPT_FILENAME`,
  `SCRIPT_NAME`, `PATH_INFO`, `PHP_SELF`, `REQUEST_URI`, `HTTPS`, the
  `HTTP_*` headers, `CONTENT_TYPE`, `CONTENT_LENGTH`, `PHP_AUTH_USER`), the
  body on standard input (`php://input`: a SOAP envelope, a WebDAV `PUT`),
  and the server's settings that decide what a script may do
  (`open_basedir`, `memory_limit`, the error log, the session store, upload
  limits ...; `freshProcess.ini` adds more by name). Every method is passed
  on: `POST`, `PUT`, `DELETE`, `OPTIONS`, and WebDAV's `PROPFIND`,
  `PROPPATCH`, `MKCOL`, `COPY`, `MOVE`, `LOCK`, `UNLOCK`.
- **What comes back:** its status (`Status:`, a `Location` without one is
  302), its headers, each `Set-Cookie` as its own line, and its body.
- **How long:** `freshProcess.timeout`, else a second less than
  `webserver.requestTimeout`; past it the process is stopped and the answer
  is 504.
- **Still listed:** `webserver.scripts` decides first whether a script may
  run at all; `freshProcess` only decides where.

Why php-cgi and not a fork of the worker or the site's PHP-FPM: a fork
inherits exactly the state that breaks these scripts; a PHP-FPM pool is not
there for every site the server runs, and where it is it may be another PHP
version, user or set of settings. It costs a PHP start per request (some
tens of milliseconds), which suits entry points that are called now and then
and not the pages; the front controller keeps its warm worker. The
`exponential` preset lists these four scripts where the configuration names
no list of its own.

### CGI carveout mode — legacy PHP compatibility

Scripts matching `Q.webserver.cgi.patterns` run via `php-cgi` subprocess instead of fork. Native `header()`, `setcookie()`, `session_start()` all work — full compatibility with WordPress, Laravel, or any PHP code that calls `header()` directly.

```json
{
    "Q": {
        "webserver": {
            "cgi": {
                "patterns": [
                    "/wp-admin/.*\\.php$",
                    "/wp-login\\.php$",
                    "/legacy/.*\\.php$"
                ]
            }
        }
    }
}
```

The tradeoff: CGI mode starts a fresh PHP interpreter per request (~50ms), so you don't get the preload speed benefit. Static files, caching, and everything else still work at full speed. Use this for third-party code you can't modify — your own code should use `Q_Response::header()` and the fork path for 100–300× concurrent capacity (measured).

Each request waits for its script in a process of its own, so a slow script holds up nobody else. `cgi.timeout` limits how long a script may run and `cgi.processes` how many run at once.

**A visitor who leaves:** a request that still waits for its turn is dropped. A script that runs already ends at its next output, as under PHP-FPM behind nginx, or runs to its end after `ignore_user_abort(true)`; it keeps its place among `cgi.processes` until then, at most for `cgi.timeout`. A client that closes only its sending side counts as gone too. With `output_buffering`, which `php.ini-production` sets to 4096 bytes, output leaves PHP only when that buffer is full or is sent (`ob_flush()` and then `flush()`, not `flush()` alone), so the script ends only then; PHP itself does this, under PHP-FPM as well.

**Without `pcntl` and `posix`, as on Windows,** the server itself waits for the script and takes its whole answer before it sends any of it. It answers nobody else meanwhile, up to `cgi.timeout`, and does not notice a visitor who leaves. At the limit the script is ended; on Linux and macOS, programs it started may run on. Keep `cgi.patterns` to a few quick scripts there. If PHP may start no processes either (`proc_open` is disabled), the server runs no PHP scripts at all, only its files, its own pages and the pages of `handlers/`.

The server auto-detects `php-cgi` on your system. Override with `cgi.binary`:

```json
{ "Q": { "webserver": { "cgi": { "binary": "/usr/bin/php-cgi8.3" } } } }
```

### Framework presets — the one-flag path

Before the hand-configuration below, there are presets. `--preset=NAME` (or
`Q.compat.preset` in config) loads the front-controller rewrite, the ini limits
and any framework-specific settings that application needs, in one flag:

```
php sbin/qbixserver.phar --root=public --preset=laravel
php sbin/qbixserver.phar --root=.      --preset=wordpress
php sbin/qbixserver.phar --root=.      --preset=exponential
```

| Preset | Rewrite | Notable |
|---|---|---|
| `laravel` | `index.php` | 60s execution, 256M |
| `symfony` | `index.php` | 60s execution, 256M |
| `wordpress` | `index.php` | 64M uploads, 300s execution |
| `drupal` | `index.php` | `?q=` query rewriting, 32M uploads |
| `exponential` | `index.php` | 64M uploads, 300s execution; source-code transform kept ON; the eZ type registries kept across requests (`keepGlobals`); the kernel's entry scripts and the static paths of its `.htaccess` (`webserver.scripts`, `webserver.frontControllers`, `web.static.paths`), and its SOAP and WebDAV servers in a fresh process (`webserver.freshProcess.scripts`), where the configuration names none — see below |

`exponential` is the one that carries settings a modern framework does not need
and would otherwise be found the hard way: its kernel calls `header()` and
`setcookie()` the SAPI-coupled way, so the source-code transform must stay on to
carry them to the response under a persistent worker; and its datatype, workflow
and notification registries are populated once via `include_once` and must be
preserved between requests, or publishing fails with
`Call to a member function initializeEvent() on null`. The preset sets both. It
is also the one preset that writes under `Q.webserver` (for `keepGlobals`), not
only `Q.compat`.

An unknown preset name is refused and prints the available list, rather than
starting misconfigured.

### Running legacy PHP — WordPress, Laravel, Symfony

You can run existing PHP applications on Velocity without modifying their code. The key: put the framework's public directory as `web/`, and use CGI carveout patterns to match all PHP files.

**WordPress:**

```
wordpress-site/
├── sbin/qbixserver.php     ← copy here
├── src/                    ← copy here
├── config/
│   └── server.json
└── web/                    ← symlink or copy of WordPress root
    ├── wp-admin/
    ├── wp-content/
    ├── wp-includes/
    ├── wp-login.php
    ├── index.php
    └── wp-config.php
```

```json
{
    "Q": {
        "webserver": {
            "cgi": {
                "patterns": ["\.php$"]
            },
            "fallback": "index.php"
        }
    }
}
```

The pattern `\.php$` sends all PHP files through `php-cgi`. The fallback sends unmatched URLs to `index.php` (WordPress permalink routing). Static files (images, CSS, JS) are served directly at full speed.

**Laravel:**

```
laravel-app/
├── sbin/qbixserver.php
├── src/
├── config/
│   └── server.json
├── web/                    ← symlink to Laravel's public/
│   ├── index.php
│   └── .htaccess           ← ignored (no Apache)
├── app/
├── routes/
├── storage/
└── vendor/
```

```json
{
    "Q": {
        "webserver": {
            "cgi": {
                "patterns": ["\.php$"]
            },
            "fallback": "index.php"
        }
    }
}
```

All requests that don't match a static file go to `index.php`. Laravel's router takes over from there. The `app/`, `vendor/`, and `storage/` directories are outside `web/` — inaccessible via URL by default.

**Symfony:**

```
symfony-app/
├── sbin/qbixserver.php
├── src/
├── config/
│   ├── server.json
│   └── ...                 ← Symfony config files
├── web/                    ← symlink to Symfony's public/
│   └── index.php
├── src/                    ← Symfony source (separate from Velocity's src/)
├── var/
└── vendor/
```

Same config pattern. Symfony's front controller (`public/index.php`) handles all routing internally.

**Porting your own legacy code:**

For code you control, you have three options — from least effort to best performance:

**Option 1: Full CGI (zero changes, slower)**

```json
{ "Q": { "webserver": { "cgi": { "patterns": ["\.php$"] } } } }
```

Every PHP file runs through `php-cgi`. Native `header()`, `setcookie()`, `session_start()` all work. No code changes. Performance is comparable to nginx + php-fpm (no preload benefit).

**Option 2: Targeted carveouts (minimal changes, mostly fast)**

```json
{
    "Q": {
        "webserver": {
            "cgi": {
                "patterns": [
                    "/admin/.*\.php$",
                    "/legacy/.*\.php$"
                ]
            }
        }
    }
}
```

Only specific paths use CGI. New code and simple scripts use fork mode (100–300× concurrent capacity (measured)). Legacy code that calls `header()` directly stays in CGI mode.

**Option 3: Find-replace (one-time effort, full performance)**

In your PHP files, replace:
```
header(       →  Q_Response::header(
setcookie(    →  Q_Response::setCookie(
```

Two find-replaces. Your code now uses fork mode everywhere — 30× concurrent capacity, preloaded classes, shared-nothing safety.

### Installing php-cgi

CGI carveout mode requires the `php-cgi` binary:

```bash
# Ubuntu/Debian
sudo apt install php-cgi

# macOS
brew install php    # includes php-cgi

# CentOS/RHEL
sudo yum install php-cgi

# Verify
php-cgi --version
```

---

---
[← Back to README](../README.md)

