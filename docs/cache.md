## 🗃️ Response Cache

The server can keep the pages your PHP renders and answer the next request for
the same page itself, from memory or disk, without running PHP again. It decides
what to keep from the `Cache-Control` header your script sends, never caches a
response meant for one visitor, and can be told to forget everything at once by
touching a single file.

- [Turning it on](#turning-it-on)
- [What is kept](#what-is-kept)
- [How long](#how-long)
- [Where it is kept](#where-it-is-kept)
- [The generation marker](#the-generation-marker)
- [Settings reference](#settings-reference)
- [Response headers](#response-headers)

---

### Turning it on

The cache is off until it is enabled. Settings live under `Q.web.cache`:

```json
{ "Q": { "web": { "cache": {
  "enabled": true,
  "dir": "/var/cache/qbix/example.com"
} } } }
```

Then send a lifetime from the script:

```php
<?php
Q_Response::header('Cache-Control: public, max-age=300');
echo renderFeed();
```

The cache is consulted in the server process, before a worker is chosen, so a hit
costs no worker at all.

Only `enabled: true` turns it on. With nothing about the cache in any loaded
file, it is off: no page is kept, and nothing is written to `dir` or to
`files/cache/reverse`. With a [configuration directory](layout.md), the usual
place is a module that states it, `mods-available/cache.conf`:

```json
{ "Q": { "web": { "cache": { "enabled": true, "dir": "/var/cache/qbix/example.com" } } } }
```

`qbixctl enmod cache` turns it on at the next restart, and `qbixctl dismod
cache` turns it off again: with the module gone, nothing says `enabled`, and
the cache stays off. A module that sets only `dir` or `defaultTtl` does not
turn it on. The site's own file (`--config`) is read last, so
`enabled: false` there switches the cache off whatever a module says; a
setting saved in the control panel wins over all of them.

Before v0.0.4.39 the server's built-in default was `enabled: true`, although
this page said otherwise: a server with no cache setting cached every public
page into `files/cache/reverse`, and disabling the cache module did not stop
it. An installation that relied on that must now say `enabled: true`.

---

### What is kept

A response is stored only when all of these hold:

- the request is a `GET`, for a path that is not the server's own (`/Q/...` and `/.well-known/...` are never stored or served from the cache, whatever answered them);
- the status is `200`, or `404`/`410` when `negativeTtl` is set; an error is never stored;
- the request carries no `Authorization` header and none of the `skip.cookies`;
- the response sets no cookie;
- `Cache-Control` says neither `no-store` nor `private`.

A cached page is served only to a `GET` with no `Authorization` header and no
skip cookie that means a sign-in. A cookie of `skip.sessionCookies` is not such
a cookie: it says only that a session exists (an anonymous one stays in the
browser after a sign-out, or after a look at a sign-in form), so a request that
carries it alone is answered from the cache, unless its path contains one of
`skip.sessionPaths` (a basket, the user's own pages). Nothing is stored for it. A `HEAD` for a cached page is
answered from the same entry, over HTTP/1.1 and HTTP/2, with the headers the `GET`
gets -- its `Content-Length` and `Content-Encoding` included -- and no body; a
`HEAD` is never stored. Over HTTP/2 that is a single `HEADERS` frame carrying
`END_STREAM`. A skip cookie matches any cookie
whose name begins with it, so `PHPSESSID` also covers a name with a suffix added.

With `honorRequestNoCache` on, a request that says `Cache-Control: no-cache`
(or `Pragma: no-cache` without a `Cache-Control`) is not answered from either
cache: it goes to the application, as it would without this cache in front, and
the answer is stored again as a refresh would be. An application that logs or
inspects every request (intrusion detection, a security log) sees those requests
too. `max-age=0`, which a browser sends on an ordinary reload, is still answered
from the cache. Off by default, where only `refreshHeader` reads past the cache.

The key is the host, the path, the query string and the coding the stored body is
in: gzip for a client that accepts it, otherwise the body as rendered. A browser
that also offers `br` shares the gzip entry, since gzip is what the cache stores.
A coding refused with `q=0` (`gzip;q=0`) counts as not accepted, here and
everywhere else the server compresses.
Two query strings that differ only in order are two pages.

A client's own `Cache-Control: no-cache` does not bypass the cache, so a visitor
pressing reload cannot make the server render every page again. A cache warmer
that must render a page sends the refresh header (`x-cache-refresh` by default)
instead; the page is rendered and stored again.

---

### How long

The lifetime is `s-maxage`, else `max-age`, else `defaultTtl`. A lifetime of `0`
stores nothing, and `defaultTtl` is `0`, so by default only a response that states
a lifetime is kept.

When `staleWhileRevalidate` is set, a page that has just expired is still served,
marked `STALE`, for that many seconds; one request renders the new copy while the
others are answered from the old one, so a busy page never sends every visitor to
PHP at the same moment. Past that window the entry is removed. APCu keeps its copy
for the lifetime plus the window, so the stale answers come from memory too.

`404` and `410` answers are kept for `negativeTtl` seconds, whatever their
`Cache-Control` says, and only when it is set.

Every entry carries an `ETag`, the application's own when it sent one, so a
conditional request for a cached page is answered `304 Not Modified`.

---

### Where it is kept

Small entries are kept in APCu when it can be used, and every entry is written to
disk under `dir`, one file per page in a two-level directory:

```
<dir>/
  .generation            the generation marker
  ab/abcdef0123….json    one page: a line of metadata, then the body
```

The body is stored as it is sent: compressed with gzip when the client accepts it
and the type is worth compressing.

APCu is used only when it can hold entries in the server's process, which under
the CLI means `apc.enable_cli=1`; PHP's default is off. Loaded but disabled, it
would accept nothing and say nothing, so the server checks `apcu_enabled()` and
says at startup when the cache is on and APCu is not doing its part:

```
  cache: APCu is loaded but disabled in this process (apc.enable_cli is off), so cached pages are read from disk. Start PHP with -d apc.enable_cli=1, or set it in php.ini.
```

It also warns when `apc.use_request_time=1` (APCu would measure lifetimes from
the server's start, so entries expire early) and when `apcu.maxSize` is not
smaller than `apc.shm_size`. Setting `apcu.enabled` to `false` turns APCu off
without any warning.

In front of APCu the server can keep the hottest pages in its own memory, so a
hit costs neither an unserialise nor a copy out of shared memory. It is off until
`memory.maxEntries` is set:

```json
{ "Q": { "web": { "cache": { "memory": { "maxEntries": 1000, "maxBytes": 33554432 } } } } }
```

It holds only fresh copies of pages the stores below hold, least recently used
out first, within `maxEntries` pages and `maxBytes` of bodies, each body at most
`maxEntrySize`. Every hit from it still checks the page's expiry and the
generation marker, and the skip cookies, `Authorization` and the refresh header
still bypass it. Only the server process answers from it; a worker never serves
the copy it inherited. When application code in a worker calls `purge()` or
`clear()`, or a page is stored outside the server, a token in `.memory-epoch`
beside the entries changes, and the server empties its memory within a second --
the same delay as the generation marker.

What it saves depends on the size of the page. Measured on a 12-core host,
server CPU per cached hit: about the same for a 3 KB gzipped page (~0.19 ms
either way), about 12% less for a 44 KB one (0.23 → 0.20 ms) in most rounds --
a gain close to the noise of a busy shared host. Worth trying for large cached
pages under heavy traffic, measured on your own site; otherwise APCu alone is as
fast. A scheduled sweep removes expired files every
`sweep.every` seconds.

---

### The generation marker

The cache judges a page by what the application says about it. A template or a
stylesheet changed on disk is invisible to that, so a deploy needs a way to say
"all of it". Touching the generation marker says it:

```sh
touch /var/cache/qbix/example.com/.generation     # from a deploy script
qbixconsole cache:clear                           # the same, through the console
```

```php
Q_WebServer_Cache::bumpGeneration();              // the same, from PHP
```

Only the file's modification time counts; its content is never read. Every entry
stored at or before that time is treated as a miss: it is rendered again on its
next request and the old copy is removed then. Entries stored in the same second as
the touch count as older, which is the safe side.

Every process reads the marker by itself, at most once a second, so the workers and
any other server pointed at the same file see the new generation within a second.
No signal is sent and nothing reaches into APCu, which only the server's own
processes could clear. Nothing is deleted in bulk: a page that is never asked for
again stays on disk until the sweep removes it.

`cache:clear` touches `generationFile` when one is configured, otherwise
`.generation` in `--cache-dir` or `dir`, creating the directory when it is missing.

#### More than one marker: a cluster's shared purge state

`generationFiles` names further markers. Each counts like `generationFile`: the
generation is the newest modification time of them all, so touching any one of
them invalidates every entry stored before it.

```json
{ "Q": { "web": { "cache": {
  "generationFile":  "/srv/app/var/cache/httpcache/state.ser",
  "generationFiles": ["/mnt/shared/app-httpcache/state.ser"]
} } } }
```

This is for several servers that each keep their own response cache in front of
one application. The application purges its own state on the server where the
change was made; if it also writes every purge to a file all servers see (on a
shared disk), name that file here, and a purge made on any server empties this
server's copy of the page within a second. Without it, a page purged on another
server was still served here until this server's own marker moved.

Every marker is read through an open handle, not a bare `stat()`: on a network
disk (NFS) a `stat()` may be answered from the client's attribute cache for up
to a minute, while opening the file asks the file server. A marker this
process cannot open is judged by its `stat()`. `cache:clear` and
`bumpGeneration()` touch `generationFile` only.

Code can name markers too: `Q_WebServer_Cache::addGenerationSource($callback)`
registers a callback that is given `Q.web.cache` and returns a list of paths. It
is asked when the cache starts and then at most once a minute, so a file named
later (an application configured after the server started) is picked up without
a restart; a callback that throws names nothing and is logged once. The
Exponential Velocity distribution (`--distribution=vc`) registers one that reads
the shared purge state from Exponential's HTTP cache contract
(`httpcache.ini [HttpCacheSettings] SharedStateDir`, its `sharedDir`), so on an
Exponential cluster nothing has to be configured.

---

### From the control panel

The panel's **Cache** tab (`/Q/panel/(tab)/cache`) does all of this without
editing a file: switches for the cache, APCu and the memory layer, live hit
rate and memory figures, presets for the lifetimes, **Clear everything** (the
generation marker above), purging and warming a page, and a browser of the
stored pages. See the Cache tab in [dashboard.md](dashboard.md).

Settings saved there are kept in the panel store (`acl/panel.json`, key
`cache`, shaped like `Q.web.cache`) and **win over the configuration file**:
they are laid over `Q.web.cache` when the server starts, before the cache
reads it, and at once when saved. Only the ten settings the tab offers are
taken from there (`enabled`, `defaultTtl`, `staleWhileRevalidate`,
`negativeTtl`, `skip.cookies`, `apcu.enabled`, `apcu.maxSize`,
`memory.maxEntries`, `memory.maxBytes`, `minifyHtml`); a value that does not
pass the same checks as the tab's is ignored. To go back to the file's value,
save the setting as `null` through the API, or remove it from the `cache` key.

`purge()` now returns how many stored entries it removed, and takes an optional
second argument: `true` for a regular expression, `false` for an exact URL even
when it starts and ends with `/` (which the guess otherwise takes for a regex).

---

### Settings reference

Every setting, with its default. All are under `Q.web.cache`.

| Setting | Default | Meaning |
|---|---|---|
| `enabled` | `false` | Turn the response cache on. |
| `dir` | `<app>/files/cache/reverse` | Where entries and the marker are kept. |
| `defaultTtl` | `0` | Lifetime in seconds for a response that states none. `0` stores nothing. |
| `skip.cookies` | `["Q_sid", "PHPSESSID"]` | Cookie names, matched by prefix, that mark a request as personal. |
| `skip.sessionCookies` | `[]` | Of `skip.cookies`, the names that only say a session exists: the request is still served from the cache, but nothing is stored for it. Empty: every skip cookie bypasses. Exponential names its session cookie here and keeps `is_logged_in` a skip cookie. |
| `skip.sessionPaths` | `[]` | Path parts (matched anywhere in the path, case-insensitive) on which a session cookie bypasses the cache as a sign-in does. |
| `staleWhileRevalidate` | `0` | Seconds an expired page is still served while one request renders the new copy. |
| `revalidateLockSeconds` | `30` | After this long, a request rendering a stale page is presumed gone and another may take over. |
| `negativeTtl` | `0` | Seconds to keep `404` and `410` answers. `0` keeps none. |
| `refreshHeader` | `"x-cache-refresh"` | A request header that renders and stores the page again. |
| `honorRequestNoCache` | `false` | Send a request carrying `Cache-Control: no-cache` (or `Pragma: no-cache`) to the application instead of answering it from the cache; its answer is stored again. |
| `generationFile` | `<dir>/.generation` | The generation marker. |
| `generationFiles` | `[]` | Further markers, each like `generationFile`; the newest of them all is the generation. For a purge state several servers share. |
| `pauseFile` | `""` (none) | While this file exists, neither this cache nor the application's cache answers and nothing is stored: every request goes to the application (a maintenance window, a database being rebuilt). Checked on every lookup and store. |
| `apcu.enabled` | when APCu is usable | Keep small entries in APCu as well as on disk. Usable means `apcu_enabled()`, so `apc.enable_cli=1` under the CLI. `true` when it is not usable warns and stays off. |
| `apcu.maxSize` | `65536` | Largest body, in bytes, kept in APCu. |
| `memory.maxEntries` | `0` | Pages kept in the server's own memory in front of APCu. `0` turns the layer off. |
| `memory.maxBytes` | `33554432` | Most bytes of bodies kept in memory. |
| `memory.maxEntrySize` | `65536` | Largest body, in bytes, kept in memory. |
| `minifyHtml` | `false` | Minify HTML before it is stored. |
| `middleOut` | `false` | Compress stored bodies against a shared dictionary. |
| `fileMode` | `0666` less the umask | Mode of entry files. |
| `dirMode` | `0755` | Mode of cache directories. |
| `sweep.every` | `300` | Seconds between sweeps of expired files. `0` turns the sweep off. |
| `sweep.budget` | `2000` | Most files one sweep looks at. |
| `sweep.maxAge` | `0` | Also remove files older than this many seconds. `0` means no limit. |

---

### An application's own cache

This cache skips every request with a session cookie, because it cannot tell
one visitor from another. An application that keeps rendered pages itself,
keyed by who the visitor is, can be asked first, in the server process, so a
hit never wakes a worker — for signed-in visitors too:

```json
{ "Q": { "web": { "appCache": {
    "file":  "/path/to/app/lib/PageCache.php",
    "class": "PageCache",
    "dir":   "/path/to/app/var/page-cache"
} } } }
```

`class` needs a static `fromDir($dir)` that returns an object (or `null` when
the application has switched its cache off), whose `serve(array $request)`
returns `[status, headers, body]` for a hit and `null` otherwise. `$request`
holds `scheme`, `host`, `uri` (with the query), `method`, `cookies`,
`acceptEncoding` and `ifNoneMatch`. Only GET and HEAD are asked about. A HEAD is
asked as the GET it stands for (`method` is `GET`), so the answer states the
GET's length; the server then writes it without the body.

**What the file may load.** The file is loaded once, in the server process,
before the source transform is in place, and every worker inherits the classes
it compiled. A class it loads besides `class` therefore never gets the
transform in a worker: `header()`, `setcookie()`, `exit` and the other calls the
transform rewrites stay PHP's own, which do nothing under the CLI SAPI. Nothing
fails and nothing is logged; the headers simply never go out. (It happened:
Exponential's cache class started loading the kernel's file helpers, and for
two weeks every download on the server went out as `text/html`.)

So the server records every file and class that loading `file` brings in
besides `class` (engine files are not counted). One the transform would change
is logged at start as a warning naming the file and its classes, and shown on
the control panel's Cache tab; one the transform would leave as it is is only
listed on that tab, as information. Two settings go with it:

| Key | Default | Meaning |
|---|---|---|
| `allow` | `[]` | Class names, or file paths, the file may load without being reported. |
| `strict` | `false` | `true` refuses to start when the file loads a class that needs the transform. |

The fix for a warning is in the application: load the class lazily, from the
method that needs it, or answer without it (check `class_exists($name, false)`
and fall back) — not `allow`, unless the class really never needs the transform.

A new object is made for every request, so a purge or a switched-off cache is
seen at once. A class that throws is logged and not asked for ten seconds.
This is independent of `Q.web.cache.enabled`. Exponential's role-aware HTTP
cache is configured this way by `exp:velocity` when it is enabled.

**Which answers first.** A request with a sign-in cookie (one of
`Q.web.cache.skip.cookies` that is not in `skip.sessionCookies`), a session
cookie on one of `skip.sessionPaths`, or credentials goes to the application's cache
only — this cache would skip it anyway. Any other request is answered by this
cache first, the faster of the two, and the application's cache is asked when
it misses; its answer is then kept here too, under this cache's own rules (the
response's `Cache-Control`), unless it is compressed with a coding other than the one this cache would store for that request (gzip for a client that accepts it, otherwise none).

Because this cache now answers those requests first, it has to hear of the
application's purges: point `Q.web.cache.generationFile` at a file that every
purge rewrites (Exponential's `exp:velocity` uses the HTTP cache's state file),
or pages this cache kept stay until their own lifetime runs out.

### Response headers

| Header | When |
|---|---|
| `X-Cache: HIT` | Served from the cache. |
| `X-Cache: STALE` | Served from an expired copy while a new one is rendered. |
| `Age` | Seconds since the entry was stored, on every cached answer. |
| `ETag` | On every stored page; the application's own when it sent one. |

`/Q/health` reports the cache under `cache`, read at most once a second:

| Key | Meaning |
|---|---|
| `hits`, `misses`, `hitRate` | Since the server started. |
| `stale` | Hits answered with an expired copy while it was rendered again. |
| `hitsFrom.index` | Conditional requests answered `304` from the validator index, without the page. |
| `hitsFrom.memory`, `hitsFrom.apcu`, `hitsFrom.disk` | Where the other hits were read from. Mostly `disk` with APCu enabled means it is not doing its part. |
| `memory` | The in-process layer: `enabled`, `entries`, `bytes`, `maxEntries`, `maxBytes`, `evictions`. |
| `apcu.enabled` | Whether APCu is in use, after the checks under [Where it is kept](#where-it-is-kept). |
| `apcu.warnings` | What those checks found, as said at startup. |
| `apcu.storeFailures` | Stores APCu refused: a full segment, or APCu unusable. |
| `apcu.memory` | `size`, `available` (bytes) and `usedPercent` of the shared segment. Only while APCu is in use. |
| `apcu.entries`, `apcu.expunges` | Entries held, and times APCu emptied a full segment. Only while APCu is in use. |

See [headers.md](headers.md) for what your PHP can send to steer caching.

The opcode cache, caches written during a fault, and other lessons: [lessons.md](lessons.md), [time-consuming-lessons.md](time-consuming-lessons.md).

---
[← Back to README](../README.md)
