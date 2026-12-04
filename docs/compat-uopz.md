# Compat mode uopz (optional, off by default)

Velocity runs PHP in the CLI SAPI. There, `header()`, `setcookie()`,
`http_response_code()` and `session_start()` do nothing, and `exit` ends the
worker instead of the request. The compat layer (`Q_WebServer_Compat`) fixes
that in one of two ways:

| Mode | How | Default |
|---|---|---|
| `wrapper` | `file://` (and `phar://`) is replaced by `Q_WebServer_CompatFileWrapper`, which rewrites every included file with `token_get_all()` (`header()` becomes `\Q_WebServer_Compat::_header()`, `exit` becomes `\Q_WebServer_Compat::_exit()` ...). | yes |
| `uopz` | The [uopz](https://github.com/krakjoe/uopz) extension replaces the built-in functions in place with `uopz_set_return()`. No wrapper, no transform. | no |

## Why uopz mode is faster

In wrapper mode every `stat()`, `fopen()` and `include` of a local file goes
through a user-space stream wrapper, which means PHP code for each one, and
opcache cannot serve wrapped files as well as plain files. In uopz mode
includes, stats and opcache run natively. Only the calls to the replaced
functions pay for a closure call.

uopz mode also starts sooner: it transforms nothing, so the server skips the
prewarm walk of the tree that wrapper mode runs before it listens (bounded since
v0.0.4.89 by `Q.compat.prewarmSeconds` and `Q.compat.prewarmExclude`; before
it, `--compat-mode` was applied after the walk and uopz servers walked anyway).

## What uopz mode replaces

Every entry of the compat table that changes request behaviour: `header`,
`setcookie`, `setrawcookie`, `http_response_code`, `headers_sent`,
`headers_list`, `header_remove`, the `session_*` functions,
`move_uploaded_file`, `is_uploaded_file`, `ini_get`, `ini_set`,
`set_time_limit`, `getallheaders`, `apache_request_headers`, `phpinfo`,
`register_shutdown_function`, the error and exception handler functions,
`spl_autoload_register`/`unregister`, `putenv`, `flush`,
`connection_aborted`, `connection_status`, `ignore_user_abort`, and **exit /
die**.

The entries that exist only because of the wrapper (`file_exists`, `is_dir`,
`is_file`, `filemtime`, `filesize`, `is_readable`/`writable`/`executable`,
`clearstatcache`, `fread`, `exec`, `system`, `passthru`, `shell_exec`,
`proc_close`, `pclose`) stay native: without the wrapper the native function
already answers correctly. `Q_WebServer_Compat::uopzTable()` lists the set.

### When the hooks act

Only while application code runs: the script, the warm-up
(`Q.webserver.warmup`), the shutdown functions it registered and its exception
handler (`Q_WebServer_Compat::enter()` / `leave()`). Outside that each hook calls
the native function, so the server's own code is never shimmed.

### exit and die

`exit` is a function since PHP 8.4, so uopz can hook it like the rest. Inside
application code it throws `Q_WebServer_ExitSignal`, as the transformed
`exit` does: the request ends with what it printed and the headers it set, and
the worker carries on. Outside application code it ends the process.

`uopz.exit=0` (uopz's default) makes every `exit` a no-op. The compat layer
switches exit back on (`uopz_allow_exit(true)`) as soon as it starts, in
either mode, so the server's own `exit` always ends its process. Pass
`-d uopz.exit=0` anyway: it is uopz's documented default and keeps the
behaviour the same if the compat layer is not loaded.

uopz mode needs PHP 8.4 or later (the `exit()` function) and a uopz build that
supports it. The 7.1.1 release predates PHP 8.4's exit function; build from
uopz master (14c8fc2, 2025-09-15 or later), which builds on PHP 8.4 and 8.5.

### Callbacks only their own class may call

`set_error_handler()`, `set_exception_handler()`,
`register_shutdown_function()`, `spl_autoload_register()` and
`spl_autoload_unregister()` take a callable, and the compat layer calls the
native function (or keeps the callback) from `Q_WebServer_Compat`. A callable
such as `[$this, 'privateMethod']` is valid only inside its own class, so from
v0.0.4.88 such a callable is turned into a Closure of the same method first
(`Q_WebServer_Compat::scopedCallable()`); public callables pass unchanged.
v0.0.4.87 threw a TypeError there: Monolog's `StreamHandler` passes its
private `customErrorHandler` on every log write, and a Symfony site in uopz
mode answered every request with a redirect to its error page. Use v0.0.4.88
or later for uopz mode.

## Server-side rules

- **Build uopz per PHP version, privately.** One `.so` per PHP minor version,
  in a directory of its own, for example
  `/opt/exponential-velocity-uopz/8.5/uopz.so`.
- **Never load it globally.** No ini file in `php.d` (Plesk:
  `/opt/plesk/php/*/etc/php.d`), never `pecl install` into the system PHP. uopz
  loaded into PHP-FPM or mod_php changes `exit()` for every site on the
  server and turns off some opcache optimisations for all code.
- **Load it only on the Velocity instance's command line:**
  `php -d extension=/opt/exponential-velocity-uopz/8.5/uopz.so -d uopz.exit=0 sbin/qbixserver.php ...`

## Steps

1. **Build** (once per PHP version):

   ```bash
   PHPDIR=/opt/plesk/php/8.5
   git clone https://github.com/krakjoe/uopz.git && cd uopz
   git checkout 14c8fc2d6eff14ec9acd926b9cab85d6961c64ac
   $PHPDIR/bin/phpize
   ./configure --with-php-config=$PHPDIR/bin/php-config
   make -j"$(nproc)"
   install -D -m 0644 modules/uopz.so /opt/exponential-velocity-uopz/8.5/uopz.so
   $PHPDIR/bin/php -n -d extension=/opt/exponential-velocity-uopz/8.5/uopz.so -m | grep -x uopz
   ```

2. **Enable for one instance**, by any one of:
   - config: `{ "Q": { "compat": { "mode": "uopz" } } }`
   - command line: `--compat-mode=uopz` (qbixctl `server:start` and
     `server:restart` pass it on, and a restart keeps it)
   - environment: `VELOCITY_COMPAT_MODE=uopz`

   and add `-d extension=/opt/exponential-velocity-uopz/<php>/uopz.so -d uopz.exit=0`
   to the PHP command line that starts the server (the systemd unit's
   `ExecStart`).

3. **Verify**: the server log has no line
   `compat: mode uopz was requested but the uopz extension is not loaded`.
   A script can check `Q_WebServer_Compat::mode()` (`uopz`) and
   `Q_WebServer_Compat::wrapperInstalled()` (`false`). Then check a login, a
   page that ends with `exit` and a 404.

4. **Roll back**: remove the setting (or set `wrapper`) and the `-d extension`
   arguments, and restart. Nothing else changed.

If uopz mode is asked for but the extension is not loaded, the server logs
that warning and uses the wrapper, so a missing `.so` never breaks a site.

## Tests

`tests/unit-compat-uopz-mode.php` starts a server with two persistent workers in
uopz mode and asserts, from code in an included file: `header()`,
`setcookie()`, `http_response_code()`, `session_start()` with the session kept
across requests, `exit`, `die("msg")` and `exit(3)` ending the request and never
the worker, and that the wrapper is not registered. It then starts a server
that asks for uopz without the extension and asserts the warning, the fallback
and the same cases. It is skipped when no `uopz.so` is found
(`VELOCITY_UOPZ_SO`, else `/opt/exponential-velocity-uopz/<php>/uopz.so`).

## Measured

2026-12-02, cluster (18 cores, load average about 43 from other work), a copy of
an Exponential 6.0.15 test site on tmpfs (SQLite), 4 persistent workers,
`ab -c 8` for 30 s per run, wrapper mode then uopz mode back to back, CPU from
`/proc` for the instance's process tree:

| Page | Mode | req/s | p50 | CPU per page |
|---|---|---|---|---|
| `/user/login` (full render, never view cached) | wrapper | 11.3 | 322 ms | 228 ms |
| | uopz | 12.1 | 336 ms | 219 ms (-4%) |
| `/` (front page, layouts, view cache) | wrapper | 6.6 | 579 ms | 370 ms |
| | uopz | 8.5 | 473 ms | 310 ms (-16%) |

Correctness was the same in both modes: front page and a content page 200 with
the same body, a 404 for a missing page, and `/ezjscore/call/ezjsc::time` (which
ends with exit) 200 with its answer and the worker still serving. The loaded
node makes the absolute numbers noisy; the CPU per page is the steadier figure.

### Real traffic, replayed (2026-12-02)

Method: the last 2,000 GET page requests from the busiest Exponential instance's
access log on cluster (no POST, no admin or user URLs, no static files, no
probes or health checks; 1,245 unique paths), mapped by hash onto the test
site's own 57 page URLs so that a path that repeats in the log repeats in the
replay. A copy of the SQLite test site on tmpfs, 4 persistent workers, the
production instance's PHP settings (opcache on, 512 MB) without its Redis
session store. Every URL rendered once to warm up, then concurrency 8 for 120 s
in wrapper mode and 120 s in uopz mode, back to back. CPU from `/proc` for the
instance's process tree, PSS from `smaps_rollup` at the end of each window.

| | wrapper | uopz | change |
|---|---|---|---|
| requests in 120 s | 1,180 | 1,683 | |
| req/s | 9.79 | 13.90 | +42.0% |
| CPU per request | 214.0 ms | 188.5 ms | **-11.9%** |
| p50 | 331 ms | 268 ms | -18.9% |
| p95 | 3,004 ms | 1,882 ms | -37.4% |
| p99 | 4,948 ms | 2,730 ms | -44.8% |
| errors (5xx or connection) | 0 | 0 | |
| PSS of the instance | 590 MB | 285 MB | -51.6% (mostly the wrapper's transform cache) |
| node load average in the window | 60.4 | 64.7 | noisy; uopz ran under slightly more load |

Both modes answered the same statuses in the same share (200, and 403 for one
test-site URL).
