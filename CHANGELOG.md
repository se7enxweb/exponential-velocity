# Changelog

Every change worth a reader's time, newest first. A published release links
here, so this file is where a release note goes — not into the release note
itself, where it would be written once and never found again.

## How this is kept

**A tag is permanent, so both the tag and the release are deliberate.**

This repository is a Composer package, and Packagist reads every tag. It
currently knows 43 versions — including `v0.0.4.26`, which has no GitHub
release at all. Publishing nothing did not make that version number free; it
made it a version of this package that exists, forever, describing itself with
whatever the tree held at the time.

A tag therefore cannot be withdrawn, moved or re-cut. Packagist caches the
version it found on first read, so a "corrected" tag yields two different
packages wearing one version number, which is worse than the original mistake
and impossible to diagnose from outside. **The only correct response to a bad
version is to publish the next one** and say plainly in its notes what was
wrong with the one before.

So the rule is not "tag freely, release rarely" — it is *accumulate* freely and
tag rarely. Work lands on the branch as ordinary commits and collects under
`## Unreleased`. A tag is made when that accumulation is worth a version
number.

The workflow adds the second half: **it publishes a release only for a tag that
has a section in this file.** Writing the section is the act of deciding to
release, which is why a version and its notes can no longer describe different
things. A tag without a section still builds and tests — useful for proving a
commit before it is released — but it is still a permanent Packagist version,
so it is not free either.

At release time:

1. Check what is already published. Never guess the next number:
   ```bash
   git fetch --tags
   git tag -l 'v*' --sort=version:refname | tail -5   # never plain `tail -1`
   gh release list --limit 10
   ```
   A lexical sort puts `0.0.4.10` *before* `0.0.4.8`, and a tag can exist with
   no release, so check both lists.
2. Confirm the tree is clean, the suite passes, and the committed phar matches
   its sources.
3. Move everything under `## Unreleased` into a new `## vX.Y.Z.N` heading.
4. Write the one-line summary on that heading. It becomes the release title.
5. Rebuild the phar stamped with the version being cut. It is built before
   the tag exists, so without this it names the previous release:
   ```bash
   QBIX_SHIP_VERSION=vX.Y.Z.N php -d phar.readonly=0 build-phar.php
   ```
6. Commit, then tag that commit.

Only the last position increments: `0.0.5.9` → `0.0.5.10` → `0.0.5.11`, never
`0.0.6.0`. The last position is an integer and keeps counting; moving anything
above it is a decision about what the release *means*, not a consequence of
reaching nine.

Entries use the same four prefixes as commit messages — `Added`, `Fixed`,
`Updated`, `Removed` — so a section can be assembled from `git log` and then
edited down to what a reader actually needs.

---

## Unreleased

- **Fixed:** a file the server refuses to send (an extension that is not listed, or a link that leads outside the
  site's folder) is answered 403 without the PHP warning "Undefined variable $path" in the log. An application's own
  `errors/403.php` gets the path the request named in `$_path`, as it does for every other 403.

## v0.0.5.4 — pages of front controllers that return the application, and no more 502 at every second POST

`composer update` is enough: a requirement of `~0.0.5.0` covers this version. No setting has to be changed.

### Fixed

- **A front controller that returns the application is run for every request.** Where it includes a file such as
  `vendor/autoload_runtime.php`, which loads the autoloader, calls the returned closure and exits, every page was an
  empty 200: the server had loaded the project's autoloader at its start, and a persistent worker had run the file for
  an earlier request, so `require_once` skipped it. For such entry scripts "once" now means once per request, as with
  PHP-FPM; nothing changes for any other script. With 0.0.5.3 and older, use `--project-root=none` together with
  `Q.webserver.forkPerRequest`. See [docs/compatibility.md](docs/compatibility.md).
- Such an application reads the project's `.env` files itself: what the server had read from `.env` no longer wins over
  `.env.local` and the others. A variable the server process was given wins over all of them, also where `variables_order`
  leaves `$_ENV` empty, as with PHP-FPM where it hands its environment on (`clear_env = no`, or `env[...]` lines).
- **A worker clears all request variables between two requests**, also those a script has set in `$_SERVER`, whatever
  their names begin with. The server sets its own anew for each request, as before.
- **Every second POST could end with a 502** in persistent workers, with 0.0.5.3 and older. It happened where a script
  loads a Composer autoloader with `require` (not `require_once`) that the server has not loaded itself: a second
  `vendor` directory, or a project started with `--project-root=none`. The worker stopped with "Cannot redeclare class
  Composer\Autoload\ComposerStaticInit..." at every second request; a GET was run again on another worker and only took
  longer. The loader is now kept, and registered again when a script has unregistered it.
- An entry script that returned an object while nothing was printed leaves a line in the log.
- With `opcache.file_cache` set, the entry of a file whose transform is new is dropped, and only that. Compiles of an
  older version's transform were used on, so a changed rule had no effect.

### Updated

- The first start after this update transforms the project's files anew, as after every change of the transform's rules,
  and takes longer than the starts that follow.

## v0.0.5.3 — persistent workers spend less time checking files, above all with open_basedir

`composer update` is enough: a requirement of `~0.0.5.0` covers this version. No setting has to be changed.

### Fixed

- **A persistent worker looks at the files it has served once per request, not twice, and in one go.** With
  `opcache.revalidate_freq` above 0 it checks before each request whether another process changed one of them. It did
  so again as the request ended, and with `open_basedir` set each single check exchanged the file wrapper twice and left
  a resource behind for the life of the worker. A changed file is still noticed by the next request.

  Measured with 4 workers, 331 PHP files, `open_basedir` set, `opcache.revalidate_freq` 60 and `Q.compat.statTtl` 0, in
  10 alternating rounds of 200 requests: 131 ms of CPU per request instead of 320 (109-152 against 303-337). The page
  consisted of file accesses only; real pages gain less, and without `open_basedir` the gain was not measured.

  The check itself now leaves one resource per request behind, about 130 bytes, whatever the number of files. The
  includes and file time questions of a page still leave some with `open_basedir`: about 10 KB per request on the page
  above, against 60 KB before, until a worker is replaced after `Q.webserver.maxRequests` (1000) requests.

## v0.0.5.2 — repeated requests for static files get the right answer, and changed links are noticed

`composer update` is enough: a requirement of `~0.0.5.0` covers this version. No setting has to be changed.

### Fixed

- **A 304 says the same about keeping a file as its 200.** For files on the `Q.web.static.revalidate` list, such as
  `sw.js`, it carried the `Cache-Control` of all other files. With a long `Q.web.static.maxAge`, a browser or cache that
  had asked again kept them for that long. Caches in front of the server may still hold such files: clear them there
  once after the update.
- **A symbolic link that leads elsewhere is noticed.** A static file reached through a link, or through a folder on the
  way that is one (`current` -> `releases/...`), was served from the former target until the server restarted, as long as
  that file was still there. The link is now followed anew as often as files are looked at for changes
  (`Q.webserver.fileCache.checkInterval`, one second).
- **A refused listening socket is explained.** When the system refuses to create it at all, PHP reports "Success", and the
  server printed just that. It now names the usual reason, the seccomp profile of the container. Known case: 32-bit x86
  images with glibc under Docker 29.4.2; Docker 29.4.3 corrects it.

### Added

- **Unchanged static files over HTTP/2 are answered 304;** they were sent again in full. One comparison now serves files,
  images and stored pages over HTTP/1.1 and HTTP/2: `If-None-Match` with several tags, weak ones and `*`, and
  `If-Modified-Since` only without it.

### Updated

- The Platforms workflow runs `linux/386` with the corrected profile of Docker 29.4.3, and the job counts from now on.

## v0.0.5.1 — large uploads and large answers go through files instead of memory

`composer update` is enough: a requirement of `~0.0.5.0` covers this version.

### Changed

- **Request bodies over 1 MB go to files on the disk while they arrive.** Uploads are no longer limited by PHP's
  `memory_limit`, only by `post_max_size`, `Q.webserver.postMaxSize` and the disk. The files are in PHP's
  `upload_tmp_dir` or the system's temporary directory (`Q.webserver.body.dir`), at most 10 GB together
  (`Q.webserver.body.totalDisk`), and 512 MB of that disk stay free (`Q.webserver.body.keepFree`). **Is your temporary
  directory in memory (tmpfs) or small? Set `Q.webserver.body.dir` to a directory on a disk before you upgrade.**
- **Without fork (Windows), the pages of `handlers/` run in the workers,** as PHP scripts do, and no longer in the server's
  own process. A slow one holds up nobody, and globals and static properties do not reach the next visitor.
- **A script that prints more than 1 MB without a buffer of its own and then reads it back** with `ob_get_contents()` or
  `ob_get_length()` gets only the rest. With `ob_start()` of its own nothing changes.

### Added

- **Large answers of a script go to the client from a file.** An answer over 4 MB leaves the worker as soon as the script
  is done, and a slow client no longer keeps it in the server's memory. That holds over HTTP/1.1 and HTTP/2, and for
  scripts of `Q.webserver.cgi.patterns` and `Q.webserver.freshProcess.scripts` too.
- **`php-cgi`, scripts in a process of their own and hosts of `Q.webserver.upstreams` read large bodies from the file.**
- **Each site can have its own list of what is sent as a file:** `Q.webserver.hosts.<host>.publicPaths`. Any other file goes
  to the site's front controller, as though it were not there. Without the list nothing changes. A list with a pattern that
  is not valid keeps the server from starting; `qbixctl configtest` finds it before.

### Fixed

- **A line of a password file with a further colon after the hash** (`name:hash:` or `name:hash:comment`) signs its user
  in, as it does in Apache. The rest of the line was taken as part of the hash, so the right password was refused.
- **`/local/logs/`,** where the server writes its own access and error logs, answers 403 like the other internal folders,
  also for a site folder inside another one.
- **A very large answer of a script no longer ends the server.** In 0.0.5.0 the server holds the whole answer in its own
  memory while it comes in. One of about half the server's `memory_limit`, or several large ones at once, could end it, and
  with it every open connection. Such answers go through a file now.
- **A static file that is replaced while the server runs is sent as it is now.** For up to ten seconds a new file over 1 MB
  went out with the length and the `ETag` of the old one, so a longer one arrived cut. A smaller file is kept in memory and
  compared with the disk once a second (`Q.webserver.fileCache.checkInterval`); a change in the same second as the one
  before it was not noticed at all. Earlier versions do both too.
- **Large files over HTTP/2 are read as the visitor takes them,** as over HTTP/1.1, not as a whole into the server's memory:
  files over 1 MB, or over 5 MB where a smaller one is compressed. HTTP/2 is off unless `Q.web.http2.enabled` is set.
- **Many downloads over one HTTP/2 connection keep their speed.** With a hundred at once the server sent ever smaller pieces,
  in the end of some twenty bytes, and had a processor busy with it.
- **Over HTTP/2, a script matched by `Q.webserver.cgi.patterns` runs through php-cgi,** as over HTTP/1.1. It ran in a
  worker before.
- **Without `pcntl`, a php-cgi script is ended at its time limit there too.** The visitor was answered in time, but on Linux
  the script itself ran on to its own end.
- **A reused worker puts PHP's settings back after each request:** the level of errors, the time zone, the locale, the
  umask, the character set, libxml's errors and `$_ENV`. They stayed as one script had set them, for the next one. Does your
  application set one of them in a file it includes once only? Set it on each request, or in `php.ini`.
- **A worker that has ended no longer stays in the process list now and then** as a "defunct" process
  until the next worker was started.
- **`header()`, `setcookie()` and `exit` work in handlers loaded by `Q.handlers.preload`.** Where there is fork, a header or
  cookie set with PHP's own functions was lost.
- **A form whose fields do not fit into the memory of a worker is answered 413** instead of ending the worker.
- **Answers to `HEAD` and answers with status 204 or 304 have no body and no wrong length,** also from php-cgi. A script
  that states its own `Content-Length` no longer has it sent twice when it spells the name another way.
- **A script of `Q.webserver.cgi.patterns` whose visitor has left no longer runs on for nobody.** One that still waits for
  its turn is dropped, one that runs ends at its next output, unless it called `ignore_user_abort(true)`. With
  `output_buffering` that is when PHP's buffer is full or is sent. A client that closes only its sending side counts as
  gone too.
- **A server at its limit for open files (`ulimit -n`) goes on answering.** It kept a whole processor busy without
  accepting anybody, and the requests it had accepted were not answered. Now it refuses further connections while an
  eighth of the limit is left, with 503 or, over HTTPS, by closing them, and says so in the log.
- **`Q.webserver.maxConnections` holds for new HTTPS connections too.**

## v0.0.5.0 — php-cgi scripts and large downloads no longer hold up other requests, and `--app` works again

**Does your own `composer.json` name this package?** Change the requirement to `~0.0.5.0`. One such as `~0.0.4.101` ends
before 0.0.5.0, so Composer stays on the last 0.0.4 release and does not say that there is a newer one:

```bash
composer require "se7enxweb/exponential-velocity:~0.0.5.0"
```

**Does Exponential bring it along** (through `se7enxweb/exponential-php-floor`)? Then `composer update` is enough. It
takes floor 1.1.21, 1.2.20 or 1.3.22, the one for your PHP, and with it this version.

This release starts the 0.0.5 line; the next ones are 0.0.5.1, 0.0.5.2 and so on. Existing settings, commands and paths
keep their names.

### Changed

Read these before you upgrade. The first three concern servers that run scripts through php-cgi
(`Q.webserver.cgi.patterns`), the others every server:

- **A script is stopped after 30 seconds** (where PHP can fork; see Known limits). That limit was in the settings
  before, but it was not kept. A script that needs longer needs a higher `Q.webserver.cgi.timeout`, or `0` for no limit.
- **At most 16 of these scripts run at once** (`Q.webserver.cgi.processes`).
- **A script no longer sees `HTTP_PROXY`, `HTTP_CONTENT_TYPE` and `HTTP_CONTENT_LENGTH`.** Type and length are in
  `CONTENT_TYPE` and `CONTENT_LENGTH`.
- **All request bodies the server is receiving or holding count against one total:** `Q.webserver.body.totalMemory`, by
  default a quarter of PHP's `memory_limit` (256 MB without one). Three quarters of that is for bodies over 64 KB. A
  larger upload than this share is answered 413, and one there is no room for at the moment 503 with `Retry-After`. With
  `memory_limit` at 1 GB the largest upload is therefore 192 MB, at 128 MB it is 24 MB. **Do your visitors upload larger
  files? Raise `memory_limit`, or `totalMemory` with it, before you upgrade.** `post_max_size` and
  `Q.webserver.postMaxSize` hold as before.
- **A slow sender has a time.** After 30 seconds of silence (`Q.webserver.timeout.read`), or in all after 300 seconds
  (`Q.webserver.timeout.body`) and one second more for each 32 KB received (`Q.webserver.body.minRate`), the answer is 408.
- **`Transfer-Encoding` other than `chunked` is answered 501,** and in an HTTP/1.0 request 400.
- **At most 64 handler pages (`Q.routes`, `fallback.handler`) run at once,** each in its process
  (`Q.webserver.maxProcesses`, `0` for no limit). Further requests wait, up to 512 of them (`Q.webserver.maxWaiting`)
  and for 10 seconds (`Q.webserver.waitTimeout`); then the answer is 503 with `Retry-After`. Requests for php-cgi wait
  in the same way.
- **`validate.php` and `response.php` of a page of `Q.routes` or `fallback.handler` always run,** as docs/routing.md
  says, also without `Q.handlers.preload`. Do you use such pages? Look at what your `validate.php` files check before
  you upgrade. A `validate.php` that sets a status of 300 or more or a `Location`, or returns `false`, ends the request.
  The answers of pages with a `validate.php`, or with a hook on one of their events, are not kept in the response cache.
- **Such a page without any handler is answered 404,** and one without a handler for the method 405.
- **With a list in `Q.webserver.sockets.events`, a WebSocket message runs only the events in it.** Entries for `_connect`
  and `_disconnect` alone are not a list. Does your site list some of its events only? Add the others.
- **Without a list, an event runs the handler of its name, except those there for something else:** hooks, scheduled
  tasks, pages, rooms, `handlersUsingRemote`, `connect.php`, `disconnect.php` and the folder `Q/`. The log names each
  once. docs/websocket.md has the rules, and recommends the list.
- **In a room, `init`, `join`, `leave`, `tick`, `destroy` and `shutdown` come from the server only,** and so does every
  event whose name begins with `_`. Does your client send one of them inside a room? Give it another name, for example
  `enter`.
- **A namespace's `connect.php` decides who may send its events,** as docs/websocket.md says. By returning `false` it
  refuses; what the client sends with the connection is in `$data`. A client without Socket.IO has no namespaces: events
  beside a `connect.php` do not run for it.
- **An event's name is a text of at most 128 characters,** and a message has at most 64 levels.
- **Handlers of WebSocket events and of a task started in the panel run as the worker user,** as scripts and scheduled
  tasks do, where the server is started as root.

### Fixed

- **`exit` in a handler of a page ends the page** with what it printed and its status, not with 500, and without fork
  (Windows) not the server. A handler's file that does not define its function is named in the log, and the message of an
  exception goes there, not to the visitor.
- **Without fork (Windows), a page of a handler no longer has headers, cookies, the session, errors or PHP settings of
  the page before it.** Your own globals and static properties keep their values there: see docs/routing.md.
- **With `--app`, `http_response_code()` sets and tells the status,** as a status in `header()` does. The first ended the
  request with 500, and of several only the first counted.
- **A client that reads slowly no longer holds up the others.** Over HTTP/1.1 the server waited until such a client had
  taken an answer, once the answer was larger than what its connection takes at once (from a few hundred KB, depending on
  the system). Now the rest waits for that client alone, for scripts' answers, files and the server's own pages, over
  HTTP and HTTPS. Of one answer at most 4 MB wait in memory, of all together at most 64 MB or an eighth of
  `memory_limit`; the rest waits in temporary files. A client that takes nothing for 60 seconds
  (`Q.webserver.timeout.send`, new) is let go.
- **Large uploads need far less memory and hold up other requests less.** A body is handed to the worker as it is, not
  as escaped text, and is not copied again with every piece that arrives. Many at once are answered 503 instead of
  taking the server past its memory limit. A quarter of the total is kept for small bodies, so a form is taken while
  large uploads fill the rest.
- **A request with any method may have a body.** `Content-Length` and `Transfer-Encoding` say whether one follows, for
  `GET`, `DELETE` and `LOCK` as for `POST`, and the script is given it.
- **A worker that ends in the middle of a request is answered 502** instead of a closed connection.
- **`--app` starts again with a current Qbix Platform**, whose event loop class has no name to show in the start banner. The
  server's signed identity works there too. The automatic check of this mode now fails when something in it does.
- **A script run through php-cgi (`Q.webserver.cgi.patterns`) no longer holds up other requests, and its time limit is
  kept.** The server waited for the script itself, and past `Q.webserver.cgi.timeout` it went on waiting. Each such
  request now has a process of its own, at most `Q.webserver.cgi.processes` (16) of them running a script at once. At
  the limit the visitor is answered 504, and the script and the programs it started get SIGTERM and, a second later,
  SIGKILL. Without `pcntl` or `posix` (Windows, for example) the server still waits for the script, up to the limit; see
  Known limits.
- **A task of your own under `Q.scheduler` no longer leaves a process behind with every run.** This happened when the
  server was started from its PHP files, not from the archive: the process did not end after the task, went on as a
  second server and ran the task as well, so their number doubled with every run. The server's own files keep PHP's
  `exit` now, and every process it starts beside its event loop ends when its work is done, whatever happens in it.
- **A static file over 1 MB is sent by the server itself,** as its reader takes it, and no longer by a process of its
  own for each download. The connection stays open for the next request, and counts for `Q.webserver.maxConnections`
  until the answer has left. That now holds for every answer over HTTP/1.1.
- **A handler page that runs longer than `Q.webserver.requestTimeout` is answered 504** instead of a closed connection.
  Its status, size and time are in the access log.
- **Such a script may write before it has read its input, or never read it.** Input and output are passed on together.
- **Request headers become CGI variables as RFC 3875 names them, on every path that runs PHP.** `Proxy` is not passed on
  as `HTTP_PROXY`, and a header with an underscore in its name no longer replaces the one with a dash. A php-cgi script
  gets `CONTENT_TYPE` and `CONTENT_LENGTH` without `HTTP_` copies, the length being that of the body it is given.

### Known limits

- **Over HTTP/2, a script matched by `Q.webserver.cgi.patterns` runs in a worker, not through php-cgi.** Behind a proxy that
  talks HTTP/1.1 to the server, as nginx does, this makes no difference. HTTP/2 is off unless
  `Q.web.http2.enabled` is set. It will be corrected in 0.0.5.1.
- **On Linux without `pcntl`, a php-cgi script may run on past its limit.** The visitor is answered 504 at the limit and
  the server goes on, but the script itself may run to its own end. It will be corrected in 0.0.5.1. We have not tested
  this on Windows.
- **Where PHP can neither fork nor start processes (`proc_open` is disabled), the server runs no PHP scripts.** It serves
  files and the pages of `handlers/` only. This was so before.

## v0.0.4.101 — rules for folders and the server's own addresses hold for every way of asking

**Who should update: everyone, and soon if one of these is true.** Visitors reach the server without a proxy in front.
A site has a password or a closed folder (`access.auth`, `access.deny`). `Q.internal.secret` is not set. The panel
still has its first password. The server runs on PHP 8.0. A site came from Apache with rules in a `.htaccess` file.

A folder's password and its refusals now hold however an address is written and whichever host name it is asked under.
The server's own addresses under `/Q/` answer visitors only where they are meant for visitors.

**What needs a sign-in now, from anywhere but the machine itself** (the dashboard token or a panel session):
`/Q/docs`, `/Q/trust`, `/Q/cluster/status`, `/Q/api/images/zip`, and any address of an application below `/Q/`. The
panel's first password works only on the machine itself. An event sent by another server needs the shared secret.

**Rules in a `.htaccess` file are not applied, and never were**, although our pages said that rewrite rules work. That
includes rules that block a folder or ask for a password. The pages are corrected and show the settings to use instead
([docs/migrate-apache.md](docs/migrate-apache.md#the-three-common-cases)); the start now names the sites concerned.

**On PHP 8.0, choose the panel's password again after the update.** It could be lost when several settings were saved at
once, and the first password then applied again.

### Added

- **The start names each site whose `.htaccess` has rules the settings do not have**, one line per site, with their
  number. The server does not read the file; the settings that take its place are in
  [docs/migrate-apache.md](docs/migrate-apache.md).
- **Documentation of password protection** ([docs/password-protection.md](docs/password-protection.md)), and Velocity in
  short ([docs/facts.md](docs/facts.md)).
- **A file the warm-up loaded and that changes afterwards is logged as "warm-up stale".** The warm-up script names
  such files with `Q_WebServer_WarmupStamp::watch($file, $label)` (a generated class map, a compiled settings array);
  the parent checks them every ten seconds, at the cost of one stat per file, and logs each change once per new
  content, naming the file and saying that a restart is needed. Nothing is reloaded. Exponential's warm-up watches its
  class override array.

### Changed

Read these before you upgrade:

- **The panel's default key works only from the server itself**, or with the dashboard token, until a password is
  chosen. To set a server up from outside, choose the password on it first (`qbixctl panel:password --root=<document
  root>`). `Q.panel.defaultLocalOnly: false` accepts the default from anywhere.
- **"This machine" means a program on the machine, not a visitor who comes through a proxy on it.** A request that
  carries a forwarding header or asks for a site's host name needs the dashboard token or a panel session. A monitor
  on the machine that asks for `/Q/metrics` asks for `127.0.0.1` or `localhost`. `Q.dashboard.local: false` asks
  this machine for a credential too. Set it when a proxy on the machine sends no `X-Forwarded-For`; a server that
  listens on a loopback address and has no `Q.dashboard.local` says so when it starts.
- **Addresses under `/Q/` answer an administrator, except those meant for visitors** (`docs/dashboard.md`, "Who can
  reach the other addresses"). `/Q/docs`, `/Q/trust`, `/Q/cluster/status` and `/Q/api/images/zip` are among those
  that now need a credential from outside, and so does a route of an application below `/Q/`.
  `Q.webserver.builtin.visitors` opens an address.
- **`/.well-known/openapi.json` and `/.well-known/mcp.json` stay public** and name the handlers of the application.
  `Q.webserver.builtin.visitors` with `false` for each of them closes it for visitors.
- **An event sent to `/Q/event` is signed, carries its time and names a handler of the application.** Set the same
  `Q.internal.secret` on servers that send each other events. Without one, only the machine itself can send an event.
  An event is taken for five minutes (`Q.internal.maxAge`), so the servers' clocks have to agree, and once: by all
  servers on one port together (`Q.webserver.instances`), also across a reload. The ids are kept in the system's
  temporary directory, or in `Q.internal.seenDir`. Servers on different machines each take a message once.
- **One path for the rules and for the file that is served.** A "+" in an address is a plus, as in Apache. A request
  target that does not begin with "/" is answered 400, apart from `http://host/path` and `OPTIONS *`; one with "#" too.
- **A host name without an entry in `Q.webserver.hosts` follows the access rules of the site whose folder holds the
  file.** A check by address on a site that has a password for everything gets 401; `/Q/health` is not affected.
- **A changed password file counts at once.**
- **Resized and converted images are kept per site.** They are made anew once.

### Fixed

- **PHP 8.0: settings saved in the panel by two workers at once are all kept.** PHP 8.0 remembers the last file it
  looked at, also after another process has replaced it, so a worker could take the panel's file for unreadable and
  write a new one without the password and the settings.

## v0.0.4.100 — a worker whose database connection was cut is replaced instead of failing every request

2026-12-24

### Fixed

- **A worker whose database connection was cut failed every request it served until the server was restarted.**
  Under an overloaded database the server ended the connections persistent workers kept; each such worker then failed
  on the dead handle ("no connection to the server", "MySQL server has gone away") in every request it was given, while
  the others went on, and on a small pool the 500s tripped the host's fallback. A worker whose uncaught exception (or
  one before it) says a connection is gone is now replaced right after that answer (on by default). With
  `Q.webserver.recycleAfterErrors` set (off by default), a worker that answers that many server errors in a row, 503
  aside, is replaced too. The fresh worker holds no connection and opens its own. Settings
  `Q.webserver.connectionLost.recycle` and `.patterns`; docs `docs/reset.md` ("A worker whose connection broke is
  replaced"); test `tests/unit-worker-connection-lost-recycles.php`.

## v0.0.4.99 — the release carries its static binaries again

2026-12-23

The server itself is unchanged from v0.0.4.98. v0.0.4.97 and v0.0.4.98 were published without their static binaries:
a download from musl.libc.org timed out on four Linux builds and the release job was skipped. Their tags and pages
stay as they are; this release is the one to take the binaries from.

### Fixed

- **Static Linux builds no longer depend on musl.libc.org being reachable.** spc's doctor stopped at the musl-wrapper
  check, whose fix downloads from that host, before it installed the musl toolchain and spc's own pkg-config. The
  build now skips that check (the wrapper is a dynamic musl a static build does not use) and installs the toolchain
  and pkg-config directly, with retries, stopping with a clear error if they are still missing.
- **The Windows check takes the newest release that carries the static binary**, and warns when that is not the
  latest one, instead of failing on every push when the latest release has none.

## v0.0.4.98 — the event loop no longer spins past 1023 descriptors; queued requests whose client left are dropped

2026-12-22

### Fixed

- **A server holding more than about a thousand connections stopped serving and spun at 100% CPU.** The built-in
  event loop uses `stream_select()`, which is select(2): it takes descriptors below FD_SETSIZE (1024) only, and given
  one at or above it PHP fails the whole call at once. The loop went straight round to the same call, so a single
  watched descriptor past 1023 meant no connection was accepted again (the listen queue filled), no worker's answer
  was read (the workers sat idle) and only the timers ran -- on one site under a crawler for six days. Such streams are
  now left out of the select and looked at directly every 10 ms (a peek and an end-of-file check), with one line on
  stderr the first time.
- **Requests waiting for a worker are dropped when their client has hung up, and the queue is bounded.** The queue
  kept every waiting client's connection open and handed each request to a worker in turn, whoever was still there.
  Under a crawler asking for slow pages faster than they could be rendered, and giving up on most of them, the workers
  spent their time on pages nobody would receive while the queue -- and the descriptors it held -- grew without limit.
  A queued request whose client has gone is now closed (logged 499) when it reaches the front and every 2 seconds;
  past `Q.webserver.maxQueue` (default 256) a request is answered 503 with `Retry-After` at once.

## v0.0.4.97 — setcookie() returns true, as PHP's does

2026-12-16

### Fixed

- **setcookie() and setrawcookie() returned nothing.** A script that checks
  the result took every cookie for a failure, although the cookie was sent.
  Exponential Basic writes `setcookie(...) or print("Error: could not set
  cookie.")`, so every page that started a session showed that error behind
  Velocity. Both now return true once the cookie is queued and false when
  the headers have already gone out, as PHP's do. Test:
  `tests/unit-setcookie-return.php`.

### Added

- A test that a static file written after a worker first asked for it is
  served.

## v0.0.4.96 — the server's own classes come from its own files (v0.0.4.95 answered 500 on sites carrying an older copy)

2026-12-13

### Fixed

- **v0.0.4.95 answered 500 to every request on a site that carries its own,
  older copy of this engine in `vendor/`. Do not run v0.0.4.95.** An
  Exponential installation requires the engine package, and its Composer
  autoloader maps every `Q_WebServer_*` class to that copy. Composer puts
  itself in front of every other autoloader, and the warm-up loads it in the
  server process, so any server class not loaded by then came from the
  site's copy. v0.0.4.95's `Compat` calls `Q_WebServer_State::headersList()`,
  which only its own `State` has; next to a site's v0.0.4.88 `State` every
  request failed with "Call to undefined method
  Q_WebServer_State::headersList()". Earlier versions mixed the two copies
  the same way and were spared only because no call crossed a difference.
  The server's own classes (`Q_WebServer`, `Q_WebServer_*`, `Q_WebSocket`,
  `Q_Scheduler`, `Q_FileCache`, `Q_HotReload`) now always come from its own
  files: a loader for them stands in front of every other
  (`Q_WebServer_OwnClasses`), put back there after the project's
  autoloader, after the warm-up, at the start of every request and whenever
  a script registers an autoloader with prepend; `Q_WebServer_State` is
  loaded at start. A server class still loaded from another file is named
  on standard error after the warm-up. Tests: `tests/unit-own-classes.php`,
  and `tests/own-classes.sh`, which serves a site whose `vendor/` holds an
  older `State`, and, where the tag is at hand, upgrades a v0.0.4.88
  checkout the way `vcc engine upgrade` does (fetch, checkout) and serves a
  site on v0.0.4.88, in the wrapper and the uopz compat modes.

## v0.0.4.95 — header_remove() removes the header; a wildcard host answers the names below it

2026-12-13

### Fixed

- **A wildcard host entry answers the names below it.** `Q.webserver.hosts`
  may name an entry `*.example.com`, as a Plesk wildcard subdomain's
  `ServerAlias *.example.com` does, but the entry was never looked up: every
  host only it covered ran without the site's rules and document root. On an
  Exponential cluster that meant the rewrites that hand `var/cache/public/`
  (packed stylesheets and scripts) and stored images to `index_cluster.php`
  never ran, and those files answered 404, so pages on such subdomains showed
  without styles. A host's own entry still comes first; otherwise the most
  specific wildcard above it answers (`*.b.example.com` before
  `*.example.com`), at any depth, as in Apache. A wildcard never answers the
  bare name it stands below. The rules, the document root, the host fallback,
  the node module and write forwarding all look the entry up the same way
  (`Q_WebServer_HostRules::entryName()`).
- **`header_remove()` removes the header.** `header_remove('Last-Modified')`
  was carried out as `header('Last-Modified:')`, which keeps the header and
  sends it with no value, so the response carried `last-modified:`. It now
  removes every value of that name, in any letter case, from both copies the
  server keeps; `header_remove('Set-Cookie')` takes the `setcookie()` cookies
  with it. With no name it removes every header and cookie and keeps the
  status code, as PHP does (it used to reset the status to 200 as well).
- **`headers_list()` and `header($h, false)` as in PHP.** `headers_list()`
  gives one entry per header still in force (two for a header sent twice
  with `header($h, false)`) and includes the `Set-Cookie` lines. A header
  sent a second time with `header($h, false)` reached the response with its
  first value only on the path that reads the server's own copy; both values
  are sent now. Tests: `tests/unit-header-remove.php`, `tests/header-remove.sh`.

## v0.0.4.94 — a request with only a session cookie is answered from the response cache

2026-12-12

### Fixed

- **A request that carries only a session cookie is answered from the response
  cache.** A browser keeps an anonymous session cookie after a sign-out or a
  look at a sign-in form, and every page it asked for was rendered again.
  `Q.web.cache.skip.sessionCookies` names the skip cookies that only say a
  session exists: such a request is served from the cache, and nothing rendered
  for it is stored, so nothing of one session reaches another.
  `Q.web.cache.skip.sessionPaths` names the path parts (a basket, the user's own
  pages) on which a session still bypasses the cache. A sign-in cookie
  (Exponential's `is_logged_in`), an `Authorization` header and every request
  other than `GET` bypass it as before. Without `sessionCookies` every skip
  cookie bypasses, as before. Docs: [docs/cache.md](docs/cache.md). Test:
  `tests/unit-cache-session-cookies.php`.

---

## v0.0.4.93 — no time limit for the server process; a PHP file rewritten while the server runs is compiled again

2026-12-12

### Fixed

- **The server process runs with no time limit.** PHP counts
  `max_execution_time` in CPU seconds for the whole process, so a server
  started with `-d max_execution_time=600` died inside `stream_select()` once
  its parent had spent 600 CPU seconds, and every worker went with it.
  Requests keep their limit, `requestTimeout`, enforced by the parent on the
  wall clock; an application's `ini_get('max_execution_time')` still reports
  the value the server was started with. Test: `tests/parent-time-limit.sh`.
- **A PHP file rewritten while the server runs is compiled again with
  `opcache.revalidate_freq` above 0.** In uopz mode or without the compat
  layer, a rewritten file (an expiry list, a compiled template) kept its first
  compile in every worker until a restart. The server now checks the scripts
  the opcode cache holds every `Q.webserver.opcacheSweep` seconds (default:
  `revalidate_freq`) and drops the compile of each changed one. Test:
  `tests/opcache-sweep.sh`.

---

## v0.0.4.92 — a purge on one server of a cluster empties every server's response cache

2026-12-10

### Added

- **More than one generation marker: `Q.web.cache.generationFiles`, and generation sources in code.** The generation is the newest modification time of `generationFile` and every file in `generationFiles`, so touching any of them invalidates every entry stored before it. For servers that each keep their own response cache in front of one application which writes its purges to a file all of them see: name that file, and a purge made on any server empties this server's copy within a second. Before, a page purged on another server was served here until this server's own marker moved (28 s for one page of an Exponential cluster). `Q_WebServer_Cache::addGenerationSource($callback)` lets code name markers; it is asked at start and then at most once a minute, and a callback that throws names nothing and is logged once. Docs: [docs/cache.md](docs/cache.md#more-than-one-marker-a-clusters-shared-purge-state). Tests: `tests/unit-cache-generation-files.php` (27 cases), `tests/unit-cache-generation-shared-marker.php` (a running server, the shared marker renamed over as an application writes it).
- **Exponential Velocity (`--distribution=vc`): the shared purge state of an Exponential cluster is a generation marker.** Read from Exponential's HTTP cache contract (`httpcache.ini [HttpCacheSettings] SharedStateDir`, its `sharedDir`): the application's own `sharedStatePath()` when its class is loaded, else the contract file. Nothing on a single server, for another application cache, or with the contract switched off.

### Fixed

- **A generation marker on a network disk is seen within the second it is checked.** Markers are read through an open handle instead of a bare `stat()`, which NFS may answer from its attribute cache for up to a minute; opening the file asks the file server. A marker the process cannot open is still judged by its `stat()`.

---

## v0.0.4.91 — the node module: a URL prefix rendered by a server-side-rendering service, with the server's own pages as the fallback

2026-12-10

### Added

- **The node module: a host's URL prefix rendered by a server-side-rendering service (Node.js), served by the server itself whenever the service cannot or will not.** Enabled Debian style (`mods-available/node.conf`, shipped with the engine, in the phar and in the packages, and installed by `qbixctl mod:enable node` when the tree has none; a file already there is kept) and configured per host (`Q.webserver.hosts.<host>.node`: `upstream`, `prefix`, `timeout`, `forwardCookies`, `forwardAuthorization`). GET and HEAD under the prefix go to the service; a refused service, one not connected within 2 s, no answer head within `timeout`, any 5xx, `X-Exp-SSR: pass`, an `X-Accel-Redirect` (never followed: the original request is served, no file is read from its value) or a close before the head give the request back, and it is run again through the normal path on the same connection. The service is sent the request's headers less the hop-by-hop ones and those `Connection` names, less `Cookie` and `Authorization` unless the host forwards them, less `X-Real-IP` and `Forwarded`; `X-Forwarded-For` keeps an incoming chain only from a trusted proxy; `X-Forwarded-Proto`, `X-Forwarded-Host` and a plain-token `X-Request-Id` are set once each. The connect is asynchronous, so a service that hangs never holds up other requests. POST and other methods, GET/HEAD with a body, paths with dot segments, other paths, static files, HTTP/2 and `X-Exp-SSR: off` never reach the service. Docs: [docs/node.md](docs/node.md) (reference), [docs/node-guide.md](docs/node-guide.md) (a React prefix, step by step), `docs/configuration.md`. Tests: `tests/unit-node-module.php` (53 cases), `tests/node-module.sh` (24 checks: every fallback with a real server and stand-in services, HEAD both ways, credentials, a connect that never completes, an 8 MB answer to a slow client, `qbixctl mod:enable`/`mod:disable node`).

### Fixed

- **A relayed answer larger than 1 MB no longer spins the event loop while a slow client catches up.** `Q_WebServer_Upstream` stopped reading the upstream once 1 MB was waiting for the client but left its read watcher armed, so the loop woke for it again at once until the client had taken the data. The watcher is now put away and re-armed when the client has taken all but 256 KB. Hosts in `Q.webserver.upstreams` and the node module both relay through it.

### Known issues

- Released on local gates: GitHub-hosted runners were stalled for the account. Two failures there are older than this release and identical on v0.0.4.90: `tests/unit-portable-pool.php` ("a worker holds one socket": three sockets where one is expected), and `--app` mode against the Qbix Platform, where `tests/platform-compat.php` reports `Q_Utils::claimingKeyPair()`, `Q_Utils::jcsCanonicalize()` and `Q_Utils::derToRawP256()`, used by `src/Q/WebServer/Identity.php` but not defined by the Platform, so the server does not start in that mode.

---

## v0.0.4.90 — SOAP and WebDAV entry scripts run, in a process of their own

2026-12-10

### Fixed

- **A listed script reached through a symbolic link runs.** `Q.webserver.scripts` was compared with the file the link leads to, so in a document root made of links into another installation (Exponential sites that share one copy of the sources: `soap.php -> ../projects/soap.php`) no listed script but the front controller ever ran: a SOAP POST to `soap.php` was answered by `index.php` with "kernel (20)". A script is now judged by the name the request gave it, as Apache judges it, when that name lies under the root, has no dot segments and leads to the same file; whether the file may run at all stays `followSymlinks`' question. Test: `tests/unit-fresh-process.php`.

### Added

- **Entry scripts in a fresh process** (`Q.webserver.freshProcess.scripts`). A script listed there runs as PHP-FPM would run it: in a process of its own, by `php-cgi` of the server's own build (beside `PHP_BINARY`; `freshProcess.binary` names another), started by the worker as the worker's user, in the script's directory, with the request's CGI variables, its body on standard input (`php://input`) and the server's settings that bound a script (`open_basedir`, `memory_limit`, the error log, the session store ...; `freshProcess.ini` adds more). Its status, headers and each cookie are the response; `freshProcess.timeout` (else `requestTimeout` less a second) bounds it. Every method is passed on, WebDAV's `PROPFIND`, `PROPPATCH`, `MKCOL`, `COPY`, `MOVE`, `LOCK` and `UNLOCK` included. For scripts not written for a warm process: Exponential's SOAP and WebDAV servers declare at the top level functions the kernel the warm-up loaded declares too, and ended at their first line with "Cannot redeclare function eZUpdateDebugSettings()". The `exponential` preset lists `index_soap.php`, `soap.php`, `index_webdav.php` and `webdav.php` there, and adds them and `index_image.php` to its entry scripts, where the configuration names no lists of its own. See [docs/configuration.md](docs/configuration.md#entry-scripts-in-a-fresh-process). Tests: `tests/unit-fresh-process.php`, `tests/unit-fresh-process-scripts.php` (a SOAP-like POST three times and every WebDAV method through a document root of links, with a warm-up declaring the same function, in both worker modes).

---

## v0.0.4.89 — a start never walks an application's cache

2026-12-03

### Fixed

- **A start never walks an application's cache: the compat prewarm is bounded, skipped in uopz mode, and kept to the document root under `--project-root=none`.** The prewarm runs in the parent before the server listens. `--compat-mode` was applied after it, so a server in uopz mode (which transforms nothing) walked anyway; with `--project-root=none` it walked the directory above the document root, a hosting account's whole web space; and its 5000-file limit counts PHP files only, so an Exponential `var/<siteaccess>/cache/template-block` tree was stat()ed in full. One start held its port closed for 682 s (others 80-250 s). Now `--compat-mode` is applied first, `--project-root=none` prewarms the document root itself, data directories are never entered (`.git`, `.svn`, `.hg`, `node_modules`, `cache`, `caches`, `log`, `logs`, `tmp`, `temp`, `sessions`, `session`, `storage`, `tests`, `Tests`; `Q.compat.prewarmExclude` replaces the list) and the walk has a time budget, `Q.compat.prewarmSeconds` (10; 0: no prewarm). What it does not reach is transformed as it first loads, and a walk stopped at its budget keeps the entries it did not reach for the next start. The start line says when the budget stopped it. Test: `tests/unit-compat-prewarm-bounds.php`.

---

## v0.0.4.88 — private-method callbacks under the compat layer

2026-12-02

### Fixed

- **A private or protected method handed to `set_error_handler()`, `set_exception_handler()`, `register_shutdown_function()`, `spl_autoload_register()` or `spl_autoload_unregister()` works under the compat layer.** The shims call the native function, or keep the callback to call later, from `Q_WebServer_Compat`, where a callable that only its own class may call threw a TypeError. Monolog's `StreamHandler` passes its private `customErrorHandler` whenever it writes a log line, so in v0.0.4.87's uopz mode a Symfony site answered every request with a redirect to its error page (`cannot access private method Monolog\Handler\StreamHandler::customErrorHandler()`), and files the wrapper transforms failed the same way. Such a callable is now turned into a Closure of the same method (`Q_WebServer_Compat::scopedCallable()`), in the shims and in the uopz hooks; public callables are passed on unchanged. Tests: `tests/unit-compat-uopz-mode.php` (private error handler, `Class::private` string, private autoloader registered and unregistered, private exception handler and shutdown function, in uopz mode and in the wrapper).

## v0.0.4.87 — an optional uopz compat mode, off by default

2026-12-02

### Added

- **Compat mode uopz** (`Q.compat.mode` `"uopz"`, `--compat-mode=uopz`, or `VELOCITY_COMPAT_MODE=uopz`): with the uopz extension loaded on the server's own command line (`-d extension=/path/uopz.so -d uopz.exit=0`), `header()`, `setcookie()`, `http_response_code()`, the session functions, the lifecycle functions and `exit`/`die` are replaced in place with `uopz_set_return()` instead of through the `file://`/`phar://` wrapper and the source transform. Includes, stats and opcache then run natively. The hooks act only while application code runs and call the native function otherwise, so the server's own code is never shimmed, and its own `exit` still ends a process. Needs PHP 8.4 or later and a uopz build from master (7.1.1 predates the `exit()` function). Without the extension the server warns and keeps the wrapper; without the setting nothing changes. Never load uopz from `php.d`: in PHP-FPM it would change `exit()` for every site. See [docs/compat-uopz.md](docs/compat-uopz.md).

## v0.0.4.86 — every static binary built again

2026-12-01

### Fixed

- **v0.0.4.85 lacks two static binaries**: `php-linux-aarch64-php8.4-standard` (the runner's package index was half-synced and `apt-get update` failed) and the macOS arm64 PHP 8.4 full build (static-php-cli clones libaom from aom's main branch, which no longer compiles). The server itself is unchanged; this release carries the full set. The builds take libaom from its v3.15.3 tag (`--custom-git`, `packaging/ci/release-matrix.php`) and try `apt-get update` three times.

## v0.0.4.85 — a password file readable through an access list

2026-12-01

### Fixed

- **A host's password file that the server may read through an access list or a further group is read.** `HostRules` asked `is_readable()` first, which under the compat file wrapper is answered from the mode bits alone; `/etc/nagios/passwd` (root:apache 0640, `setfacl u:nag:r`) was taken for unreadable and every request carrying a password answered 500. Tests: `tests/host-auth-acl.sh`.

## v0.0.4.84 — Symfony sessions in every worker; a header set twice in two cases is sent once

2026-12-01

### Fixed

- **The server's console lines no longer mark the headers of every worker as sent.** The start-up, pool and shutdown lines were printed with `echo`; under the command-line SAPI the first byte through PHP's output layer marks the headers as sent for the whole process, and each forked worker inherits it. `session_set_save_handler()` and `session_cache_limiter()` then failed in every request ("headers already sent from Q/WebServer.php"), and every Symfony site answered 500. The lines go to the STDOUT stream now (`Q_WebServer::console()`). Tests: `tests/no-output-before-app.sh`.
- **A header set again in another case replaces the first**, as PHP's `header()` does: `Content-Type: text/html; charset=` and then `Content-type: text/html;charset=iso-8859-1` (Exponential Basic) sent both lines, the empty charset first. Tests: `tests/content-type.sh`.

## v0.0.4.83 — host rules as Apache runs them: rules without [L], "- [L]", [T=], a DirectoryIndex per directory; a start without git

2026-12-01

### Added

- **Host rules without [L]** (`Q.webserver.hosts.<host>.rewrite`): a per-directory rule that rewrites without `[L]` or `[END]` goes on to the rules after it, which see the new path, as Apache's do; the last such path is the round's rewrite. A site whose `.htaccess` has a catch-all to `index.php` before the rules of its other host names (basic.demo.ezpublish.one) is served as under Apache. Tests: `tests/host-rules.sh`.
- **`[T=type]`** gives the file served that Content-Type, as Apache 2.4 does per directory (checked against httpd 2.4.63): on a `-` rule the file gets the type; after a rewrite the internal redirect drops it. The static file cache keys by the forced type, so the same file asked without the rule keeps its own.
- **A DirectoryIndex per directory**, `"indexDirs": [{"dir": "sub/", "index": ["index.php"]}]`: the deepest directory's list, else the host's `index` (sub-sites in folders of a parent site's document root, portfolio.se7enx.com).

### Fixed

- **`RewriteRule <pattern> - [L]`** ends the rules with the path as asked: a file that is not there is 404, never the front controller (`RewriteRule ^robots\.txt - [L]` with no robots.txt was index.php's page here and 404 on Apache).
- **A server start from a source checkout runs no git.** The build and release label were asked of `git rev-parse`, `git status` (a walk of the whole tree) and `git describe` at every start; on a node at load 30 that took minutes and an instance missed its readiness time. They are read from the checkout's `.git` files (`Q_WebServer_GitHead`), between releases from the CHANGELOG; `-dirty` only with `QBIX_BUILD_DIRTY=1`. Tests: `tests/unit-git-head.php`.

## v0.0.4.82 — a cached page keeps the charset its first answer carried

2026-11-30

### Fixed

- **A cached answer of a script that set no Content-Type** went out as a bare `text/html`: the send path gives such an answer PHP's `default_mimetype` with `default_charset` (`text/html; charset=UTF-8`, as mod_php and PHP-FPM do), but the response cache filed the entry before that. The first visitor got the charset and every later one did not. A stored answer without a Content-Type now gets the same default when it is served, entries stored before the fix included; 204 and 304 keep none. Tests: `tests/unit-cache-hit-default-content-type.php`.

## v0.0.4.81 — a host without a front controller answers 404 for a missing URL

2026-11-30

### Added

- **`"frontController": false` for a configured host**: a URL that names no file and that the host's rules send nowhere answers 404, as Apache does, instead of going to the document root's `index.php`. A tool that moves a site from Apache (vcc) sets it for a site that is no application with a front controller: a Doxygen tree with an `index.php` answered 200 for every missing page where Apache answers 404. Hosts without the key keep the front controller. Tests: `tests/host-rules.sh`.

## v0.0.4.80 — a front controller reached through a link runs where the link is

2026-11-30

### Fixed

- **Scripts reached through a link**: a PHP route ran the `realpath()` of the asked file, so a front controller reached through a link (`httpdocs/index.php` -> `public/index.php`) got the target's `SCRIPT_FILENAME` and working directory. PHP-FPM keeps the path the request names and changes into its directory; a Symfony application on Plesk whose `public/index.php` requires `vendor/autoload_runtime.php` relative to the working directory works there and failed under Velocity. The script now runs by the path the request names (the request's path, or that directory's index file, when it is the same file), in that directory. Tests: `tests/symlinked-front-controller.sh`.

## v0.0.4.79 — a host's DirectoryIndex and its listings together

2026-11-30

### Fixed

- **Listing a directory without an index file**: v0.0.4.76 answered 403 for any directory of a configured host that held none of the host's index files, before v0.0.4.77's per-host listing was asked. A file mirror whose `DirectoryIndex` names `index.php` was refused at its root, where Apache with `Options +Indexes` lists it. The 403 now stands only for a directory the host does not list.
- **A configured host's index files**: a directory is answered with the host's own index list, not the server's `index.html` and `index.php`, so a directory with only `index.html`, where the list names `index.php`, is listed or refused as under Apache. Tests: `tests/host-rules.sh`.

## v0.0.4.78 — host aliases: one copy of a site's rules for all its names

2026-11-30

### Added

- **Host aliases in `Q.webserver.hosts`**: an entry that is a string names the host whose entry it shares — `"www.example.com": "example.com"`. They are resolved once after the configuration is read, and again after a hot reload, so every alias holds the same array and PHP keeps it once in memory. A site with hundreds of names (a Plesk site and its aliases, written by vcc) costs one copy of its rules instead of one per name: on cluster, se7enx.com's 264 names had made an instance file of 50 MB. An alias of a missing host is dropped (no rules, no error). Tests: `tests/host-rules.sh`.

## v0.0.4.77 — directory listings per host, as Apache's Options Indexes

2026-11-30

### Added

- **Directory listings of a configured host**: a host in `Q.webserver.hosts` lists exactly the directories its own `indexes` entries switch on — `[{"dir": "", "on": true}, {"dir": "private/", "on": false}]`, the deepest entry that covers the path deciding — as Apache's `Options +Indexes` / `-Indexes` do per directory. A tool that moves a site from Apache (vcc) writes them from the site's `Options` lines, so a file mirror or a download area keeps its listings. The listing is Velocity's own; mod_autoindex's layout settings are not copied. Tests: `tests/host-rules.sh`.

### Fixed

- **A configured host without listings lists nothing**: such a host used the server-wide `Q.web.indexed.paths` patterns, whose default lists every `/img/` directory; Apache, without `Indexes`, answers 403 there, and so does Velocity now. Hosts without a configuration keep the server-wide patterns.

## v0.0.4.76 — a host's index list is the whole DirectoryIndex

2026-11-30

### Fixed

- **Directory index of a configured host**: a host with an index list of its own in `Q.webserver.hosts` (a site moved from Apache, whose `DirectoryIndex` names only `index.php`) and a directory that holds none of the listed files, only an `index.html`, was answered with that `index.html` (200) from the server's own default list. Apache answers 403 there (no `Indexes`). Such a directory, asked for with its trailing slash, now answers 403 with the host's error document; asked without the slash it is still redirected to it first. Directory listings are not part of this change. Tests: `tests/unit-host-rules.php`, `tests/host-rules.sh`.

## v0.0.4.75 — v0.0.4.74's Windows tests pass

2026-11-28

v0.0.4.74's Windows test run failed: the new static-file link test in `tests/unit-host-rules.php` could not create its symbolic link on a Windows runner, which lacks the privilege for one. The server itself was not affected. This release carries the same server code as v0.0.4.74 with that test fixed, so its Windows tests pass.

### Fixed

- **Windows test run**: the static-file link test of `tests/unit-host-rules.php` runs only where a symbolic link can be made, so the Windows gate passes. Test: `tests/unit-host-rules.php`.
- **`/favicon.ico` of a configured host**: a host with an entry of its own in `Q.webserver.hosts` (a site moved from Apache) whose root has no `favicon.ico` got the server's logo (200, image/png), where Apache answers 404. The built-in icon is now only for the server's own hosts.

## v0.0.4.74 — SymLinksIfOwnerMatch for static files reached through a link

2026-11-28

### Fixed

- **Static files behind a link with its target's owner**: a host with `followSymlinks: "ifOwnerMatch"` (Apache's `SymLinksIfOwnerMatch`) answered 403 for every static file reached through a link out of its root, while its PHP scripts ran. The static path is resolved with `realpath()` before the root check, which then no longer saw the link; the check now asks the links of the path the request named. A document root made of links into an installation (`favicon.ico`, `design/`) is served as Apache serves it. Test: `tests/unit-host-rules.php`.

### Updated

- **`main` image tag**: a push to main also tags the newest PHP's standard image `main`, the same image as `edge`, as the Exponential images do ([docs/docker.md](docs/docker.md#tags)).

## v0.0.4.73 — --project-root: an application inside another one keeps the outer one's autoloader out

2026-11-27

### Added

- **`--project-root=DIR|none`**: the application's root, whose `vendor/autoload.php` and `.env` the server loads, instead of the directory above `--root`; `none` loads no project at all, for an application whose entry scripts load their own (as under Apache). An application served from its own root that sits inside another one (an Exponential installation in a subfolder of an older installation) got the outer one's Composer autoloader, and through it the outer kernel: its warm-up found no class of its own and every uncached page failed. Test: `tests/project-root.sh`.

## v0.0.4.72 — trimMemory: a persistent worker hands its cached memory back after each request

2026-11-27

### Added

- **`Q.webserver.trimMemory`**: a persistent worker hands the memory manager's cached chunks back to the system after each request, so a quiet worker holds what its warm state needs and not what its largest request needed (a worker after a request that built 40 MB of data: 55.9 MB resident without, 18.5 MB with). Off by default. Test: `unit-trim-memory.php`.

### Updated

- **The warm-up hands its memory back before the workers fork**: the chunks it needed only while it ran are returned to the system (`gc_mem_caches()` after the warm-up's own collection), so no worker starts with a copy of them.

## v0.0.4.71 — RewriteMap lookups, [E=] variables and %{THE_REQUEST} in a host's URL rules; Docker images as www-data

2026-11-26

### Added

- **`RewriteMap` in a host's URL rules**: `Q.webserver.hosts.<host>.maps` holds `txt:` maps (the key/value lines) and `int:` maps (`unescape`, `escape`, `tolower`, `toupper`); `${name:key|default}` is looked up in conditions and substitutions, the default when nothing is found ([docs/multiuser.md](docs/multiuser.md)).
- **`[E=NAME:value]` and `%{ENV:NAME}`**: a matching rule keeps the variable for the rules after it, as Apache's mod_rewrite does for a redirect built from it. It is not handed to PHP.
- **`%{THE_REQUEST}`**: the request line as the client sent it, for rules that need the raw path.
- Tests: `unit-host-rules.php` covers maps, variables, `%{THE_REQUEST}` and the one-pass expansion.

### Updated

- **Docker images run as `www-data`, not root**, and carry the configuration trees laid out like Debian's `/etc/apache2`: the engine's `/etc/qbix` as the packages install it and Velocity's `/etc/vc` overlay, with `/var/lib/vc`, `/var/log/vc`, `/var/cache/vc` and `/run/vc`, all owned by `www-data`. Docker and Podman still let the server bind any port; `--user root` keeps the former behavior ([docs/docker.md](docs/docker.md#user-and-configuration-trees)).
- **`edge` images from main**: a push to main publishes `edge` and `edge-php<version>-<variant>`; release tags stay as they were, and the workflow now stops before it would overwrite a fixed tag that exists.

### Fixed

- **A substitution is expanded in one pass**: a query string brought in by `%{QUERY_STRING}` was read again for back-references, so `%3D` became an empty `%3` group plus `D`. Apache never reads an expanded value twice.

## v0.0.4.70 — the workers setting, the reported version and seven more fixes; Velocity as a Windows service

2026-11-26

### Added

- **Windows service installer**: `packaging/windows/vcc.ps1` installs Velocity as a Windows service under a virtual account, with the Debian-style tree under `%ProgramData%\vc`; the Windows CI proves HTTPS, a full Exponential site, load and the service ([docs/windows.md](docs/windows.md)).
- Tests: `unit-docs-cli.php` (every server option, console command and command option is documented, and every invocation in the docs uses ones that exist) and `unit-docs-links.php` (every relative link and anchor in the documentation resolves).

### Updated

- **README and docs brought in line with the code**: Windows binaries and the service installer listed as shipped, install per platform, current binary sizes, 53 shimmed functions, persistent workers as the default, the portable pool, the `/etc/vc` overlay, configuration keys, console commands and options that were missing, and links that did not resolve.

### Fixed

- **`Q.webserver.workers` sizes a forked pool too**, not only a portable one; it was replaced by the automatic count under fork.
- **The reported version is the release**: `SERVER_SOFTWARE`, `/.well-known/qbix.json`, the OpenAPI info, the OpenClaim, the attestation and the panel said `1.5.0` (the base engine); they now say the release, through `Q_WebServer::version()`.
- **The start-up banner names the event loop the server runs** (`Q_Evented::label()`), not `Io\Poll` whenever that class exists.
- **`Q.webserver.cgi.patterns`**: the default is `[]` on every platform, as documented; the former `["*"]` without pcntl was an invalid regex that matched nothing. A lone `"*"` now means every script, and an invalid pattern is reported once in the error log.
- **TLS session resumption** is documented as a limit of PHP (an OpenSSL context per stream), with `tests/tls-session-resumption.php` to show it; the comments that said a shared stream context would make it work are corrected.
- **ext:plan and the `Pool.php` comment** no longer describe `qbix_fork.dll` as Windows' isolation or as never shipped: Windows workers are the portable pool.
- **`--help`**, the quick start and the welcome page point to the distribution's home page, else the engine's (`Q_WebServer_About::homepage()`), instead of `github.com/Qbix/webserver`.
- **`qbixctl start` and `restart` take `--pool-mode`** directly, and the start record keeps it for a restart; it could only be passed after `--`.
- **A static Windows binary starts its portable workers**, and the phar and the static binaries answer `--stop` and start without `--root`.
- **A preset named in the configuration** (`Q.compat.preset`) is applied, not only `--preset`.
- **On Windows**: Ctl loads the layout class before it asks it about Windows, and the compat prewarm never walks a whole drive and skips directories it cannot read.

### Not changed

- **The mobile bridge's `/Q/api/transport/*` calls** are still not routed. The native bridge sends no credentials, and everything under `/Q/api/` sits behind the control panel's sign-in; routing it needs an authentication design for the bridge first ([docs/mobile.md](docs/mobile.md)).

## v0.0.4.69 — sessions in Redis or Valkey, shared with PHP-FPM

2026-11-25

### Fixed

- **Sessions ignored `session.save_handler`**: the compat session layer always kept them in files. A site served by Velocity on one node and PHP-FPM on another, with FPM's sessions in Redis or Valkey, signed every editor out whenever the load balancer switched nodes. With `session.save_handler=redis` sessions now go to the store named in `session.save_path`, with the keys, encoding and lifetime phpredis's session handler uses (prefix + id, the `php` encoding, `session.gc_maxlifetime`), so Velocity and PHP-FPM read each other's sessions. The connection opens on first use in each worker and is never used across a fork. A store that is down gives that request an empty session and one log line a minute, never an error page. Files remain the default.

### Updated

- **`sbin/qbixserver.phar` is rebuilt from these sources**, stamped v0.0.4.69.
- Tests: `unit-compat-session-redis.php` (20 checks with `VELOCITY_TEST_REDIS`, a round trip against phpredis in both directions).

## v0.0.4.68 — a host's `[R=404]` rule answers 404

2026-11-25

### Fixed

- **A host rule `RewriteRule <pattern> - [R=404,L]` let the request through** (v0.0.4.64 to v0.0.4.67): an `R` flag with a 4xx or 5xx status was read as "no redirect", so the request went on and a script the rule was meant to hide ran (Exponential's document-root protection hides `bin/` and every PHP file below the root this way). Such a rule now answers its status, as Apache does: the substitution is dropped. Found switching an Exponential site behind nginx before any visitor reached it.

### Updated

- **`sbin/qbixserver.phar` is rebuilt from these sources**, stamped v0.0.4.68.
- Tests: `unit-host-rules.php` (39 checks).

## v0.0.4.67 — a host's URL rules no longer make its pages share one cache entry

2026-11-25

### Fixed

- **Every page of a host with URL rules answered with the same cached page** (v0.0.4.64 to v0.0.4.66): the response cache keyed entries by the path after the host's rules had rewritten it, so with a front controller (`RewriteRule . /index.php`) every address of the host was `/index.php`, and the first page stored was the answer to all of them. The cache now keys by the path the client asked for. Hosts without rules (`Q.webserver.hosts.<host>.rewrite`) were not affected. Found switching an Exponential site behind nginx; it never reached visitors.

### Updated

- **`sbin/qbixserver.phar` is rebuilt from these sources**, stamped v0.0.4.67.
- Tests: `unit-host-rules.php` checks that two pages of a front-controller host have two cache keys (38 checks).

## v0.0.4.66 — --drop-master keeps HTTPS working

2026-11-25

### Fixed

- **With `--drop-master` every HTTPS handshake failed** (v0.0.4.65): the listener's private copies of the certificate and key were written as root, the key mode 0600, and PHP reads them again for every handshake, so once the server had become its user no handshake could read the key. The copies (the default pair and every SNI pair) are now handed to the user with the log directory and the pid file before root is given up. Found switching a production installation behind nginx; HTTP was unaffected.

### Updated

- **`sbin/qbixserver.phar` is rebuilt from these sources**, stamped v0.0.4.66.
- Tests: `unit-nonroot-and-static-roots.php` checks that the certificate copies are handed over (36 checks).

## v0.0.4.65 — Velocity as an Apache replacement: no root needed, a host sent back to the previous server when it cannot be served, and Apache's answers byte for byte

2026-11-25

Running Velocity where Apache ran, on a plain AlmaLinux box or behind nginx: the server process need not stay root, a cluster's shared files are served, a host the server cannot serve goes back to the previous web server on its own and reports it, and a reference site answers exactly as Apache answers it (13 of 14 paths byte for byte, the 14th a redirect to the same place, directly and behind nginx). [docs/running-without-root.md](docs/running-without-root.md), [docs/host-fallback.md](docs/host-fallback.md).

### Added

- **`--drop-master`** (`Q.webserver.dropMaster`, `QBIX_RUN_DROP_MASTER=1`): the server process binds its listeners and reads its certificates as root, then becomes the worker user for good (real, effective and saved ids, root not to be had back) before the warm-up, the workers and the scheduled tasks. Refused with pools of other users. The security model, with systemd units for running as the user from the start (`CAP_NET_BIND_SERVICE` for 80/443, no capability at all behind a proxy) and a capability-bounded root master for pools: `docs/running-without-root.md`.
- **Host fallback** (`Q.webserver.hostFallback`, per host too): a 5xx storm, or a flag file a tool writes, sends one host back to the previous web server (relayed like an upstream) for a hold time; with no previous server, and over HTTP/2, a 503 page that says why. The report (host, cause, node, the error log's last lines) is written once per episode and handed to a report command. `docs/host-fallback.md`.
- **Static files from a cluster's shared mount** (`Q.web.static.roots`): a static path the document root does not have is looked for in directories laid out like it, as Apache sends such paths to the cluster gateway. Never a script, never outside the listed directory, never remembered as missing.
- **Content types from a mime.types file** (`Q.web.mimeTypes`, Apache's `TypesConfig`) with an optional `Q.web.defaultCharset` (`AddDefaultCharset`).
- Per host, a virtual host's own mod_rewrite rules (`Q.webserver.hosts.<host>.serverRewrite`, Apache's server context as in a Plesk `vhost.conf`), matched against the whole URL path before access control and the directory rules.
- Per host, Apache's `ErrorDocument` (`errorDocuments`): the body of the server's own 401, 403, 404 ... for that host, sent with its file's type. A 401 from access control now carries it too.
- Per host, `followSymlinks` (`true` or `"ifOwnerMatch"`, Apache's `FollowSymLinks` and `SymLinksIfOwnerMatch`) for files reached through a link outside the root.

### Fixed

- **The warm-up of a root server failed on an NFS export that squashes root** ("Local DFS mount point ... is not writeable"): `is_writable()` and its kin asked `access(2)` for the real user, root, while the warm-up ran as the worker user. They are now asked as the effective user while the two differ.
- **The application's page cache is asked with the connection's peer**, so pages stored behind a TLS-ending proxy are found.
- A host with an entry in `Q.webserver.hosts` no longer gets the server's welcome page for a root without an index: it answers 403, as Apache does.

### Updated

- **`sbin/qbixserver.phar` is rebuilt from these sources**, stamped v0.0.4.65.
- Tests: `unit-nonroot-and-static-roots.php`, `unit-host-fallback.php`; fork per request with pools (each request a fresh worker of its pool's user).
## v0.0.4.64 — many users behind one server: worker pools per user, upstreams by host, and a site's .htaccess access control and URL rules

2026-11-24

What a shared hosting server needs to run many sites, each as its own system user, the way Apache does with suEXEC and PHP-FPM pools, and to keep what each site's `.htaccess` enforces. Proven on a Plesk node behind its nginx on a throwaway site: PHP as the site user, access control and URL rules answering exactly as Apache did (16 questions: passwords, denies, `[F]`, a redirect, a user-agent block, the front controller), automatic fallback to Apache when the server stops. [docs/multiuser.md](docs/multiuser.md) has the details.

### Added

- **Worker pools with a user of their own** (`Q.webserver.pools`). One server, one port; each host's PHP runs in a pool whose workers (and zygote) switch to that pool's user and group right after the fork, before any application code, with the pool's `ini` settings (`open_basedir`, limits) applied and checked. A host joins a pool by the pool's `hosts` list or by `hosts.<host>.pool`. Static files of a pooled host go out only when that user owns them after links are resolved (owner match, as `SymLinksIfOwnerMatch`). php-cgi is never used for a pooled host. The start is refused for an unknown user or group, root without `allowRoot`, a server not started as root, or a host naming a pool that does not exist. Fork pools only. `tests/multiuser-pools.sh` (as root).
- **Upstreams by host** (`Q.webserver.upstreams`). A listed host is passed on to another server on a Unix socket or loopback port before anything else looks at it: headers without the hop-by-hop ones, the body, `X-Forwarded-For/Proto/Host`; the answer streams back. 502 when the upstream cannot be reached, 504 without an answer within `upstreamTimeout`, 501 for an Upgrade; never served locally over HTTP/2. `tests/upstreams.sh`.
- **Write forwarding to a replicated database's primary** (`Q.webserver.hosts.<host>.writeForward`). On a LiteFS read replica, requests that may write go to the primary named in LiteFS's `.primary` file, marked so they are never forwarded twice.
- **Per-host access control and URL rules** (`Q.webserver.hosts.<host>.access`, `.rewrite`, `.index`), evaluated by the server for every request before the cache, a file or a script: deny by directory, by file name (`<Files>`) and by pattern (`<FilesMatch>`); HTTP Basic auth per directory with bcrypt, Apache MD5 (`$apr1$`), `{SHA}` and `crypt()` user files, a user file that cannot be read failing closed (500, never open); the mod_rewrite subset sites use (`F`, `G`, `R`, `L`, `NC`, `QSA`, file and regex conditions with `OR`, per-directory sets with `RewriteBase`, `%{ENV:REDIRECT_STATUS}`, internal rewrites run again through access) and `DirectoryIndex`. Paths are judged decoded with dot segments resolved. A tool serving Apache sites writes these from their `.htaccess` files; pooled workers never read `.htaccess` themselves. `tests/unit-host-rules.php`, `tests/host-rules.sh`.

### Updated

- **`sbin/qbixserver.phar` is rebuilt from these sources**, stamped v0.0.4.64.

## v0.0.4.63 — a portable worker pool: PHP workers without fork, tested on Windows Server 2022 and 2025

2026-11-24

**Windows status.** The portable pool is tested on Linux (with the pool forced on) and on GitHub Actions Windows Server 2022 and 2025 runners: x64 with PHP 8.1, 8.3 and 8.5, and x86 (32-bit) with PHP 8.3, where the Windows smoke test (15 checks) and the pool's unit test pass. It is not yet verified on a Windows 11 desktop or on physical Windows machines, and a full Exponential installation, HTTPS, uploads and load have not been run on Windows yet. [docs/windows.md](docs/windows.md) has the results, how to run it, and the known gaps; reports are welcome through the "Windows report" issue form.

### Added

- **A portable worker pool for systems without `fork()`: Windows, or any PHP built without pcntl.** `Q.webserver.poolMode` (`--pool-mode`) is `fork` (forked from the server, as before), `portable` (each worker a PHP process of its own, started with `proc_open()`), or `auto` (the default: fork where `pcntl_fork()` exists, portable otherwise). Nothing changes on Linux unless portable is asked for. A portable worker runs the server's own command line again, boots the application itself (compat layer, warm-up, statics snapshot) and serves the same request frames as a forked worker, resetting itself between requests. It connects to the server over a Unix socket (mode 0600) on POSIX and over 127.0.0.1 on Windows, proving itself with a token given on its standard input. Its control channel carries one line per event (`READY <pid>`, `DONE <requests>`, `EXIT <code>`): its standard output on POSIX, a file per worker on Windows. The server replaces a worker that dies, recycles one after `maxRequests`, ends one that does not connect within `Q.webserver.portable.startTimeout`, and backs off after repeated boot failures. On Windows workers start without `cmd.exe` and in a process group of their own. On POSIX every descriptor a worker would inherit is replaced with `/dev/null`, and workers get the server's own `-d` settings. `tests/unit-portable-pool.php` covers it.
- **Stop, reload and CTRL+C without signals.** Where `posix_kill()` does not exist, `--stop` and `--reload` write a request file beside the pid file (`<pidfile>.stop`, `<pidfile>.reload`), which the server picks up within a second. On a system without `pcntl_exec()` a reload replaces every worker in turn. CTRL+C and CTRL+BREAK in a Windows console take the same graceful stop as SIGINT (`sapi_windows_set_ctrl_handler()`). `Q_WebServer_Process` answers liveness (`tasklist` on Windows) and ends processes (`taskkill /T`).
- **`QBIX_POOL_MODE` and `QBIX_POOL_TRACE`.** The first is the default for `Q.webserver.poolMode` when the configuration sets none. The second prints each step of the pool and its workers with the time.
- **A Windows workflow and smoke test.** `.github/workflows/windows.yml` runs `tests/windows/smoke.ps1` and the pool's unit test on Windows Server 2022 and 2025 on every push. The smoke test can also be run by hand (`smoke.ps1`, `smoke.bat`).
- **[docs/windows.md](docs/windows.md)** and a "Windows report" issue form.

### Fixed

- **The server runs on without the sqlite3 extension.** `Q_WebServer_Metrics::init()` opened its database with `new SQLite3`; on a PHP without the extension that is an `Error`, which the `catch (Exception)` let through, and the server ended at the start of its event loop. Without SQLite3 the metrics are now not stored, and the server runs on.
- **`--stop` and `--reload` no longer call `posix_kill()` where it does not exist**, and `qbixctl` no longer sends `/dev/null` to `cmd.exe`. It starts the server without a shell on Windows and uses `taskkill` as a last resort.
- **The version probes at start work under `cmd.exe`.** They sent errors to `/dev/null` and quoted for a POSIX shell, so every start on Windows printed "The system cannot find the path specified."
- **The zygote forks through `Q_WebServer_Fork`**, and the pool no longer counts on the `qbix_fork.dll` that is not shipped.

### Updated

- **The pool's warm-up and start-up steps are reusable.** `Q_WebServer_Pool::prepareRuntime()`, `Q_WebServer::readLimits()`, `loadPreload()` and `prepareWorkerProcess()` are used by both pool modes.
- **`sbin/qbixserver.phar` is rebuilt from these sources**, stamped v0.0.4.63.

## v0.0.4.62 — file access checks in a worker follow the operating system, and a worker still busy after its answer gets no new request

2026-11-24

### Fixed

- **`is_writable()`, `is_writeable()`, `is_readable()` and `is_executable()` in a worker give the operating system's answer.** With the worker's `file://` wrapper (`Q_WebServer_CompatFileWrapper`) installed, PHP cannot call `access(2)` for these functions; it compares the mode bits of the wrapper's `stat()` with the process's uid and gid instead. That comparison does not see root's rights, an NFS export's user squashing, ACLs or capabilities, so a directory the process can write to could be reported as not writable: a directory of another user for a worker running as root, or an NFS mount exported with `all_squash`. An application that checks its storage directory before writing (for example a cluster file handler checking its NFS mount point) then refused it. The transform now sends the four calls to `Q_WebServer_Compat::accessCheck()`, which asks `access(2)` through `posix_access()`, or, without the posix extension, runs the native function with PHP's own file wrapper put back for that call. URLs of other wrappers and calls outside a worker go to the native function unchanged. The transform cache is keyed by `rulesHash()`, so scripts transformed by an earlier version are transformed again after the upgrade. See [compatibility.md](docs/compatibility.md#access-checks-is_writable-is_readable-is_executable); `tests/unit-compat-access-checks.php` covers it.
- **A pooled worker still busy after its answer is given no new request until it says it is free.** A persistent worker sends its answer and then resets, running the request's shutdown callbacks (a session write, mail, work started for later). The server counted it free at the answer and predicted the end of its reset from the reset before; once that prediction had passed it handed the worker the next request, and queued ones after it, which then waited in the worker's socket for as long as the after-answer work took while other workers were idle. On a page of 500 images whose requests each start work after their answer, single images took up to 21 s and the page 4 to 12 s; PHP-FPM served the same page in under 3 s. The worker now sends a short ready message after its reset (`writeReady()`); until it arrives the server does not take the worker once its predicted reset has run out and leaves queued requests for the first free worker (`workerReady()`). A ready message that arrives in the same read as the answer is used. `tests/unit-pool-busy-after-answer.php` covers it.

### Updated

- **`sbin/qbixserver.phar` is rebuilt from these sources**, stamped v0.0.4.62.

## v0.0.4.61 — the binaries build again: v0.0.4.60's cookie fix, released with its binaries

2026-11-14

**v0.0.4.60 has no release and no binaries.** Its tag exists and Packagist lists it, but its binary build did not finish, so no GitHub release was made for it. This version carries everything v0.0.4.60 did, plus the build fixes below; use v0.0.4.61.

What failed in v0.0.4.60's build: fifteen of the sixteen macOS jobs were never picked up by a GitHub-hosted runner ("The job was not acquired by Runner of type hosted even after multiple attempts", two hours in the queue) and were cancelled, which is what held the release back. The failing `full` builds and the one Windows build below are best effort and would not have held it back on their own, but they were real faults, and are fixed here.

### Fixed

- **Every cookie a script sets with `header('Set-Cookie: …', false)` is sent as its own `Set-Cookie` line** (from v0.0.4.60, which was never released with binaries). Repeated headers were joined with ", ", which is never right for `Set-Cookie`; a browser read two cookies as one, so the request shield's pass cookie never arrived and every admin page asked for the browser check again (se7enxweb/exponential#363). See v0.0.4.60 below for the whole change; `tests/unit-set-cookie-lines.php` covers it.
- **The `full` binaries for PHP 8.4 and 8.5 build again, with `imap`.** The PHP 8.4.27 and 8.5.12 tarballs carry a stray `ext/imap/tests/` directory, and static-php-cli only extracts the PECL imap source into `php-src/ext/imap` when that directory does not exist, so every `full` build on 8.4 and 8.5 stopped at "Reading file …/ext/imap/config.m4 failed" (since v0.0.4.56). The build now removes an extension directory php-src ships without a `config.m4` right after extracting it (`packaging/ci/spc-drop-stray-ext-dirs.php`).
- **The linux-x86_64 `full` binaries build again, with `yac`.** yac 3.0 (PECL, October 2026) dropped the igbinary and JSON serializers and fastlz, which static-php-cli's yac build still patches and configures, so it stopped at "Reading file …/ext/yac/serializer/igbinary.c failed". yac is built from 2.4.2 until static-php-cli builds yac 3; `packaging/ci/release-matrix.php` holds the pin, and [binaries.md](docs/binaries.md) says so.
- **The Windows build tries the spc doctor three times.** One failed download of NASM (the runner's curl could not reach the certificate revocation server) cost v0.0.4.60's windows-x64 PHP 8.4 standard build; OpenSSL's configure then stopped at "NASM not found".

### Updated

- **`sbin/qbixserver.phar` is rebuilt from these sources**, stamped v0.0.4.61.

## v0.0.4.60 — every cookie a script sets with header() is sent as its own Set-Cookie line

2026-11-13

### Fixed

- **Every cookie a script sets with `header('Set-Cookie: …', false)` is sent as its own `Set-Cookie` line.** Repeated headers were kept as one and joined with ", ", which is right for most headers but never for `Set-Cookie` (RFC 6265 §3: it is not folded). A browser read the joined line as one cookie whose attributes ran into the second, so the second cookie was never set. The request shield answers a solved browser check that way, deleting its solution cookie and setting its pass cookie in one response; behind the server the pass never arrived, every admin page asked for the check again, and the admin's background requests got the challenge as JSON (se7enxweb/exponential#363). `Q_WebServer_State` now keeps the cookies from `header()` and `setHeader()` in a list of their own: `replace` drops the earlier ones as PHP's `header()` does, a value with a line break is not kept, `clearHeaders()` forgets them, and the pool moves cookies found in `headers_list()` into that list instead of the joined headers. Other repeated headers are still joined. `tests/unit-set-cookie-lines.php` covers it.

## v0.0.4.59 — GraphQL subscriptions over a WebSocket (graphql-transport-ws), bridged to the application's event stream

2026-10-30

### Added

- **GraphQL subscriptions over a WebSocket (graphql-transport-ws), bridged to the application's event stream.** On the paths of `Q.webserver.graphqlWs.paths` the server accepts a WebSocket that offers the subprotocol `graphql-transport-ws` and speaks the protocol itself (connection_init and its ack, ping and pong, subscribe, next, error, complete, and its close codes 4400, 4401, 4408, 4409, 4429). Each subscription is sent to the application as an ordinary POST of the subscription to the same path with `Accept: text/event-stream` through the worker pool, carrying the handshake's headers and the credentials of connection_init (Authorization, X-Api-Key, X-Siteaccess, Accept-Language; a string token as a bearer token); each event of the answer (graphql-sse: `event: next`, `event: complete`) becomes a message, and a stream that ends without `complete` is opened again with `Last-Event-ID`. So the application implements its subscriptions once, as an event stream, the server process runs none of its code, and a subscription is a pooled stream like any other (`streamShare`, `maxStreams`, `streamTimeout`). The client's `complete` and the end of the connection stop the stream at its next piece or probe. `initTimeout` (10 s), `idleTimeout` (60 s without a subscription), `pingInterval` (30 s) and `maxSubscriptions` per connection (20) are settings of `Q.webserver.graphqlWs`; with no path configured nothing changes. `Q_WebSocket::upgrade()` takes the agreed subprotocol (sent back as `Sec-WebSocket-Protocol`) and a close callback. `tests/unit-graphql-ws-bridge.php` covers the protocol, the bridge and the timers.

---

## v0.0.4.58 — a request goes to a worker that has finished its reset, and the reset collects cycles only when there is something to collect

2026-10-30

### Updated

- **A request goes to a worker that has finished its reset.** A worker sends its answer and then resets itself (statics put back, globals cleared, cycles collected). The parent counted it idle as soon as the answer arrived, and `findIdle()` always picked the lowest-numbered idle worker, so each request of a sequence waited for the reset of the one before. Each worker now reports how long its last reset took (`_reset`), and `findIdle()` prefers an idle worker whose reset is done, else the one free soonest. It never answers "none" while a worker is idle, so it forks or queues no more than before.
- **The reset collects cycles only when there is something to collect.** Putting the statics back adds every array it touches to PHP's cycle-collector buffer, about 880 roots once a worker has rendered a page, all still in use; `gc_collect_cycles()` walked them after every request (6 to 8 ms) and collected nothing. `Pool::collectCycles()` now collects when the heap has grown by 1 MB since the last collection or the buffer is halfway to the size where PHP collects on its own; a worker's first reset always collects. Measured on a worker that had rendered pages: reset 7.6 ms to 1.2 ms, an early API answer 8.9 to 10.2 ms median to 2.4 ms. `unit-worker-memory-bounded` still holds a worker flat under about 96 MB of cyclic garbage. Tests: `tests/unit-pool-ready-worker-and-cycles.php`; docs: `docs/reset.md`, `docs/workers.md`.

## v0.0.4.57 — the response cache neither answers nor stores from the first request after the pause file appears

2026-10-29

### Fixed

- **The response cache neither answers nor stores while the pause file exists, from the first request after it appears.** The pause file (`Q.web.cache.pauseFile`) was looked at no more than twice a second, so for up to half a second after an installation or a maintenance window began the cache still answered with the site. `put()` never looked at it, so a page a worker rendered during the pause, for a visitor the application lets through or from a database being rebuilt, was stored and handed to everybody once the pause ended. `paused()` now stats the file for every lookup and every store, and `put()` stores nothing while it exists. `tests/unit-cache-paused-neither-answers-nor-stores.php` starts a server and checks both, from the first request after the file appears.

### Updated

- **`sbin/qbixserver.phar` is rebuilt from these sources**, stamped v0.0.4.57.

## v0.0.4.56 — instances share one opcode cache and one APCu, and a list of files is stat()ed in one go

2026-10-21

### Added

- **`Q.webserver.instances`: several servers on one port that share one opcode cache and one APCu segment.** Started one by one (`reusePort`, a launcher starting each), every server set PHP up on its own, so each had a cache of compiled scripts and an APCu segment of its own: a script was compiled once per server, and an entry the application keeps in APCu was missed and paid for once per server. On Exponential with four servers, the administration dashboard -- about 2.3 s of database work when its query cache misses -- took 2.3 to 3.3 s on each of the four in turn after every write it depends on, and 3 of 8 requests landed on a server that had not paid yet, where PHP-FPM, one pool with one APCu, paid once. Started once with `Q.webserver.instances` set, the server now forks the others itself after PHP has set up its shared memory and before any of them binds the port, so all of them and all their workers use one opcode cache and one APCu, as the children of one FPM pool do. Each is forked twice and starts a session, so none is the parent of another; each writes its own pid file (`server.pid`, `server.1.pid` ...) and start record; `QBIX_FORKED_INSTANCE` names it, so a reload comes back as the same instance and forks nothing. `reusePort` is implied. See [architecture.md](docs/architecture.md#one-start-shared-caches-qwebserverinstances); `tests/unit-instances-share-memory.php` covers it (pid files, no parent among them, both answering, one APCu counter counting every request once, a reload, and ending one leaving the other).
- **`Q_WebServer_CompatFileWrapper::nativeStats()`: the size and time of a whole list of files with PHP's own `stat()`.** Under the include wrapper every `filemtime()` and `filesize()` is answered through libcurl's file protocol, about 30 microseconds a file against 3 for PHP's own stat, because every swap of the wrapper leaves a resource behind for the life of the worker. An application that looks at thousands of files at once can now hand over the list: one swap for all of it, the wrapper back in place before it returns (also when a stat makes an error handler throw), nothing remembered. Exponential's help index compares ~9 000 pages every few seconds; under the wrapper that took 310 to 410 ms and now takes what PHP-FPM takes, about 100 ms with the rest of the look. See [compatibility.md](docs/compatibility.md#many-files-at-once-nativestats); `tests/unit-compat-native-stats.php` covers it.

### Updated

- **`sbin/qbixserver.phar` is rebuilt from these sources**, stamped v0.0.4.56.

## v0.0.4.55 — the server warns when the application's cache file loads classes the transform never reaches

2026-10-21

### Added

- **A class that `Q.web.appCache.file` loads besides its own is reported at start.** That file is loaded in the server process before the source transform is in place, and every worker inherits what it compiled, so such a class never gets the transform: its `header()`, `setcookie()` and `exit` stay PHP's own, which do nothing under the CLI SAPI, and nothing says so. With Exponential this went unseen for two weeks: the kernel's cache class started loading its file helpers, and every download on the server went out as `text/html` without its `Content-Type`, `Content-Disposition` or `206`. The server now compares the declared classes and included files before and after loading the file. Each file or class beyond the listed one that the transform would change is logged as a warning naming the file and the classes, with what goes wrong and the fix, and is shown on the control panel's Cache tab; one the transform would leave unchanged is only listed there, as information. Engine files are not counted. `Q.web.appCache.allow` (class names or file paths) takes a file or class off the list; `Q.web.appCache.strict: true` refuses to start when a loaded class needs the transform. See [cache.md](docs/cache.md#an-applications-own-cache); `tests/unit-app-cache-preload.php` covers it (a clean file, a helper calling `header()`, a helper the transform would not change, a second class in the file itself, a function library, both allow forms and strict mode).

### Updated

- **`sbin/qbixserver.phar` is rebuilt from these sources**, stamped v0.0.4.55.

## v0.0.4.54 — Velocity installs and runs on PHP 8.0 (Red Hat Enterprise Linux)

2026-10-20

### Added

- **PHP 8.0 is supported: `composer.json` requires PHP 8.0 or later instead of 8.1**, so Composer installs the engine on Red Hat Enterprise Linux 9, whose default PHP is 8.0 (AppStream), and on RHEL 8 with the `php:8.0` stream. Nothing new is required -- no package, extension or setting: no shipped file uses syntax newer than 8.0, every newer function is used behind a check, and the places where 8.0 behaves differently are handled by the engine (below). The whole unit suite runs on PHP 8.0 to 8.5; on 8.0 only the cases that need 8.1 syntax (enums, first-class callables) are skipped, with the reason printed. [rhel.md](docs/rhel.md) is the new page for it: why 8.0 works, what differs there, installing on RHEL 8 and 9 (AppStream or Remi), the extensions and their EL packages, systemd, SELinux and the firewall, and how to verify an installation.
- **The EL 9 package installs on the distribution's default PHP 8.0.** It depends on `php-cli >= 8.0`, and no module stream has to be enabled first. Every release now installs it in a clean AlmaLinux 9 container on AppStream's PHP 8.0, checks the `lite` extension set and serves a page as the service user, besides the takeover from `qbix-webserver` (which runs on the `php:8.2` stream the former package needed).
- **`envvars` reaches the server's environment, as Debian's `/etc/apache2/envvars` does.** At start-up the server reads the `envvars` file of every tree in its stack (base first, the top overlay winning) and exports what it sets before anything is forked, so every worker sees it with `getenv()` (and in `$_ENV` and `$_SERVER`) — whichever shell started or restarted the server, and whatever that shell had set. Until now only the `*_RUN_*` settings were read from it. The file is still read, never run: a value only a shell could work out (`$X`, `` `cmd` ``, a backslash, a bare value with a space) is not exported, and a variable the server was started with is kept. Names that change how programs are loaded or found, who the process is, or that collide with request headers are refused with a line on standard error: `PATH`, `LD_*`, `DYLD_*`, `MALLOC_*`, `HTTP_*`, `PHPRC`, `PHP_INI_SCAN_DIR`, `GLIBC_TUNABLES`, `HOME`, `USER` and the others listed in [layout.md](docs/layout.md#envvars-the-servers-environment). `--layout` lists the refused lines under `envvarsRefused`. The start record a restart reuses leaves out what came from the file, so a changed value is taken at the next restart. `tests/unit-envvars-export.php` covers it, end to end through a pool worker.

### Updated

- **On PHP 8.0 a worker puts the statics of a class first loaded during a request back to their declared values.** PHP 8.0 keeps a user class's static values in the same table as its declared defaults (unless the opcode cache made the class immutable), so `ReflectionProperty::getDefaultValue()` answers with the value the property holds now. The snapshot took that for the default: a class first loaded in a request was "reset" to that request's values, and every later request in the worker began with them. With Exponential the siteaccess stayed the first request's, so after one request for the public site the administration interface answered as the public site. On 8.0 the declaration is now read from the class's source and evaluated in its scope and namespace (`Q_WebServer_Snapshot::declaredDefault()`); the warm-up guard uses the same reader. A worker holding a static whose default cannot be told -- a class from `eval()` -- is replaced after that request instead of carrying it. `tests/unit-snapshot-declared-defaults.php` covers every form a declaration takes, on every version.
- **On PHP 8.0 private and protected statics are put back between requests.** Reflection reaches them there only after `setAccessible(true)`, which the snapshot now calls on 8.0 (and only there: 8.5 deprecates it). They used to be skipped without a word, so they leaked from one request to the next.
- **The dashboard's log tail shows new lines on PHP 8.0.** It read a log's size through PHP's stat cache, which on 8.0 still held the size of the previous poll.
- **The extension manifest's PHP minimum is 8.0**, so `qbixctl ext:check` and the start-up check run on an 8.0 interpreter instead of stopping with "PHP 8.0 is older than the minimum".
- **The documentation says PHP 8.0 to 8.5** wherever it named a version: README, requirements, packages, running, workers (the zygote runs on 8.0 as well), images (AVIF needs 8.1), the API discovery and benchmark pages.
- **A changed script is compiled once for all workers when the opcode cache checks timestamps on every include.** The include wrapper dropped the cache's compile of any file whose mtime had moved since that worker last served it, also when the cache (`opcache.validate_timestamps=1`, `opcache.revalidate_freq=0`) already recompiles a changed file by itself. Each worker then threw away the compile another worker had just stored and compiled the file again, and every discarded copy stayed in shared memory as waste. With a large generated data file — the 17 and 20 MB help indexes Exponential rebuilds whenever a help page changes — this cost every worker a full compile (about a second) per change, and in a test with eight workers and a 17 MB file changed three times, the waste reached 252 MB instead of 126 MB; once the cache is that full of waste nothing more can be stored, and every include compiles again (about a second each here) until a restart. In that mode the wrapper now leaves the compile to the cache; with `validate_timestamps=0` or `revalidate_freq` above 0 it still drops it, as before. `tests/unit-compat-shared-compile-kept.php` covers it.
- **`sbin/qbixserver.phar` is rebuilt from these sources**, stamped v0.0.4.54.

## v0.0.4.53 — SVG files are served sandboxed

2026-10-15

### Added

- **SVG files go out with `Content-Security-Policy: sandbox; default-src 'none'; style-src 'unsafe-inline'` and `X-Content-Type-Options: nosniff`.** An SVG opened directly (its URL in the address bar, an `<object>`, an `<iframe>`) is a document of the origin it came from, and a browser runs its script. Every `.svg` and `.svgz` the server sends as a static file now runs nothing and loads nothing that way; shown with `<img>` or from a style sheet it renders as before. Over HTTP/1.1 and HTTP/2, from the in-memory copy, and for an `X-Accel-Redirect` answer; a header `Q.webserver.headers` already names is not sent twice. A second line of defence for applications that store uploaded SVG images (Exponential sanitizes them on upload). `Q.webserver.svgSandbox: false` turns it off. See [security.md](docs/security.md#svg-files); `tests/unit-svg-sandbox-headers.php` covers it.

### Updated

- **`sbin/qbixserver.phar` is rebuilt from these sources**, stamped v0.0.4.53.

## v0.0.4.52 — the dashboard's live status follows the browser's session

2026-10-12

### Fixed

- **The dashboard no longer sits on a red "Connecting" after its session has ended.** The page wrote the session token it was loaded with into its WebSocket URL, and the server checked the session only at the handshake. A dashboard left open stayed green on a session that had ended (seven days after sign-in, a sign-out, a password change) until the next restart closed the socket; from then on every reconnect presented the dead token, was refused with a 403 the page cannot see, and was retried every two seconds without end, even after signing in again in another tab. The page now leaves the cookie session's token out of the URL, so each reconnect presents the browser's current `Q_panel_token` cookie, and the session token no longer appears in the access log lines of `/Q/ws`.
- **A session still waiting for its second factor opens nothing on the admin surface.** Through the cookie it opened `/Q/dashboard` and its WebSocket, `/Q/stats`, `/Q/metrics` and `/Q/phpinfo` with the password alone. `Q_WebServer::adminCredential()` now applies the rule of `Q_WebServer_Panel_Auth::validateToken()` to every credential.

### Updated

- **An open dashboard socket is closed when its session ends.** The two-second heartbeat checks the session that admitted each socket; the page is told (`{"type":"auth","ok":false}`) and the socket closed with code 4401. Sockets opened with `Q.dashboard.token` or from this machine stay open.
- **`GET /Q/ws` without `Upgrade` says whether this browser would be let in**, as JSON: 200 `{"ok":true}`, or 403 with the sign-in page that returns to the dashboard. Answered over HTTP/1.1 and HTTP/2 alike (over HTTP/2 the path used to fall through to the application's 404).
- **The header status says what is going on and recovers by itself**: Live (green), Connecting or Reconnecting (amber), Signed out with a sign-in link, or Offline (red). Retried with a backoff of 1 s doubling to 10 s and never given up; at once when the tab is shown again, comes back from the back-forward cache or the network returns; a connection without a heartbeat for ten seconds is replaced. See docs/dashboard.md, "The live status in the header".
- **`sbin/qbixserver.phar` is rebuilt from these sources**, stamped v0.0.4.52.

## v0.0.4.51 — the warm-up's request ends before the pool forks

2026-10-12

### Updated

- **The warm-up's request ends before the pool forks.** The script named by `Q.webserver.warmup` runs in the parent, and for an application it is a request -- Exponential's renders the front page through its kernel -- but nothing ended it, and what it registered lives in the compatibility layer, which the statics snapshot leaves alone. Every worker inherited it: the shutdown functions the warm-up registered ran in each worker's first request beside the request's own, and with a fresh worker per request (`forkPerRequest`) in every request; the headers and response code it set went out with those responses (with persistent workers they were in the snapshot, so in every response); its error and exception handlers were installed in requests that never set them; a session it opened kept its file locked in every worker; its ini and environment changes stood until a worker's first request ended. The pool now ends that request after the warm-up, succeeded or failed, before the snapshot and the first fork: the shutdown functions are dropped without running (they belong to a render nobody received), headers, response code and the Platform's response state are cleared, handlers are unwound to the boot ones, a session is released unwritten, ini values and environment are put back, and the output buffers it left open are discarded. The startup log says what was dropped. See [reset.md](docs/reset.md#warming-the-pool-in-the-parent-and-the-one-trap-in-it). `tests/unit-warmup-request-does-not-reach-workers.php` covers both worker modes; it fails on v0.0.4.50.
- **A request's `$_SESSION` ends with the request**, as under PHP-FPM. Superglobals are not part of the statics snapshot and the worker did not rebuild this one, so a later request in the same persistent worker that started no session still saw the previous visitor's session data in it.
- **`sbin/qbixserver.phar` is rebuilt from these sources**, stamped v0.0.4.51.

## v0.0.4.50 — a HEAD over HTTP/2 is its headers only, and a stop drains its connections

2026-10-12

### Updated

- **A HEAD over HTTP/2 is answered with a single `HEADERS` frame carrying `END_STREAM`, and no `DATA`.** A HEAD for a page PHP rendered was sent its whole body as DATA frames, which a strict client rejects: curl with a current nghttp2 reported `Error in the HTTP2 framing layer` (or `stream 1 was not closed cleanly: PROTOCOL_ERROR`) for every rendered page, while older clients dropped the stray bytes silently. The connection now knows the request was a HEAD and drops the body itself, for a rendered page, a cached one, a static file, a streamed answer and the server's own error pages alike. The headers are the GET's: `Content-Length` and `Content-Encoding` included, computed from the body exactly as for the GET (a large static file states its size, or nothing when the GET would compress it).
- **A HEAD over HTTP/2 is answered from the response cache**, from the GET's entry, as over HTTP/1.1. It was never asked, so a monitor sending HEAD rendered the page every time. The application's cache (`Q.web.appCache`) is asked for a HEAD as the GET it stands for, so its answer states the GET's length instead of an empty body's.
- **A streamed answer to a HEAD ends at its head**, over HTTP/1.1 and HTTP/2, and the worker is told to stop as for a client that left. It ran the script to its end only to drop every piece, holding a stream slot (`maxStreams`) all the while; for an event stream, until `streamTimeout`. A fork-per-request child no longer writes chunks after the head of a HEAD either.
- **The server's own HTTP/1.1 answers to a HEAD carry no body**: the 403 for a type not served, a 404, and the pool's 502, 503 and 504 pages.
- **A stop drains gracefully.** Each HTTP/2 connection is sent `GOAWAY` with `NO_ERROR` and its last stream; the streams up to it are answered in full, a stream opened after it is refused with `REFUSED_STREAM` so the client retries it elsewhere, and the connection closes as soon as it is done. An idle HTTP/1.1 keep-alive connection is closed at once. A stop used to wait out the whole drain timeout (five seconds) whenever a browser held a connection open for reuse, with the listener already closed, and then closed those connections without a word, failing every request multiplexed on them together. Measured on a test server with one request in flight: exit after 1.4 s instead of 5.2 s, and the connection ended by GOAWAY instead of cut.
- **`sbin/qbixserver.phar` is rebuilt from these sources**, stamped v0.0.4.50.

## v0.0.4.49 — streaming responses from persistent pool workers

2026-10-12

### Added

- **Streaming responses from persistent pool workers.** A response that asks to stream -- `Content-Type: text/event-stream`, `X-Accel-Buffering: no`, or `Q_WebServer_State::setStreaming(true)` -- is sent as it is written: its status and headers on the first `flush()`/`ob_flush()`, then what the script printed on every flush, chunked over HTTP/1.1 and as DATA frames over HTTP/2, with no `Content-Length`, no compression and nothing stored in the response cache. A pooled worker used to collect the whole response and send it when the script ended, so Server-Sent Events arrived all at once at the end (measured: 40 events written 500 ms apart, all delivered at 20.7 s, with a `Content-Length`); only a fork-per-request child without a pool could stream. See [workers.md](docs/workers.md#streaming-responses). `tests/unit-pool-streaming.php` covers both protocols.
- **A client that leaves a stream ends it.** The server notices at once over HTTP/1.1 and within a second over HTTP/2 (`RST_STREAM` or a closed connection) and tells the worker: with `ignore_user_abort` off the script ends at its next flush, as under PHP-FPM, and with it on `connection_aborted()` returns `1`. The worker then serves the next request; it used to run the script to the end for nobody. `flush()`, `connection_aborted()`, `connection_status()` and `ignore_user_abort()` are now provided by the compatibility layer in pooled requests.
- **`Q.webserver.streamTimeout`** (default `300` s): how long a streaming response, or a request with `Accept: text/event-stream` before its first byte, may run instead of `requestTimeout`. At the limit the stream is ended cleanly, so an `EventSource` reconnects. A stream used to be killed at `requestTimeout` (30 s) with nothing sent at all.
- **A cap on streams: `Q.webserver.streamShare`** (default `0.25` of `workers`, at least one) **or `Q.webserver.maxStreams`** (an absolute number). Each open stream holds a worker; past the cap a request for an event stream is answered `503` with `Retry-After: 5`, and the rest of the pool stays free for pages.
- **`Q.webserver.retryWithin`** (default `10` s): see below.

### Updated

- **A request whose worker died is run again only when that is safe.** Only a `GET`, `HEAD` or `OPTIONS` that was lost within `retryWithin` seconds of reaching its worker, that is not a request for an event stream, and of whose answer nothing was sent, is retried (once). A long `GET` used to be retried however long it had run, so it ran twice; the log now says why a request was not run again. A stream whose worker dies part-way is cut short (HTTP/1.1 closes without the last chunk, HTTP/2 resets the stream) rather than answered with a second status line.
- **An HTTP/2 connection with a stream in progress, or a request still with its worker, is not closed as idle** after `Q.web.http2.limits.idleSeconds`, however quiet the socket.
- **An HTTP/2 request answered at once by the pool (a refusal) no longer leaves a half-made stream behind**, which every later `WINDOW_UPDATE` for it tripped over with PHP warnings.
- **`Q_WebServer_State::isStreaming()` reads the header names case-insensitively**, so `header('content-type: text/event-stream')` opts in like `Content-Type`.
- **`sbin/qbixserver.phar` is rebuilt from these sources**, stamped v0.0.4.49.

## v0.0.4.48 — the full Docker images load event after sockets

2026-10-11

### Fixed

- **The `full` Docker images load `event`, and PHP starts in them without a warning.** `docker-php-ext-enable` names an extension's ini file after it and PHP reads `conf.d` in name order, so `event` loaded before `sockets`, whose symbols it uses, and failed with `undefined symbol: socket_ce`. Every PHP command in the image began with that warning, which broke the image test that reads the first line of `vc-qshell --version`, and every `full` image failed its build test from v0.0.4.42 on. `event` is now enabled as `zz-docker-php-ext-event.ini`, after every `docker-php-ext-*.ini` (`loadAfter` in `packaging/docker/debian-build-deps.json`), and an extension is recorded as installed in `image-extensions.txt` only when PHP loads it: one that does not is left out, with its ini removed, instead of being listed as installed while `qbixctl ext:check` found it missing.
- **`sbin/qbixserver.phar` is rebuilt from these sources**, stamped v0.0.4.48.

## v0.0.4.47 — a key a script adds to $_SERVER ends with its request

2026-10-09

### Fixed

- **A `REQUEST_*` key a script adds to `$_SERVER` ends with its request.** Between two requests a persistent worker keeps the `$_SERVER` keys the server provides and removes the rest, but it kept every key starting with `REQUEST_`, so a key an application recorded under that prefix (a request filter's verdict, for instance) was still there on the next request the same worker served. Only the `REQUEST_*` keys the server sets for every request survive now: `REQUEST_METHOD`, `REQUEST_URI`, `REQUEST_SCHEME`, `REQUEST_TIME` and `REQUEST_TIME_FLOAT`. `tests/request-keys-reset.sh` covers it.
- **`sbin/qbixserver.phar` is rebuilt from these sources**, stamped v0.0.4.47.

## v0.0.4.46 — a stop is bounded and leaves nothing behind, and a file read through the compat wrapper is read whole

2026-10-07

### Fixed

- **A stop or restart can no longer hang.** A worker killed while it held the shared APCu lock left that lock held for ever; the parent's next cache lookup then waited on it, stopped accepting connections and never acted on SIGTERM. A worker now ends on SIGTERM, SIGINT or SIGALRM only at a point where it holds no APCu lock (inside an `apcu_entry` callback it exits, which releases the lock first), and the request timeout sends SIGTERM first and SIGKILL only after `Q.webserver.requestTimeoutGrace` (default 5 s). Workers forked by the server itself now honour SIGTERM too.
- **A graceful stop is bounded.** On SIGTERM or SIGINT a short-lived process keeps the deadline `Q.webserver.shutdownTimeout` (default 15 s); at the deadline it kills the server and everything it started, including what is left in its process group, so no process can keep serving the ports after a stop. See [workers.md](docs/workers.md) and [configuration.md](docs/configuration.md). `tests/unit-shutdown-bounded.php` covers it.
- **Files read through the compat file wrapper are read whole.** Every local file opened through `Q_WebServer_CompatFileWrapper` is a user-space stream, and PHP returns at most 8192 bytes per `fread()` on one; an application loop that requested 16384 bytes and counted 16384 sent each file half-sized with status 200, a matching Content-Length and a cached copy of the short body (downloads were cut to half their size, range requests too). `fread()` is now replaced for such streams with a read that returns the length asked for or the rest of the file; sockets and pipes keep their normal short reads. `tests/unit-compat-fread-full-length.php` covers file sizes, ranges, empty files and sockets.
- **`sbin/qbixserver.phar` is rebuilt from these sources**, stamped v0.0.4.46.

## v0.0.4.45 — Q.webserver.fallback serves the file it names

2026-10-05

### Fixed

- **`Q.webserver.fallback` works.** A string fallback and `{"file": ...}` called a method that did not exist, so any configured fallback ended the request in a fatal error instead of the page it named. As [routing.md](docs/routing.md#fallback--spa-routing-custom-404-catch-all) describes, a string now names a file answered with 200 through the static file path (the single-page application catch-all; a `.php` file is run when `Q.webserver.scripts` allows it), and `{"file": ...}` is answered with 404 and the file as the page. A file outside the root or with an extension the server does not serve is not sent; the request gets the server's own 404. `tests/unit-fallback.php` covers each form.
- **`sbin/qbixserver.phar` is rebuilt from these sources**, stamped v0.0.4.45.

## v0.0.4.44 — forwarded protocol headers are honoured only from trusted proxies

2026-10-05

### Updated

- **`HTTPS` and `REQUEST_SCHEME` follow a forwarded protocol only from a trusted proxy.** `X-Forwarded-Proto` (or the header named in `Q.webserver.proxy.headers.proto`), `CloudFront-Forwarded-Proto` and Cloudflare's `CF-Visitor` are read only when the connection comes from an address in `Q.webserver.proxy.trusted`, the same list that decides `REMOTE_ADDR`. Of a comma-separated `X-Forwarded-Proto` the first entry counts. A TLS connection is HTTPS from any client. The pool, the php-cgi and subprocess paths and `--app` all ask the same helper, `Q_WebServer_Proxy::clientProto()` (and the new `isHttps()`), and take TLS from the request's own connection rather than from whether a TLS listener exists. A proxy that sets the protocol header has to be listed in `Q.webserver.proxy.trusted`, which is loopback only (`127.0.0.1`, `::1`) unless configured.
- **The trusted proxy settings are documented.** [configuration.md](docs/configuration.md) lists `webserver.proxy.trusted` and the `ip` and `proto` headers, and the `Q_WebServer_Proxy` class comment no longer says that Cloudflare's addresses are trusted by default: the default is loopback only.
- **`sbin/qbixserver.phar` is rebuilt from these sources**, stamped v0.0.4.44.

## v0.0.4.43 — Logs panel tail now uses an after= byte cursor, appends without re-rendering, handles rotation, and shows live/paused state visibly.

2026-10-05

### Updated

- **Logs panel tail now polls with a byte cursor.** The `logs` API accepts an `after=` parameter and returns only the lines appended since that byte offset, plus `rotated=true` when the log file was rotated or truncated. The JavaScript `loadLogs()` appends new rows instead of re-rendering the whole view, stops on errors, and restarts cleanly after rotation.
- **Logs controls and status are more visible.** The Tail button now shows an on/off dot and a "Live" badge, the stats line is clearer, and the output has an empty-state hint and better responsive styling.
- **Panel view parameters are preserved across tabs.** `window.Q_VIEW_PARAMS` and `history.replaceState` keep filters and the active tab in the URL.

### Fixed

- **Tail button no longer fails silently.** API or network errors now update the stats line and stop the tail loop.

## v0.0.4.42 — persistent workers report each request's own start time and read sessions without a warning; uwebserver becomes a small static file server with a GNU command line, safe defaults and four security reviews; the packages install the shell as vc-qshell

2026-09-30

### Fixed

- **A pool worker reports each request's own start time.** `$_SERVER['REQUEST_TIME_FLOAT']` and
  `REQUEST_TIME` were inherited from the process that forked the worker and never set again, so in a
  persistent worker every request claimed to have started when the server did. An application that keys a
  per-request cache on `REQUEST_TIME_FLOAT` -- Exponential does -- kept that cache for the worker's whole
  life and served one request's data to the next. `executeScript()` now sets both when the request starts,
  as every SAPI does.
- **The compat session handler reads each value from its own bytes.** It decoded every value from the whole
  rest of the session string, which PHP 8.3 and later reports as `unserialize(): Extra data` for every key
  but the last -- a warning per key on every request a persistent worker served -- and found the next key by
  serializing the value again and skipping that many bytes, so wherever that is not the stored text (a
  float, an object with `__serialize` or `__sleep`) the keys after it were misread. The end of each value is
  now found by scanning the serialize format; anything else is decoded as before, without the warning.
- **`uwebserver` never starts on an argument it does not know.** It took any
  argument other than its about flags as leave to serve, on every interface at
  port 8080, which is the port the application server uses: `uwebserver --help`,
  `-h` or a misspelt option started a server. The whole command line is now read
  first, the GNU way (`--name=VALUE`, `--name VALUE`, the one-dash spellings,
  bundled short options, `--`); an unknown option, a missing or malformed value
  or a stray word is reported on standard error with
  `Try 'uwebserver --help' for more information.` and exit status 2, and nothing
  is started. `--help` prints the usage and exits 0.
- **Its defaults are safe.** It listens on `127.0.0.1:8000` unless told
  otherwise; every interface only with `--listen='*:PORT'`. `SO_REUSEPORT` only
  with `--reuse-port`, so a second start on a port in use fails instead of taking
  a share of a running server's connections. As root it serves only with `--user`
  (dropped once the ports are open) or `--allow-root`.
- **Four security reviews** (memory safety and parsing; resource exhaustion;
  privileges and TLS; hardening and fuzzing), every finding with its severity,
  fix and test in `docs/uwebserver.md`, "Security". Among them: a request head
  that filled the buffer was dropped and its rest read as new requests (now
  `431` and closed); the TLS handshake blocked the whole server; there was no
  timeout of any kind; responses ignored a full socket; running out of
  descriptors made the loop spin; a connection on descriptor 0 was never closed;
  the request was barely parsed (now strictly, RFC 9112); a path could not leave
  the root only because nothing served files (now `openat2` with
  `RESOLVE_BENEATH`, `..`, `%2F` and NUL refused, dot names hidden); logs and the
  pid file are never a second name of another file; root does not read a
  configuration file others may change; TLS 1.2 offers only forward-secret AEAD
  ciphers, no session tickets, no compression, no renegotiation.

### Added

- **`uwebserver --root=DIR` serves files:** GET and HEAD, `ETag` and
  `Last-Modified` with conditional requests, one byte range, index files and the
  redirect to a directory's slash, `--directory-listing`, `--gzip-static`,
  `--mime-types`, `--cache-control`, `--header`, `--hidden-files`,
  `--symlinks=inside|never`. Without `--root` it gives the built-in answers of
  the benchmark, as before.
- **Options for every common need:** `--listen` and `--tls-listen` (repeatable,
  IPv4 and IPv6), `--bind`, `--port`, `--tls-port`, `--backlog`; `--cert`,
  `--key`, `--chain`, `--tls-min-version`, `--tls-ciphers`,
  `--tls-ciphersuites`; `--workers`, `--max-connections`, `--max-requests`,
  `--max-header-size`, `--max-uri-length`, `--max-body-size`, and five timeouts;
  `--access-log` (common, combined or json), `--error-log`, `--quiet`,
  `--verbose`; `--daemon`, `--pid-file` (locked), `--user`, `--group`,
  `--chroot`; `--config=FILE` with the same names (or `UWEBSERVER_CONFIG`),
  `--print-config`, and `--check` (`--test-config`), which checks everything the
  start needs and serves nothing.
- **A manual page, `docs/uwebserver.1`, bash completion, and a Makefile:**
  `make -C native/uwebserver` builds `sbin/uwebserver` hardened (PIE, full
  RELRO, stack protector, `_FORTIFY_SOURCE`) and with `-Werror`; `make sanitize`
  builds it with AddressSanitizer and UndefinedBehaviorSanitizer; `make fuzz`
  builds the fuzz harness of the request parsing
  (`native/uwebserver/fuzz_request.c`, also a libFuzzer entry point); `make
  install` installs the program, the manual page and the completion.
  `docs/uwebserver.md` is the full reference.
- **The packages install the shell as `/usr/bin/vc-qshell`**, a link to
  `bin/qshell.php` in the installed tree, and the container image as
  `/usr/local/bin/vc-qshell`. Not `qshell`: `/usr/bin/qshell` is Qiniu's
  command-line tool. 0.0.4.41 did not install the shell as a command at all.

### Removed

- The first 960 lines of `uwebserver.c`, generated by a U-to-C translator and
  never called, and with them the compiling of `u_runtime.h` (6 650 lines); the
  response cache, which kept whole responses with their `Date` and `Connection`
  headers. `u_runtime.h` and `u_merkle_cache.h` are still in the tree, compiled
  by nothing.

### Compatibility

- Every option and spelling of 0.0.4.41 still works: `--port`, `--tls-port`,
  `--cert`, `--key`, in both spellings, and the about flags. A port given as a
  bare number works and says `--port` is the spelling to use.
- What a caller may notice: the default address and port (`127.0.0.1:8000`
  rather than `0.0.0.0:8080`; `--port=N` binds `127.0.0.1:N`); as root, `--user`
  or `--allow-root` is needed; `--cert` without `--key` is an error rather than
  plain HTTP; the `Server` header is `uwebserver`, not `U/1.0`; the start-up line
  is a log line on standard error. `/health` keeps its keys.
- `sbin/uwebserver`, the committed binary, is built from these sources with the
  Makefile (GCC 11.5 on EL 9, x86-64, linked against the system's OpenSSL 3).
  The one committed until now had been built at v0.0.4.30 (its `--version` said
  so), without any hardening, and started on any argument. On another system,
  build it with `make -C native/uwebserver`.

### Tests

- `tests/unit-pool-request-time-per-request.php`: two requests from one persistent worker each report their
  own `REQUEST_TIME_FLOAT` (fails without the fix: both carried the same time).
- `tests/unit-compat-session-decode.php`: sessions written by PHP's own encoder from awkward values (floats,
  `|` and `;` in strings, nested arrays, objects with `__serialize` and `__sleep`, an enum) come back as
  `session_decode()` reads them, with no warning.
- Ten new tests, each building uwebserver from its sources and starting it only
  on 127.0.0.1 and a free high port: `unit-uwebserver-cli.php` (144 cases),
  `-static.php` (98), `-config.php` (98), `-tls.php` (23), `-process.php` (46),
  `-docs.php` (234), `-parser.php` (54), `-limits.php` (30), `-privileges.php`
  (22), `-hardening.php` (23). They pass under AddressSanitizer,
  UndefinedBehaviorSanitizer and LeakSanitizer (`UWEB_TEST_CFLAGS`) with no
  report. The request-parser fuzzer ran 13 393 920 inputs in ten minutes under
  both sanitizers and found nothing.
- `tests/unit-nfpm-render.php` checks `/usr/bin/vc-qshell` and that nothing
  named `qshell` is installed; `tests/unit-moved-programs.php` compares `--help`
  and a usage error of both uwebserver paths when the binary has a `--help`.
- `native/uwebserver/u_runtime.h` and `u_merkle_cache.h`, no longer compiled since the generated
  code was removed, are removed too. `docs/uwebserver.md` gains "Upgrading from 0.0.4.41
  or earlier": the new default address, root and bad options, and that nothing in
  a site starts uwebserver.

## v0.0.4.41 — the programs move to sbin/ and bin/, and every former path keeps working

2026-09-30

### Renamed

- **The daemon and its administration commands are in `sbin/`, the user
  commands in `bin/`,** the way the Filesystem Hierarchy Standard lays out a
  system: `qbixserver.php`, `qbixctl.php` and `qbixconsole.php` are
  `sbin/qbixserver.php`, `sbin/qbixctl.php` and `sbin/qbixconsole.php`;
  `qshell.php` is `bin/qshell.php`; the committed phar is
  `sbin/qbixserver.phar`; the uwebserver binary is `sbin/uwebserver` and its
  C sources (`uwebserver.c`, `u_*.h`) are in `native/uwebserver/`, with the
  sources rather than in either program directory. `bin/qbix-appinfo.php` stays
  where it is. Each program reads the engine's files from the directory above
  its own, from a checkout, a Composer vendor copy and the phar alike; the phar
  carries the same layout and its stub runs `sbin/qbixserver.php`. The table
  of what moved, and why, is in `docs/layout.md`, "Programs".
- **The packages install `qbixserver`, `qbixctl` and `qbixconsole` in
  `/usr/sbin`**, and the systemd unit starts `/usr/sbin/qbixserver`. The
  wrappers are `packaging/sbin/`; the container image puts them in
  `/usr/local/sbin`.

### Compatibility

- **Every former path still works, with nothing to change.** `qbixserver.php`,
  `qbixctl.php`, `qbixconsole.php` and `qshell.php` at the top of the tree are
  forwarders that run the new file in the same process: the command line, the
  process id and title (`ps`, `pkill -f 'qbixserver.php.*--port=N'`), standard
  input and output and the exit status are the new program's. A server
  started by an old path shows the same command line as before and is found,
  reloaded and restarted by `qbixctl` exactly as it was started; `qbixctl`
  itself starts `sbin/qbixserver.php` and counts a server started by either
  path as this engine's. `bin/qbixserver.phar` is the same file as
  `sbin/qbixserver.phar`, byte for byte (a copy, so it is there however the
  tree was unpacked); `bin/uwebserver` execs `sbin/uwebserver`;
  `packaging/bin/qbixserver`, `qbixctl` and `qbixconsole` are links to
  `packaging/sbin/`. The packages keep `/usr/bin/qbixserver`, `qbixctl` and
  `qbixconsole` as links, for units, scripts and users without `/usr/sbin` on
  their `PATH`, and `/usr/share/exponential-velocity/bin/qbixserver.phar` as a
  link to the phar.
- The one visible difference: a forwarder writes a line on standard error
  saying where its program moved, only when standard error is a terminal.
  `QBIX_MOVED_QUIET=1` silences it there too.
- Composer's `bin` lists `sbin/qbixserver.php`, `sbin/qbixctl.php`,
  `sbin/qbixconsole.php` and `bin/qshell.php`, so `vendor/bin/` carries all four.
- A program that drives the server from its own code finds everything through
  `Q_WebServer_Ctl` as before: `serverScript()` is `sbin/qbixserver.php` (or
  `qbixserver.php` in a tree from before this release), the new
  `serverScripts()` lists both paths, `engineDir()` reads a `$sourceDir` that
  names `sbin/` as the directory above it, and `Q_WebServer_Shell_Entry` finds
  `bin/qshell.php` and `sbin/qbixconsole.php`, or the former files in an older
  tree.

### Updated

- `build-phar.php` writes `sbin/qbixserver.phar` and its copy at
  `bin/qbixserver.phar`; `build-app.php`, `build-binary.sh` (its binary is
  `sbin/qbixserver`), the release recipes, the source kit and the workflows use
  the new paths. `tests/phar-is-current.php` also checks that the stub runs
  `sbin/qbixserver.php` and that the two phar paths are the same file.
- The service examples in `service/`, the README and every document name the
  new paths.

### Tests

- `tests/unit-moved-programs.php`: every former path and its new path answer
  `--help`, `--version`, `-V`, `--about` and usage errors with the same
  standard output, standard error and exit status (qbixconsole `list` and
  `help`, qbixctl without a command, qshell `-c` with a failing command, both
  phar paths, both uwebserver paths); standard input reaches the program
  through a forwarder (`qshell --exec`); the note appears only at a terminal
  and not with `QBIX_MOVED_QUIET=1`; real servers started by the former path
  and by `qbixctl` serve and are restarted with their exact command line by the
  new and the former `qbixctl`, and one started without a pid file is restarted
  from its process table entry; both phar paths serve and
  `phar://.../qbixserver.php` still runs the server; the phar carries the new
  layout and the forwarders; `Q_WebServer_Shell_Entry` and `Q_WebServer_Ctl`
  find the programs from the engine's directory, from `sbin/` and in a tree of
  the former layout. 147 cases.
- `tests/unit-nfpm-render.php` checks that the packages put the programs in
  `/usr/sbin`, links in `/usr/bin` and nothing else there, the tree under
  `/usr/share/exponential-velocity` with the phar link, the unit's
  `/usr/sbin/qbixserver`, and that every link points into the package.
  `packaging/ci/test-package.sh` checks the same on an installed package.
- `tests/unit-about.php` covers the programs at both paths. Every other test
  runs the programs at their new paths; `tests/phar-serves.sh` defaults to
  `sbin/qbixserver.phar` and is still run against `bin/qbixserver.phar`.
- `tests/unit-worker-pool-dynamic.php` waits for a fixed pool's workers
  instead of counting them the moment its port answers: the pool forks them
  after it listens, so a loaded machine failed a pool that was starting
  normally (got 0, want 3).

## v0.0.4.40 — qbixctl restart brings a server back as it was started, and its default log is the server's own

2026-09-30

### Fixed

- **`qbixctl restart` restarts with the options the server was started
  with.** It stopped the server and then started one with only the options
  given to `restart` itself -- the pid file, the configuration -- so a
  server started with `--root`, `--port`, `--https-port`, `--host`,
  `--workers`, `--keep-globals` or any other option came back with the
  default root and ports, and the start timed out waiting for it. A server
  started with a pid file now writes how it was started beside it
  (`<pid file>.json`): the whole command line, the PHP interpreter's own
  `-d` settings, the directory it was started in, the `QBIX_*`,
  `*_CONF_DIR`, `*_STATE_DIR`, `*_DISTRIBUTION`, `*_RUN_USER` and
  `*_RUN_GROUP` variables of its environment, and the file its output goes
  to. `restart` reads that record -- or, for a server that wrote none, the
  process table -- stops the server, starts it again the same way from
  whatever directory and environment `restart` runs in, and waits until
  every port it listened on listens again. Server options given to
  `restart` replace the recorded ones (`qbixctl restart --workers=16`);
  anything after `--` is added.
- **The default server log is never the temporary directory.** Without
  `--log`, `qbixctl start` wrote every server's output to
  `/tmp/qbixserver.log`: one file for all servers on the machine,
  overwritten by each start. It now goes to `Q.webserver.log.dir`; else
  `var/log`, `files/log` or `logs` of the document root or the directory
  above it; else the configuration tree's log directory (`/var/log/qbix`
  for `/etc/qbix`, `/var/log/vc` for Velocity's `/etc/vc`, `QBIX_LOG_DIR`
  when set); else `var/log` beside the document root. A
  `/tmp/qbixserver.log` left by an earlier version is not touched; it can
  be removed by hand.

### Updated

- `qbixctl start` passes on every server option it is given: `--app`,
  `--socket`, `--socket-mode`, `--preset`, `--keep-globals`, `--user`,
  `--group`, `--debug`, `--quiet`, `--verbose`, `--hotreload`,
  `--watchdog` and `--allow-root-workers` as well as the ones it took
  before.
- The test harness for server tests (`tests/fixtures/race-harness.php`) no
  longer turns the response cache off, or sets the source transform, when
  a test says nothing about them: every test now runs with the server's own
  defaults, which is what an installation gets. This is how the wrong
  cache default fixed in v0.0.4.39 stayed hidden.

### Tests

- `tests/unit-ctl-restart-keeps-options.php` starts real servers: one with
  `qbixctl start` and a full set of options (HTTP and HTTPS ports, bind
  address, workers, pid file, site file, configuration tree,
  `--keep-globals`, a distribution, an option after `--`), restarted with
  `restart --pid`, with a bare `restart` from another directory and
  environment, and with `restart --workers=3`; and one started by hand
  with a relative root, an interpreter `-d` setting and no pid file,
  restarted from its process table entry. Each comes back with the same
  command line, ports, directory, environment and log. 32 cases.
- `tests/unit-ctl-default-log.php` checks the order of the default log
  places and that a real `qbixctl start` without `--log` writes to the
  installation's `var/log` and nothing to the temporary directory.
  17 cases.

## v0.0.4.39 — the response cache is off unless a setting turns it on

2026-09-30

### Fixed

- **No cache setting means no cache.** The server's built-in defaults set
  `Q.web.cache.enabled` to `true`, although `docs/cache.md`, the README and
  `Q_WebServer_Cache::init()` all said `false`. A server that configured
  nothing about the cache therefore kept every public page it served, in
  `files/cache/reverse` below the application directory; and one that
  enabled the cache through its cache module and later disabled the module
  (`qbixctl dismod cache`, `mod:disable cache`) went on caching after a
  restart, because the module was the only file that said anything about
  the cache. The default is now `false`.

### Behaviour change

- **Enabling the cache is an explicit `enabled: true`**, in a module such as
  `mods-available/cache.conf` or in the site's own file. An installation
  whose cache module or configuration states `enabled: true` caches exactly
  as before; the site file (`--config`) still wins over a module, and a
  setting saved in the control panel over both. An installation that relied
  on the old default, with no `enabled` anywhere, stops caching: add
  `"Q": { "web": { "cache": { "enabled": true } } }` to keep it. A module
  that sets only `dir`, `defaultTtl` or other cache settings no longer turns
  the cache on by itself.

### Tests

- `tests/unit-cache-off-unless-enabled.php` starts real servers on a page
  sending `Cache-Control: public, max-age=300`: with no cache setting (no
  hit, nothing stored anywhere), with the cache module enabled (hits, stored
  in its directory), with the module disabled by the engine's own tool and
  the server restarted (no hit, nothing stored), and with `enabled` true and
  false in the site file. 4 of its 15 cases fail against v0.0.4.38.

## v0.0.4.38 — large uploads get a clean 413 or arrive whole, and compressed files open through the file layer

2026-09-29

### Fixed

- **A body over `post_max_size` gets a 413 the client can read.** Over
  HTTP/1.1 the 413 was written and the connection closed at once, with the
  body still arriving; closing a socket that has unread data makes the
  kernel reset the connection, and depending on timing the client saw the
  reset instead of the 413. The refusal now carries `Connection: close`,
  and what the client still sends is read and discarded until it stops
  (`Q.webserver.timeout.linger`, 5 s of silence, and
  `Q.webserver.timeout.lingerTotal`, 30 s in all) before the connection is
  closed. The check is made from the request head, before any body is kept.
- **HTTP/2 applies `post_max_size` too.** It never did: a body over the
  limit was held whole and handed to a worker, and came back as a 502 for
  every upload from 8 MB up. A `content-length` over the limit is now
  answered 413 on its own stream before any DATA is kept, a body without one
  is refused on the DATA frame that takes it over, the stream is then reset
  with `NO_ERROR` so the client stops sending, and the connection and its
  other streams carry on. Discarded DATA is credited back to the connection
  window.
- **Chunked request bodies.** A chunked body had no size check at all (it
  reached a worker and came back 502), was taken as complete wherever the
  text `\r\n0\r\n` first appeared inside its data, and on a kept-alive
  connection its bytes were left in the buffer as if they were the next
  request. Chunked bodies are now parsed chunk by chunk as they arrive:
  refused with 413 on the chunk that passes the limit, complete exactly
  where the last chunk and its trailers end, 400 for a malformed chunk
  size.
- **Binary uploads just under the limit.** A request travels to its worker
  as JSON, with a binary body base64-encoded, and the worker refused any
  request frame over a fixed 10 MB. An upload of about 7.5 MB or more --
  inside the default `post_max_size` of 8 MB -- therefore made the worker
  exit without a word, and the visitor got a 502. The frame limit now
  follows `post_max_size`, and the parent's deadline for handing a large
  frame to a worker grows with its size instead of a flat two seconds.
- **Slow uploads are not cut off.** The read timeout ran from the
  connection's accept, and a kept-alive connection's idle timer kept
  running while its next request arrived, so an upload taking longer than
  the timeout was closed part-way through. The head of a request has
  `Q.webserver.timeout.read` seconds from its first byte; a body may take as
  long as it keeps arriving, the timeout counting from its last read.
- **Framing from the head only.** `Content-Length` and
  `Transfer-Encoding` were looked for anywhere in the buffer, so a body
  containing that text -- an uploaded log file -- could be read as framing.
- **`post_max_size = 0`** means no limit, as in PHP; it used to refuse
  every request with a body.
- **Compressed files through the file layer.** The Compat file wrapper had
  no `stream_cast()`, so PHP could not put a zlib stream on a file opened
  through it: `gzopen()`, `copy()` into or out of a `.gz`, and every
  `compress.zlib://` path -- an Exponential package is a `.tar.gz` -- failed
  with "can not be opened for reading" under the server and worked under
  PHP-FPM. `stream_select()` on such a file threw.
- **Stream options on files.** The wrapper answered every stream option
  with false, so `stream_set_blocking()` and `stream_set_timeout()` failed
  and `stream_set_write_buffer()` returned -1 on every file. They now reach
  the file.
- **No stray warning from a quiet open.** A file opened with error
  reporting off (PharData creating an archive, `@fopen()`) printed a
  warning the plain file layer does not give.

### Tests

- `tests/unit-request-body-limit.php`: bodies at, under and over the limit,
  sent whole before reading the answer; chunked bodies over the limit, at
  it, with the terminator text inside the data, malformed, and two on one
  connection; bodies trickled in over three times the read timeout, on a
  new and on a kept-alive connection; framing text inside a body. 22 of its
  39 cases fail against v0.0.4.37.
- `tests/http2-request-body-limit.php`: 413 and `RST_STREAM(NO_ERROR)` for
  an oversized `content-length` and for a body without one, discarded DATA
  credited to the window, other streams served, a body at the limit whole.
  5 of its 16 cases fail against v0.0.4.37.
- `tests/unit-compat-wrapper-streams.php`: the same stream calls with and
  without the wrapper, including a `.tar.gz` built, read and extracted with
  PharData. 13 of its 31 cases fail against v0.0.4.37.

## v0.0.4.37 — multipart form fields with nested names reach $_POST as PHP builds them

2026-09-29

### Fixed

- **Nested field names in a multipart body.** The multipart parser
  understood one level of brackets: `tags[]` and `a[b]` worked, but
  `Attributes[0][id]` was stored under that literal string, so the
  application found no `Attributes` at all. The same fields sent urlencoded
  go through `parse_str()` and arrived intact, so the fault showed only in
  forms posted as multipart -- which includes every `fetch()` with a
  `FormData` body. Both multipart parsers, `Q_WebServer::parseMultipart()`
  and `Q_WebServer_Compat::parseMultipart()`, now build `$_POST` and
  `$_FILES` through the new `Q_WebServer_FormData`, which registers the
  names with `parse_str()` -- the code PHP registers every request variable
  with -- and puts the values in afterwards, so binary values never pass
  through the query-string encoding. Nested brackets, `[]` appends at any
  depth, mixed numeric and string keys, repeated names, spaces and dots in
  top-level names, unmatched brackets and `max_input_nesting_level` behave
  as in PHP.
- **`$_FILES` in PHP's layout.** A file field named `f[a][b]` gives
  `$_FILES['f']['name']['a']['b']`, and the same for `full_path`, `type`,
  `tmp_name`, `error` and `size`. As in PHP, an empty file field reports
  `UPLOAD_ERR_NO_FILE` with no type and does not count towards
  `max_file_uploads`; the file name loses any path the client sent
  (`full_path` keeps it); a file that was not kept has no temporary name and
  a size of 0; and uploads disabled, one file too many or a file field with
  broken brackets leave out that file and every later one, while text
  fields are still read.
- `tests/unit-multipart-form-fields.php` posts each case to `php -S` and to
  both parsers and requires identical results: keys, order, types and the
  uploaded files' contents.

## v0.0.4.36 — a warm-up that fails halfway no longer answers every request with its page

2026-09-28

### Fixed

- **A failed warm-up leaves nothing of its request in the workers.** The pool
  snapshots statics and globals after `Q.webserver.warmup`, and every worker
  restores that snapshot before each request. A warm-up that threw in the
  middle of a render stopped before its own clean-up, so the snapshot held
  that render's request -- address, route, visitor, open output buffers --
  and every worker began every request as that one. On an installation whose
  warm-up failed while its template cache was being cleared, half of the
  signed-in requests for the admin dashboard came back as the public front
  page, rendered for an anonymous visitor and marked publicly cacheable. The
  new `Q_WebServer_WarmupGuard` captures the parent's state before the
  warm-up and, when it throws, puts it back before the snapshot and the fork:
  output buffers the warm-up opened are discarded, superglobals and globals
  get their earlier values back (globals it added are removed), and the
  statics of classes declared during the warm-up return to their declared
  defaults, closures excepted (Composer's ClassLoader keeps its include
  helper in one). The classes stay loaded, so workers still warm lazily, now
  from a clean parent. The log line says what was undone. Tested by making
  the warm-up fail after a full render and requesting four addresses thirty
  times each, signed in and anonymously: every answer was that address's own
  page.
- **No deprecation for implicitly nullable parameters on PHP 8.4 and later.**
  Eleven parameters with a `null` default and a type are now typed `?Type`.

## v0.0.4.35 — security headers on every response, pages found behind a TLS-ending load balancer, and 401 challenges answered as 401

2026-09-28

### Added

- **`Q.webserver.headers`, `headersOnScripts` and `hsts`.** A static file
  never reaches the application, so served by this server alone a stylesheet
  or an image carried none of the security headers a front end sends, and
  HSTS went out only for a domain with a record of its own in the panel
  store. `Q.webserver.headers` (name => value) is now added to every response
  the server builds itself: static files over HTTP/1.1 and HTTP/2, the
  in-memory copy, 304s, image variants, its own error pages and redirects.
  `Q.webserver.headersOnScripts` adds them to a script's response as well,
  each only where the script did not send that header. `Q.webserver.hsts` (a
  max-age, an object with `maxAge`, `includeSubDomains` and `preload`, or a
  string) sends Strict-Transport-Security on every response over TLS and
  never over plain HTTP; a domain's own HSTS record still wins. A header
  already present, in any letter case, is never replaced or sent twice;
  names that are not HTTP tokens, values with CR, LF or NUL, and the framing
  headers are ignored. Nothing changes without the settings.
  `tests/unit-response-headers.php` holds it.
- Embedded OpenType fonts (`.eot`) are served with their media type.
- GitHub funding metadata, the same as the other se7enxweb packages.

### Fixed

- **The application's page cache finds pages behind a load balancer that
  ends TLS.** `Q.web.appCache` got scheme and host from the connection only.
  Behind a load balancer forwarding to `exp:8080`, the worker saw
  `X-Forwarded-Proto` and `X-Forwarded-Host` and stored the page for
  `https://www.example.com`, while the server process asked for `http` and
  `exp:8080`, so the page was never served from there. `serve()` now also
  gets `headers` (every request header, lower-case names) and `port` (the
  listener's), so the application can work scheme and host out as its own
  code does. Applications that ignore the new keys are unaffected. Exponential
  uses it from its HTTP cache (se7enxweb/exponential#103).
- **`header('WWW-Authenticate: ...')` answers 401** unless the call names a
  code, as PHP does, so an authentication challenge no longer goes out as
  500. `getallheaders()` and `apache_request_headers()` fall back to the
  request's headers in pool workers, where they returned nothing.
- **A static file is served whole to a client that takes no gzip when
  precompression is on.** When precompression had nothing to offer, its empty
  result was sent as the body: a 200 with `Content-Length: 0`. A HEAD for a
  large file on plain HTTP now describes what the GET sends.

### Updated

- **The exponential preset brings its own static, script and front
  controller lists** when the configuration names none. Started with the
  preset and no lists, an application served every file below its root and
  ran any PHP file. The lists are the ones the application ships and are
  only supplied where the configuration sets none, so narrower lists are
  never widened.
- **The tests rebuild the phar first and run against it.** The phar used to
  be rebuilt by its own workflow at the same time as the tests ran, so a push
  that changed the sources failed `phar-is-current` and the commit carrying
  the rebuilt phar was never tested. The tests workflow now rebuilds it in
  its first job, commits it back to main on a push there, and hands it to
  every suite.

---

## v0.0.4.34 — workers run as the site's user, not as root, and the response caches pause for a maintenance window

2026-09-27

### Added

- **Workers give up root.** Started as root, the server kept root in every
  worker, so each file a worker wrote under the site (image variations,
  caches, logs of the application) belonged to root while the site's own web
  server runs as the site's user: the site could not change or remove them,
  and the two servers raced on the same files. The master keeps root for what
  needs it — the ports, the certificates, reloads — and the zygote, every
  worker, fork-per-request children and scheduled tasks give it up right after
  they are forked, before any application code runs. Like Apache's `User` and
  `Group`: `--user` / `--group`, `Q.webserver.user` / `Q.webserver.group`, or
  `QBIX_RUN_USER` / `QBIX_RUN_GROUP` (a distribution adds its own prefix, vc
  `VC_RUN_*`) from the environment or the `envvars` file; left out, the owner
  and group of the document root. Root is refused unless
  `--allow-root-workers` / `Q.webserver.allowRootWorkers`; a user or group that
  does not exist stops the start before anything is bound, and a worker whose
  switch fails is ended instead of serving as root. The directories the
  workers write (`Q.web.cache.dir`, `Q.web.appCache.dir`,
  `Q.webserver.precompress.dir`, `Q.webserver.writable`) are handed to that
  user at start. `docs/workers.md` has the details; `tests/unit-runas.php`
  holds it.
- **`Q.web.cache.pauseFile`.** While the file named there exists, neither the
  response cache nor the application's cache answers: every request reaches
  the application. An application puts it there while it must answer
  everything itself — a maintenance window, an installation rebuilding its
  database — so visitors see its maintenance page and not pages stored before.
  Looked at no more than twice a second per worker.

---

## v0.0.4.33 — an application reading its own PHP files gets the files, not the transformed source

2026-09-27

### Fixed

- **Reading a PHP file gives its own bytes.** The compat file wrapper
  transformed every `.php` file opened for reading, not only those opened by
  `include` and `require`, so `file_get_contents()`, `md5_file()` and `fopen()`
  on application source returned the rewritten code. An application that
  checks its own files saw each such file as changed: Exponential's upgrade
  check (Setup › System Upgrade › File consistency) listed about 330 kernel and
  library files as modified under Velocity and none under Apache. Only includes
  are transformed now; `tests/unit-compat-read-is-the-file.php` holds it.

---

## v0.0.4.32 — several servers on one port, browsers answered from the response cache, purges seen at once, and the zygote on PHP 8.2 and 8.3

2026-09-27

### Fixed

- **The zygote runs on PHP 8.2 and 8.3.** v0.0.4.30 turned it off there, because
  a socket handed to it with `SCM_RIGHTS` arrived as another one. The fault is
  in how PHP puts a `Socket` object into the message; sent as a stream
  resource, the same socket arrives intact on PHP 8.1 and later. Each worker's
  connection is now handed over as the stream it is, the start-up self-test
  checks that same path, and the zygote runs on 8.2, 8.3, 8.4 and 8.5. See
  [docs/workers.md](docs/workers.md#forking-from-a-zygote).
- **One refused download no longer holds a release back.** v0.0.4.30 waited on
  a package job whose Docker Hub token request was refused and on a PHP 8.3
  lite build whose doctor had not fetched the musl toolchain; both now retry.
- **Browsers are answered from the response cache when the application's
  cache holds the page.** Its answers were kept in the response cache only
  when uncompressed, and a browser always asks for gzip, so no browser request
  was answered from there: one front page served 724 pages a second at 1.38 ms
  of CPU each. A gzip answer is now kept when gzip is the coding the response
  cache stores for that request (br and zstd are still left to the
  application's cache): 2,637 pages a second at 0.38 ms, and 2,965 at 64
  concurrent (was 741).
- **A purge reaches the response cache within the second.** The server process
  read the generation marker's mtime through the compat file wrapper, which
  remembered it: after a publish, purged pages were served for up to 8 s more.
  The marker's remembered stat is now forgotten before each once-a-second check.
- **Every server holds the same copy of a page.** A compressed answer from the
  application's cache was kept as it came, while a rendered page is minified
  first, so the same page existed in two forms with two ETags, and a browser
  revalidating against another server sharing the port got the whole page
  again. Such an answer is now decompressed, minified and compressed once.
- **PHP 8.5 full binaries build.** The `memcache` extension does not compile
  against PHP 8.5, so every 8.5 full build failed and none has shipped. An
  extension can now be marked unavailable for a PHP version
  (`unavailablePhp` in `build/extensions.json`, static builds only);
  `memcache` is, for 8.5.

### Added

- **`Q.webserver.reusePort`**: several servers can listen on the same port and
  the kernel spreads connections across them, so cached pages use more than
  one core: one server about 3,500 cached pages a second, two 6,600-6,900,
  four 12,200-13,100 (measured on 12 cores, TLS, gzip). See
  [architecture.md](docs/architecture.md#several-servers-on-one-port).

### Updated

- **Requests without a session cookie are answered from the response cache
  before the application's cache** (`Q.web.appCache`), and the application's
  answer to such a request is kept in the response cache (under its own
  rules), so the next one does not ask it again. Requests with a session
  cookie or credentials still go to the application's cache alone. An
  application whose purges should reach the response cache points
  `Q.web.cache.generationFile` at a file each purge rewrites. See
  [docs/cache.md](docs/cache.md#an-applications-own-cache).
- **The Revolt event loop is documented**: which extension each of its drivers
  needs (`ev`, `event`, `uv`), installing one system-wide, configuring and
  forcing the backend, and a measurement: up to 2,000 connections Revolt with
  `ev` was 2-12 % slower than `stream_select`, so `select` stays the
  recommendation. See [architecture.md](docs/architecture.md#revolt).

---

## v0.0.4.31 — pages over HTTP/2 known as secure, sessions where PHP is told to keep them, an application's own page cache asked first, and --version in every program

2026-09-27

### Fixed

- **Pages served over HTTP/2 were rendered as plain HTTP.** HTTP/2 is only
  served over TLS, but its requests carried no HTTPS flag, so the worker set no
  `HTTPS` variable: an application's absolute URLs and its own answer to "is
  this request secure" were wrong, and a page cache keyed by scheme stored
  HTTP/2 pages under `http://`.
- **Sessions went to the temporary directory.** The compatibility layer runs
  sessions itself and read `session.save_path` as a plain directory, so PHP's
  `N;MODE;/path` form (the usual way to make session files readable for the
  site's group) named no directory; set with `-d`, where `;` starts a comment,
  it arrived as `0` and every session went to `/tmp`. Files were created with
  the umask (0644) instead of PHP's 0600. The path is now read as PHP's files
  handler reads it: subdirectory levels, the mode for new files, and no
  collection with levels, which PHP leaves to a cron job.
- **A checkout reported the release and build of its last phar build.**
  `qbix-build.php`, written beside the sources by every phar build, outlived the
  build it described in a checkout of its own. It is now read only where the
  directory has no `.git` of its own.

### Added

- **An application's own page cache is asked before a worker**
  (`Q.web.appCache`: `file`, `class`, `dir`). The response cache skips every
  request with a session cookie; an application that keeps rendered pages per
  visitor or permission set can now answer those in the server process, so a
  hit never wakes a worker. See [docs/cache.md](docs/cache.md#an-applications-own-cache).
- **`--version`, `-version`, `-v`, `-V`, `--about`, `--copyright` in every
  program** — qbixserver, qbixctl, qbixconsole, qshell, qbix-appinfo, build-phar,
  build-app, the phar and static binaries, and `bin/uwebserver`: one GNU-style
  text with the program, release and build, where it runs from, engine, PHP,
  system and extensions, the copyright, the MIT licence and the warranty
  disclaimer.

---

## v0.0.4.30 — v0.0.4.29's worker pool fixed for PHP 8.2 and 8.3

2026-09-27

### What was wrong with v0.0.4.29

**On PHP 8.2 and 8.3, v0.0.4.29's worker pool answered only the first request
of each worker it forked after start; the rest were 502.** v0.0.4.29 turned the
zygote on by default (`Q.webserver.zygote`), and the zygote hands each new
worker its connection with `SCM_RIGHTS`, which is broken in PHP before 8.4:
`socket_recvmsg()` gives back a different socket from the one sent. On PHP 8.4
and 8.5 v0.0.4.29 works as released. If you run v0.0.4.29 on PHP 8.2 or 8.3 and
cannot upgrade yet, set `Q.webserver.zygote` to `false`.

### Fixed

- **The zygote is used only where PHP passes sockets intact.** The server hands
  a socket to itself at start and starts the zygote only when it arrives
  unchanged; otherwise workers are forked from the server as before, and the
  log says why (`zygote off: PHP 8.3.x does not pass sockets between processes
  intact`). The check can never stop the server from starting. PHP 8.2 and 8.3
  run without the zygote, 8.4 and 8.5 with it; a pool that forks under load
  answers every request on all four. See [docs/workers.md](docs/workers.md#forking-from-a-zygote).

---

## v0.0.4.29 — a response cache that is faster and says what it is doing, a control panel to run it, and error pages a visitor can use

2026-09-26

### Upgrading from v0.0.4.28

- **Pool workers are forked from the zygote by default.** `Q.webserver.zygote`
  now defaults to `true`: workers started after the pool come from a process
  forked before the first connection was accepted, so a worker forked while the
  server is busy holds no visitor's connection. Set it to `false` to fork from
  the server as before; without ext-sockets the pool falls back on its own.
- **An uncaught exception's message is no longer sent to the client.** Without
  `Q.webserver.debug` the response is the application's own exception handler,
  as in PHP (`set_exception_handler()`), or else the designed 500 page. The
  message, class, file, line and trace go to the error log as before, and to the
  response only with `Q.webserver.debug`. Anything that parsed the message out
  of a 500 body needs debug on.
- **APCu is used only when it can hold entries.** Under the CLI that means
  `apc.enable_cli=1`; with it off (PHP's default) the cache now says so at
  startup instead of running from disk while its settings said memory.
- **Cached pages are filed under the coding they are stored in.** Brotli and
  gzip clients now share one entry, so the first request for each page after the
  upgrade renders it again.

### Added

- **Optional TOTP two-factor authentication for the control panel, off by
  default.** With `Q.panel.twofactor` on and a device enrolled, panel sign-in
  asks for a time-based code (RFC 6238, HMAC-SHA1, 6 digits, 30-second step,
  ±1-step skew) after the password, with one-time recovery codes as a fallback.
  The engine has no new dependency: the codes are computed with `hash_hmac`.
  The secret and the recovery-code hashes live in the locked panel store beside
  the password hash and never leave the machine except the one-time enrollment
  views. A correct password gives only a pending session until a valid code
  promotes it; a wrong or replayed code is refused and feeds the same lockout as
  a wrong password. Enroll and manage it in the panel's Security tab or with
  `qbixctl panel:2fa` (status/enroll/confirm/disable/recovery); the CLI's
  `disable` is the local recovery path for a lost authenticator. When the flag
  is off, sign-in is byte-for-byte as before, even with a device enrolled. See
  [docs/2fa.md](docs/2fa.md).
- **A Cache tab in the control panel** to run the response cache from the
  browser: live hit rate, where hits come from, APCu memory, the stale and
  refused counts; settings with presets that are kept by the panel and survive a
  restart; clear, purge by URL or pattern, warm a page; a browser of stored
  pages. Its API is under `/Q/api/cache`. See [docs/dashboard.md](docs/dashboard.md).
- **An optional in-process memory layer in front of APCu** for cached pages
  (`Q.web.cache.memory.maxEntries`, off by default): about 12% less CPU per hit
  for large pages, no change for small ones.
- **`/Q/health` reports where cache hits come from** (the validator index,
  memory, APCu, disk), the APCu segment's size, use, entries and expunges, and
  refused stores.
- **`Q.dashboard.hidePanelRequests`** keeps the server's own `/Q/` requests out of
  the dashboard's counts, top paths and live log (off by default).
- **`Q.webserver.zygote`** and **`Q.compat.statTtl`** (how long a worker keeps
  what it knows about files across requests; 1 second measured 13% less CPU per
  rendered page).
- **Per-domain SNI certificate selection**, and client IP and user agent on 5xx
  metrics (never cookies).
- **`docs/panel.md`**: signing in to the control panel, starting with its default
  password; **`docs/cache-audit.md`**: the response cache audit and its measurements;
  and a README section on how Exponential Velocity differs from Qbix.

### Fixed

- **Keep-alive:** the last response before `keepAlive.max`, and a 5xx, promised
  `Connection: keep-alive` and then closed the connection; about one request in
  a thousand failed. Both now say `Connection: close`.
- **Error pages:** every error the server answers itself is the designed page,
  in plain words, on HTTP/2 as well as HTTP/1.1 -- a blocked path over HTTP/2 was
  the bare word "Forbidden", and a worker that stopped or timed out sent
  "Worker died" or "Request timed out" as text.
- **An open dashboard doubled the cost of every request:** its stats were rebuilt
  for each request; they now go out at most once a second.
- **The static file cache stopped taking files once full;** it now evicts the
  least recently used.
- **`q=0` in Accept-Encoding was ignored** by the response cache, static files and
  precompressed files.
- **A zygote hand-off interrupted by a signal** was taken for a dead zygote.
- **`tests/bench-load.php` reported one CPU too few.**

### Updated

- **Response cache:** a HEAD for a cached page is answered from the cache; the
  APCu copy is kept through the stale-while-revalidate window; `purge()` says how
  many entries it removed.
- **Pool workers** remember which paths exist for the rest of a request, and
  forget file facts after another program runs.
- **The dashboard's swap figure** reads used / total and is coloured by how fast
  pages come back from swap, not by how much is parked there.
- **Documentation:** worker memory, reset cost and the shim count, from
  measurements: a worker holds 1.3–1.9 MB of private memory with nothing loaded
  and about 10 MB for a full CMS; the reset takes 0.55 ms and 4.6 ms; the default
  event loop stops a pool below about 1,000 workers; 44 functions are shimmed.
  Earlier pages said 120–200 KB, 5,000 workers per GB and 0.03 ms.
- The old `ghcr.io/se7enxweb/qbix-webserver` image is marked deprecated in favour
  of the exponential-velocity image; the illumos platform check runs on demand.

---

## v0.0.4.28 — domains, certificates and a shell in the control panel, and scripts that run only when listed

2026-09-25

### Upgrading from v0.0.4.27

- **The control panel's credentials and sessions moved, and are trusted only
  when no one else can change them.** With a configuration tree they live in
  `<conf>/acl/panel.json` and `<state>/sessions/`; without one, in `local/`
  beside the application as before. An existing password is carried over on the
  first start (the old file is kept, renamed). Every directory from the store up
  to `/` must belong to root or the server's user and not be writable by group
  or others; otherwise the panel is locked. The common case after an upgrade is
  an application directory left `0775` by a umask of `002`: the refusal, the
  start-up log and `qbixctl panel:check` name that directory and the fix
  (`chmod g-w,o-w <dir>`), or set `Q.panel.aclDir` / `Q.panel.sessionsDir` (or
  start with `--conf-dir`) to keep the panel's files elsewhere. See
  `docs/dashboard.md`.
- **The access log's default format is now `vhost`:** the `qbix` format plus the
  host name, in quotes, at the end of each line. A log reader anchored at the end
  of the line (fail2ban, a GoAccess custom format) needs updating, or set
  `"Q": {"web": {"log": {"format": "qbix"}}}` to keep the old lines.
- **Listed scripts, front controllers and static paths are opt-in.** Nothing
  changes until `Q.webserver.scripts`, `Q.webserver.frontControllers` or
  `Q.web.static.paths` is set; see Added below and `docs/configuration.md`.
- **The `iopoll` event loop is opt-in.** `auto` chooses Revolt when it is
  installed, else `stream_select`, as v0.0.4.27 did; `iopoll` runs only when
  asked for (`QBIX_EVENT_LOOP` or `Q.webserver.eventLoop`), until it has been
  tested against the real `Io\Poll`.
- **The control panel starts with a default key that must be changed** at the
  first sign-in, and passwords are now checked against rules and stored with
  bcrypt. An existing password keeps working. See `docs/passwords.md`.
- **The operating-system package was renamed to `exponential-velocity`** (deb
  and rpm), with the service unit `exponential-velocity.service` and the
  `/usr/share/exponential-velocity`, `/var/lib/exponential-velocity` and
  `/etc/default/exponential-velocity` paths. Installing it over an installed
  `qbix-webserver` package upgrades in place: it declares Replaces/Obsoletes,
  carries the settings and state across, re-enables and restarts the service if
  it was running, and leaves `/usr/share/qbix-webserver` as a symlink so old
  references keep working. See `docs/packages.md`.
- **The project's default branch is now `main`** (was `maintain`), and the
  package it publishes is `se7enxweb/exponential-velocity`.

### Added

- **Only listed scripts run by name, and only listed files are served as they
  are** (contributed by @fwoldt). `Q.webserver.scripts` names the scripts a
  request may run under their own name; `Q.webserver.frontControllers` maps
  path patterns to scripts (`{"^/api/": "index_rest.php"}`); and
  `Q.web.static.paths` lists the patterns a file must match to be sent as it
  is. Anything else goes to the front controller, as an application's
  `.htaccess` would send it, so a bundled tool or a command-line script is not
  run by being asked for, and protected uploads stay behind the application's
  download view. The response cache starts a new generation when the lists
  change, so nothing stored before is answered after.
- **Domains in the control panel.** The domains in use (listeners, certificate
  names, Host headers seen, site files), a record per domain with a status
  (active, suspended with 503, disabled), aliases, subdomains and a document
  root per domain with host routing on HTTP/1.1 and HTTP/2, redirects (HTTP to
  HTTPS, preferred `www` or bare host, custom path and host forwarding), HSTS,
  custom error documents, the certificate covering each domain with issuing or
  renewing it for one domain, and per-domain traffic linked to the Logs tab.
- **An SSL tab in the control panel**: the served certificate, every
  certificate by expiry, safe settings, renew and reload, and a bounded
  certificate history.
- **The Q shell**, a drop-down console on every server view (`` ` `` or the
  toolbar): zsh-style line editing, commands for the server (`server`, `ssl`,
  `conf`, `site`, `mod`, `cache`, `logs`, `workers`, `ext`), pipes and
  scripting, tiers with a password step for the commands that change the
  server, jobs, tabs and splits, window controls, a REST API, and a history of
  a hundred thousand entries paged to the console and searched on the server.
  Server commands run as the server, with its configuration; everything else
  runs as the configured shell user. An application the server recognises can
  add its own commands. See `docs/shell.md`.
- **One registry of the PHP applications the server recognises**, used by the
  panel's Apps and Frameworks tabs and the autohost, so an installation served
  from its own directory is no longer invisible.
- **Bookmarkable control panel tabs**, and a Logs tab that filters by text,
  method, status and host.
- **A metrics view for browsers at `/Q/metrics`**; scrapers keep the Prometheus
  text format.
- **A PHP extension baseline**: one manifest of the extensions the server
  provides, the `ext:*` commands, a check at start, in `/Q/health` and on the
  dashboard, and `docs/requirements.md` and `docs/extensions.md`.
- **Release builds for every platform, PHP version and variant**, computed from
  the extension baseline, with a source kit and checksums; deb and rpm packages
  for Debian 12 and 13, Ubuntu 22.04 and 24.04, and EL 9 and 10; and Docker
  images for every PHP version and variant on amd64 and arm64. See
  `docs/binaries.md`, `docs/packages.md` and `docs/docker.md`.
- `qbixctl panel:password` to set the control panel password from the command
  line, and `qbixctl status`, `stop` and `graceful` finding a running server
  without its pid file.
- The previous exceptions of an uncaught error in the log, each with its file
  and line; with `--debug`, the place, trace and causes in the response too.
- Documentation pages of lessons, general and hard-won.

### Fixed

- **A second server on the same certificate directory and port took HTTPS
  away from the first.** Each server now keeps its own copy of its certificate
  and removes only its own and those of stopped servers; the shared
  self-signed pair is replaced only when it lacks a name that is asked for,
  and keeps the names it had. A stopping server no longer removes another
  server's pid file or stops its watchdog.
- **An include of a file being rewritten in place could run the head of one
  version joined to the tail of the next.**
- **The shell works in every form the server ships in** -- the phar, the
  packages, the container image and the static binaries -- where it answered
  that its runner was missing (as a `429`, shown as "too many jobs"). A
  missing runner answers `503` with the reason.
- **Shell commands** no longer print nothing when the console's WebSocket is
  refused, the WebSocket is no longer refused on every TLS page, jobs no
  longer report exit code 1 when the server's child reaper reaches them first,
  server commands get the server's configuration, `-f` works anywhere on the
  line, and commands no longer receive the server's sockets or environment.
- **The server stopped minutes after the shell was used** with a dashboard
  open.
- **The `iopoll` event loop failed to load**; every backend now behaves the
  same and is tested.
- The control panel flashed its sign-in form on reload, and a signed-in panel
  session was not recognised by the dashboard and the other `/Q/` views.
- The panel answered the application's 404 over HTTP/2, the component cache
  could not be switched on, and settings the worker pool ignored now apply.
- The server died at start with a document root directly under `/`, such as a
  container's `/app`.
- `ext:build` in the source kit rebuilt the phar from a tree without its
  designs.
- The OpenBSD and NetBSD platform jobs, which had failed on every run.
- **The `full` static binaries build again on every platform.** What
  static-php-cli cannot build, or builds without registering, is left out per
  platform with its reason: `rar` everywhere (its upstream branch is gone),
  `gmssl` everywhere (built but never registered), `mysqlnd_ed25519` and
  `mysqlnd_parsec` (shared only), `protobuf` (conflicts with `grpc`), `yac` on
  arm64 (no atomic compare-and-swap it recognises) and on Windows (breaks
  `redis`' igbinary detection), and on Windows also `xlswriter`, `ds` and `xz`.
  `ext:plan --variant=full --platform=<platform>` lists them.

### Updated

- **The server's own pages are compressed on HTTP/1.1** (gzip, or brotli when
  available), share one stylesheet, and meet contrast and heading-order
  checks; the dashboard, PHP Info and metrics views use the control panel's
  header, navigation and colours.
- **Every control panel settings write goes through the panel store's lock**,
  and the shell's old files move into the state directory.
- The compat file wrapper tests paths with string comparisons instead of
  regular expressions.
- Panel passwords may repeat digits, symbols and separators; only the whole
  host name is forbidden.
- Every command-line script starts with `#!/usr/bin/env` and is executable.
- A newer push cancels the Docker and platform runs still queued for an older
  commit on the same branch.
- A failed static PHP build on Linux or macOS shows static-php-cli's own
  compiler errors in the job, as the Windows build already did.
- The documentation and help text match what the code does.

---

## v0.0.4.27 — HTTPS that looks after itself, a worker pool that sizes itself, and workers that stay the size they started

2026-09-24

`v0.0.4.26` was tagged on 2026-09-23 but never released: it had no section
here, so the workflow built it and stopped, as designed. It is still a
version on Packagist. Everything it contained is described below, so a
reader moving from `v0.0.4.25` needs only this section.

### Added

- **HTTPS that needs no setup and no attention.** With no certificate
  configured the server makes its own self-signed one, through a chain of
  providers tried in order (ECDSA, then SHA-256 RSA, then the `openssl`
  command, then the system's snakeoil pair), so it works where one of them is
  missing or refused. It follows the host names it is reached by, renews
  before expiry, and swaps a new certificate into the running server without
  a restart or a dropped connection. HTTPS comes up before HTTP. Every step is
  reported through events, so the log says what was tried and why it failed.
- **Certificates from wherever you keep them, and Let's Encrypt built in.**
  PEM or DER files with their chain, a directory, a `.zip`, `.tar.gz`,
  `.tar.bz2` or `.rar` archive, or a PKCS#12 bundle; and an RFC 8555 ACME
  client for Let's Encrypt or any other ACME CA, run as a background job with
  backoff so a CA outage never touches serving. See `docs/https.md`.
- **A worker pool that runs only the workers it needs.** It grows with load
  up to `Q.webserver.workers` and retires idle ones down to
  `Q.webserver.spareWorkers` (measured on an Exponential install: 7,094 MB held
  by a fixed pool of 590, 626 MB dynamic). A worker's
  death never costs a request that could still be served: a GET, HEAD or
  OPTIONS it had not started answering runs once more on another worker; a
  POST is never run twice and gets a 502.
- **A configuration directory laid out like Debian's `/etc/apache2`**:
  `qbix.conf`, `ports.conf`, `envvars`, and `conf-`, `mods-` and
  `sites-available` with `-enabled` symlinks. Overlay trees can be stacked on
  `/etc/qbix`, and a distribution option lets an engine built on this one add
  its own. See `docs/layout.md`.
- **`qbixconsole` and `qbixctl`**: a console with commands, aliases,
  abbreviations and help that needs no library, and apache2ctl-style control
  (`start`, `stop`, `restart`, `status`, `configtest`) for the server.
- **Every command line accepts GNU and BSD option spellings**: `--name=value`,
  `--name value`, `-name=value`, `-name value`, bundled one-letter flags and
  `--no-flag`.
- **Designs on disk for the server's own pages**, so the dashboard, panel,
  documentation, directory listing and error pages can be restyled without
  editing the engine. See `docs/designs.md`.
- **A toolbar linking the server's own views**, and documentation pages on
  the layout, the console, designs, the response cache and workers.
- **A generation marker for the response cache**: a deploy invalidates every
  cached page by touching one file.
- The exception class, file, line and a short trace in the log when a
  script's exception reaches the worker.
- Icons, a web app manifest and link previews for the server's own pages.
- A pooled request is told the port it arrived on and the address it came
  from.
- `QBIX_SHIP_VERSION=vX.Y.Z.N` for `build-phar.php`, so a release's phar
  shows the version being released. It is built before its tag exists, and
  every release phar until now named the release before it.

### Fixed

- **A file rewritten after start could keep running its old code.** Three
  separate paths, all closed: files the parent warm-up had included were
  served as the warm-up saw them until a restart; a regenerated script ran its
  previous compile when the opcode cache does not check timestamps on every
  include; and a file rewritten while a worker sat idle was served once more
  from the old compile. File stats and included files no longer go stale
  within a request or within the same second either.
- **Under PHP 8.2 and 8.3's function JIT (`opcache.jit=1235`) the source
  transform wrote a script's code twice.** Once the transform loop turned hot
  the JIT compiled it mid-call and the compiled loop restarted from the first
  token while keeping its output. PHP 8.4 and later, tracing mode, and no JIT
  were unaffected. The loop is now written so the JIT compiles it correctly,
  and the test suite runs under 1235 again.
- **The admin surface and cluster join were open to anyone who could reach
  the port**, and a set of lower-severity issues from an audit are closed:
  request framing (bare LF and obs-fold), log injection, response-cache
  personalisation, dashboard injection through the Host header, and HPACK
  decoded-size amplification. The HPACK check first applied to every header
  block and broke every browser's HTTP/2 connection; it now applies only to
  table-size updates.
- **HTTP/2:** browsers that cancel streams across many reloads were cut off as
  a rapid-reset attack (and every GOAWAY now logs why it was sent); requests
  could be left unread in the TLS buffer; a pooled response cancelled the
  reader of its whole connection; in fork-per-request mode a script's answer
  closed the connection, leaving signed-in pages without their header and
  styles; and one request for an unknown `/Q/` path hung the whole server.
- **A newly forked worker ended every TLS connection open at that moment.**
- **Request bodies of 0–47 and 58–255 bytes were refused** as
  "Content-Length is not a number".
- **An application's session name and cookie lifetime were ignored**, and
  cached rewrites outlived a change to the rewrite rules.
- A pooled script answered `HEAD` with its body and saw no `PATH_INFO`.
- `php://input` in a worker printed a PHP 8.2+ deprecation for a dynamic
  `$context` property into the response where `display_errors` is on.
- The server's own certificate, and the test certificates, were refused where
  the system will not sign with SHA-1.
- `--verify-binary` printed PHP warnings for an unsigned file instead of
  saying so, and `--sign-binary` exited 0 when it could not sign.
- The dashboard: Top paths ran the count and the average time together,
  System RAM is coloured by severity, the Live requests memory column was
  empty with the newest entries hidden at the bottom, and TLS visitors were
  recorded as `0.0.0.0`.
- One hanging test hung the whole unit run and left the servers it had
  started behind; the runner now times each test out.

### Fixed

- **Every request left an output buffer behind, so persistent workers grew
  without limit.** The response was captured in a buffer opened per request
  with `ob_start(null, 0, 0)`; flags `0` make a buffer impossible to remove
  *and* impossible to clean, so each request's buffer -- with its whole page in
  it -- stayed on the stack for the life of the worker. Measured on an
  Exponential install at ~2 MB a request: one worker at 1.1 GB after 600
  requests. The same happened in the in-process server. Responses looked
  right, because the body was read from whichever buffer was on top -- except
  when a script left a buffer of its own open, when only that buffer's content
  was sent. There is now one capture buffer per process, reused and emptied
  each request (`Q_WebServer_Capture`), and buffers a script leaves open are
  part of its response.
- **Every request left its error handler behind.** PHP keeps each handler
  that `set_error_handler()` replaces on an internal stack no PHP code can
  see, and the between-request reset "restored" the boot handler by setting
  it -- one more push. Exponential installs a method of its eZDebug instance,
  which holds everything the request logged, so every request's debug log
  stayed in the worker: ~1 MB a request, 4 MB for a search page. The reset
  now pops handlers until the boot one is current, compared by identity.
- **The file wrapper leaked a resource on every filesystem call.** To reach
  the disk, the compat `file://` wrapper unregistered and re-registered
  itself, and each registration is a resource PHP frees only when a request
  ends -- never, in a worker. Exponential makes up to 14 000 such calls a
  request. Missing paths and directory listings are now answered with
  `glob()`, which bypasses the wrappers; `fstat()` on an open file no longer
  unwraps; the transform sends `file_exists()`, `is_dir()` and `is_file()`
  to shims that ask the OS directly; and repeated stats of a path within a
  request are remembered (forgotten on any write through the wrapper and at
  the end of the request). Per-request calls went from thousands to
  hundreds. A transformed file's stat now carries its mtime, without which
  the opcode cache would not store it, so transformed scripts are no longer
  recompiled on every include.
- `is_link()` was false for every link under the compat wrapper, which
  answered link queries with `stat()` instead of `lstat()`.
- **Includes no longer cost a leaked resource each.** A template engine
  includes the same compiled templates over and over (~1 900 includes of a
  few dozen files on one search page), and each was a real open through the
  wrapper. Included files are now read once and their bytes kept (at most
  4 MB per process), served while a real stat taken in the same request
  still matches their mtime and size -- so what runs is always the file as
  it is on disk. Mixed traffic now grows a worker ~0.1 MB a request.
- **`$db or die(...)`, `else exit;` and `$ok || exit(1)` ended the worker.**
  The source transform's member test was written `$isMember = is_array($prev)
  and (...)`; `=` binds tighter than `and`, so it assigned `is_array($prev)`
  alone, and any `exit` or `die` after a keyword or operator counted as a
  method call and stayed a real exit. Every such exit in an application killed
  the worker serving it.
- **A worker that exited deleted the server's pid file and killed its
  watchdog.** The cleanup is a shutdown function registered in the parent,
  and every forked worker inherited it -- so a worker replaced at its memory
  ceiling, retired at the application's request, or crashed, ran it on the
  way out. The server kept serving, but `status` and `stop` could no longer
  find it. It now acts only in the process that registered it.
- **Cyclic garbage piled up in workers.** PHP runs its cycle collector only
  when the root buffer fills, and raises that threshold whenever a run finds
  little, so in a process that never ends a request, one request's
  self-referencing objects outlived it: ~47 KB a request on an Exponential
  install. The between-request reset now collects cycles; the buffer only
  ever holds one request's candidates, so it is cheap.
- **Fewer wrapper registrations still.** With an engine archive in use the
  wrapper also swapped out `phar://` -- one more registration -- around every
  operation, even on plain files; it now does so only for phar paths. And
  `filemtime()` and `filesize()`, which return one number each, are sent by
  the transform to shims that ask libcurl's `file://` (which bypasses PHP's
  stream wrappers) and never put a partial stat in PHP's stat cache; includes
  use the same. A worker now makes ~12 registrations a request where it made
  12 600.
- **Edited and regenerated files are picked up without a restart.** The
  opcode cache reads its clock only at request startup, which a persistent
  worker never repeats, so it never revalidated a cached script: a
  regenerated template or an edited class ran its old compile until the
  server restarted. The wrapper now invalidates a script's compile when it
  sees the file's mtime move. The transform cache had the same fault -- an
  edited file that needs the transform kept its old transformed source --
  and now re-transforms on a changed mtime.

Together: a worker that grew ~2 MB a request (1.1 GB after 600 on an
Exponential install) now holds a flat heap -- ~2 KB a request, the few
registrations left -- bounded in any case by the worker memory ceiling below.

- **The "Worker Memory (COW)" card reported several times the real memory.** It
  summed each worker's RSS, and RSS counts a shared copy-on-write page in full
  against every process mapping it -- so the warmed baseline shared across 380
  workers showed as ~15 GB, the opposite of what copy-on-write does, and it did
  not fall when the server restarted because every worker inherits that shared
  baseline at birth. The card now reports PSS (proportional set size) summed
  over the parent and workers, which is the actual physical memory: ~2.9 GB
  where RSS claimed ~15 GB.
- The live request log printed raw millisecond floats
  (`502.26688385009766ms`); durations are rounded to one decimal, at the source
  and in the render.
- The status-code filter offered only codes seen live after the page loaded;
  it now lists every code the server has recorded, from the stats it already
  sends.
- **Reading the worker-memory card wedged the server at scale.** It read
  `/proc/<pid>/smaps_rollup` for every worker to sum PSS, inside the single
  event loop, every couple of seconds while a dashboard was open. That read
  walks all of a process's mappings, so at hundreds of workers it stalled the
  loop long enough that no connection could be accepted -- the front page timed
  out, not just the dashboard. It now samples a bounded set of workers and
  scales the average, at a fixed cost regardless of pool size.

### Added

- `Q_WebServer_Pool::retireAfterResponse($reason)`, for application code that
  can run only once per process -- one that defines constants from the
  request, say. The request is answered normally; the parent then replaces
  the worker and logs the reason. Outside a pool worker it does nothing.
- **A per-request health check that replaces a worker instead of letting it
  grow.** After each request a worker checks that its output stack is back to
  the one empty capture buffer and that its heap is under
  `Q.webserver.workerMemoryCeiling` (MB; default 256, or three quarters of
  `memory_limit` if lower). A worker that fails still answers, and the parent
  replaces it before its next request and logs the reason, so a leak anywhere
  costs a re-fork and a named log line rather than the machine's memory.
- **A parent warm-up, `Q.webserver.warmup`.** A script the pool runs once in the
  parent, after the source-code transform is installed and before it forks --
  typically one rendering a representative page. The arena that render grows is
  inherited copy-on-write, so a warm worker holds ~21 MB private against ~209
  MB without it on an Exponential install. It has its own key because the
  existing `Q.webserver.preload` is required before the transform exists: a
  script run there compiled the whole application untransformed, and every
  worker inherited a real `exit` (answering `502 Worker died` wherever the app
  finishes a request with `exit`) and a `header()` that does nothing under the
  CLI SAPI. The server now warns at startup when `preload` is set with the
  transform on.
- Column headings on the live request log (Time, Sts, Verb, Path, ms, Mem).
- The dashboard's Workers card says what its numbers are. It showed
  "590/590" (idle of total, unlabelled) over "reqs: 5 PHP / 7 static", which
  counts requests served and was read as "only 5 PHP workers". It now shows
  the worker count, then idle and busy workers, then PHP requests and static
  files served, each on its own labelled row.
- The dashboard reads at a glance: the status-code and worker-memory cards
  list one item per line, the header reads "Linux · PHP x · Live · Up 15s",
  and "Documentation · Powered by the Qbix engine" has its own centred line
  in the footer.
- The dashboard's own heading links to the dashboard; the footer's product name
  keeps its link to the repository.
- Swap usage on the System RAM card. A box can read a comfortable RAM
  percentage while it has pushed gigabytes to disk under earlier pressure; the
  card now shows swap when any is in use and tints red then, so the reading is
  not falsely reassuring.
- An `exponential` framework preset (`--preset=exponential`), for the eZ
  Publish 4 legacy line. Alongside the front controller and ini limits it keeps
  the source-code transform on (the kernel calls `header()`/`setcookie()` the
  SAPI-coupled way) and preserves the type registries across requests -- both
  settings a modern framework does not need and would otherwise be found the
  hard way. A preset can now carry a `_webserver` block that merges under
  `Q.webserver`, which is how the preset reaches `keepGlobals`.
- The product name across the served views is a parameter (`Q.webserver.brand`),
  with optional links for it and a maintainer credit, and the shown version is
  the fork's own release from `git describe`, stamped at build time, with the
  upstream number kept as the engine it is built on.


### Added

- The brand and maintainer labels can now carry links. `Q.webserver.brandUrl`
  links the product name (to its repository), and `Q.webserver.maintainer` /
  `maintainerUrl` add a "Maintained by <name>" credit that links where you say.
  All are empty by default, so upstream shows plain text and links nothing it
  was not given. A url key that is not http/https is dropped rather than
  linked, so a malformed setting cannot inject a `javascript:` link.
- The version shown is now the fork's own -- `v0.0.4.26`, the nearest release
  tag on this branch -- not upstream's `1.5.0`, which stays defined as the
  engine this is built on and is named in the footer ("powered by the Qbix
  engine"). The ship version is stamped from `git describe` at build time, so
  reading it costs nothing at runtime. The dashboard footer also carries a
  "Maintained by 7x" line.
- The served views now carry a footer, and the version display carries the
  build: the short commit and the datetime the phar was built, e.g.
  `Exponential Velocity v1.5.0+a34150c (2026-09-23 17:16 UTC)`. `build-phar.php`
  stamps both into the phar and a file on disk beside `qbixserver.php`, because
  the server is often run as a plain vendored file rather than through the phar
  stub — and a vendor directory is frequently its own checkout on an unrelated
  commit, so asking git at runtime reported the wrong thing. The stamp is
  semver build metadata after a `+`, which every version comparator ignores.
- The product name shown across the served `/Q/` views is now a parameter,
  `Q.webserver.brand`, default `Qbix Server`. `Q_WebServer::brand()` is the one
  accessor; the dashboard heading and title, the docs chrome, the panel title
  and the manifest's human-readable fields all ask it rather than hardcoding a
  name. A fork can name itself without editing a dozen views or diverging from
  upstream at every occurrence. The wire identifiers — the `.well-known/qbix`
  path, `qbix.json`, the `qbix` framework key, `isQbixApp`, the provider name —
  are protocol, not brand, and are deliberately left as they are: renaming them
  would break federation and app detection for a cosmetic gain.

### Fixed

- **The dashboard's live WebSocket never connected over HTTPS.** It hardcoded
  `ws://`, and a browser blocks an insecure socket opened from an `https://`
  page as mixed content — so the status sat on a red "connecting" that never
  resolved, and the page only updated on reload. The scheme and host are now
  taken from `location` in the browser, which is authoritative for both, so it
  is `wss://` on a secure page and the port is always right.
- The HTTP/2 route did not answer the server's own URLs. `/Q/dashboard`,
  `/Q/health` and `/Q/metrics` were handled on HTTP/1.1 only, so every browser
  — which negotiates HTTP/2 — got the application's 404 from the dashboard
  while `curl --http1.1` got 200. The delegation now sits *behind* every
  refusal the HTTP/1.1 path makes, because `route()` can fall through to
  serving a static file and in front of the guards it would serve files around
  them.
- HTTP/2 served files that HTTP/1.1 refused, including `/settings/site.ini`
  — 74KB of configuration with database credentials in it — and `/.git/config`.
  The blocked list and the extension allow-list were consulted on one path and
  not the other, so everything they protected was protected only from clients
  old enough to ask in the older protocol.
- **Durations were printed to thirteen decimal places.** The dashboard card
  read `Avg response 258.4ms` above `slowest: 1541.8879985809326ms` — two
  numbers side by side disagreeing about how precisely this server measures
  anything, with the second long enough to break the width of the card holding
  it. The same raw value went out in `/Q/health`, and the console access log
  had it too (`GET /slow.php (125.39982795715ms)`) while the *file* access log
  had always used one decimal. Rounded where the numbers are produced rather
  than where they are shown, so every consumer benefits.
- **The log filled with `ReflectionProperty::setAccessible() is deprecated`.**
  Once per static property, every time a snapshot was taken. The call has had
  no effect since PHP 8.1 — this package's own minimum — and PHP 8.5 deprecates
  it, so the only thing it still did was write the notice.
- **The dashboard showed `\u00B7` and `\u2014` as text.** Thirteen JavaScript
  escapes were written directly into the dashboard's HTML, where nothing
  interprets them — PHP reads only `\u{00B7}`, with braces, and JavaScript
  never saw these. So the status line read `546 ok \u00B7 28 redir` instead of
  `546 ok · 28 redir`; the Workers, System RAM and Worker Memory cards showed
  `\u2014` where a value belongs; and the pause and close buttons were
  labelled `\u23F8` and `\u2715`. Nothing failed, and nothing could have: the
  page rendered perfectly, reading wrongly. It was found by somebody looking at
  it. They are now HTML entities, and the identical escapes inside `<script>`
  — where they *are* interpreted — were left alone.
- **The dashboard could not see most of HTTP/2.** A script is handed to the
  worker pool, which records it when it answers, so PHP requests were counted
  on both protocols and the numbers looked right. Everything the HTTP/2 route
  answered itself — static files, and *every refusal* — was counted nowhere.
  Measured: five requests for `/.git/config` over HTTP/1.1 moved the 4xx
  counter from 2 to 7; five identical requests over HTTP/2 moved it from 7 to
  7. A browser negotiates HTTP/2, so anyone probing the server with a modern
  client produced a dashboard showing that nothing had happened.
- A signed-in visitor's pages were cached and served to everybody else. The
  cache skips a request carrying a session cookie, but the match required the
  configured name followed immediately by `=`. Exponential's cookie is
  `eZSESSID<digest>`, so the skip never fired.
- Two tests left a server running every time they ran — `proc_open` with shell
  redirection reports the shell's pid, so terminating it orphaned the server.
  Thirty-nine had accumulated on one machine.
- The Windows build had no archiver available to extract php-src with, and
  before that failed on a line continuation written for the wrong shell and
  asked spc for a library it cannot build on that platform.
- OpenBSD installed nothing at all; NetBSD was missing a dependency by name.
- The Windows build, properly this time. `windows-latest` had migrated to the
  `windows-2025-vs2026` image, which installs Visual Studio 2026 at
  `...\Microsoft Visual Studio\18\Enterprise` — VS 2026 is version *18*, not a
  `2022` directory. spc finds Visual Studio by testing six hardcoded paths for
  2022 and 2019, so it found none, returned `false`, and the caller read
  `['version']` off it. The build therefore died twenty minutes in with
  `Current VS version  is not supported yet!` — an empty version, and no
  mention of the one thing that was wrong. **Nothing in this repository
  changed; the runner did.** The job is now pinned to `windows-2022`, the
  toolchain spc actually targets, and a two-second precondition step reports
  the real cause by name if an image ever moves again.

### Updated

- The platform documentation now advertises what this actually runs on, in
  three honest tiers — proven, expected, and not today — rather than implying
  uniform support.
- The Amiga answer is now a map for someone who might attempt the port, naming
  the PHP 5 to PHP 8 library gaps that stand in the way, rather than a refusal.
- A release title carries its summary instead of repeating the tag.

### Added

- This changelog, and a release process built on it. A published release is now
  a deliberate batch rather than a side effect of tagging: the workflow
  publishes a release **only** for a tag with a section here, so tags stay
  cheap and releases stay meaningful. Eight releases went out in one day before
  this, three with no title at all. Each release links back to the full
  changelog and to every commit since the release before it.
- `tests/unit-http2-route-order.php`, asserting that every refusal in
  `http2Route()` is present *and* in an order where it can do its job. Each
  assertion was checked against a deliberately broken copy of the source, so
  the test fails when the guards move rather than passing regardless.

---

## v0.0.4.25 — three security fixes, and macOS ships for the first time

2026-09-23

### Fixed

- **A symbolic link inside the document root served, and executed, files
  outside it.** A link named `*.php` turned the ability to create one file into
  the ability to run code from anywhere the server user can read. Containment
  is now checked on the resolved path at all four dispatch points; closing
  three of them was not enough, because with a worker pool configured the
  dispatch reaches `handlePhp()` by a different road.
- **Contradictory request framing was resolved rather than refused**, which is
  request smuggling (RFC 9112 §6.1). Bare LF line endings were also accepted,
  and a request using them never completed at all — it held a connection slot
  until the read timeout, from one short write.
- **Six HTTP/2 frames the RFC says must be refused were accepted instead**,
  including frames larger than the size the server itself advertised.
- A worker answered from its own stat cache when deciding whether a
  revalidation claim had been abandoned.
- The last writes that could go out short without anyone noticing, on the IPC
  pipe and the session file.
- Workers exited after one request, from a write that handed the socket back
  non-blocking.
- `php-cgi` mode answered every request with "Class Q_WebServer not found".
- The server died on FreeBSD after printing its banner.
- riscv64 segfaulted under emulation until PCRE's JIT was turned off.

### Added

- The macOS binary. **It was never broken** — the test that condemned it never
  started the server, and the claim has been withdrawn from the README.
- `docs/security.md`, recording what the server refuses and why, for anyone
  maintaining this or a fork of it.

## v0.0.4.24 — the phar is published as a release asset for the first time

2026-09-23

### Added

- A platform matrix that watches the phar serve a page on systems we ship no
  binary for, covering musl, DragonFly, illumos, RISC-V and ARMv5.

### Fixed

- `--stop` and `--reload` exited 0 without ever sending the signal.
- Every platform job was failing, on two unrelated causes.
- The README offered Windows and macOS downloads that did not exist.
- The BSD install commands were mangled into one line, and the BSD jobs died at
  startup on a missing tokenizer.

## v0.0.4.23 — the control commands work, and the release pipeline produces a release

2026-09-23

### Fixed

- **The server ignored SIGTERM**, so `stop` and `restart` timed out instead of
  working.
- Header values could write headers of their own. Every response now goes
  through one serialiser; the guard had existed in one of seven places that
  wrote headers.
- WebSocket frames and worker packets were written without checking they went
  out whole, and the worker pool counted a short write of a request as success.
- A hostname ending in a newline or a hyphen passed validation before reaching
  certbot, a resolver and the log.
- Every release carried one frozen name, and a broken macOS binary blocked the
  other three platforms.

### Added

- A pre-warm cache that survives a restart, taking startup from 4.7s to 0.6s.

## v0.0.4.20 — the cache-filling request is served what was stored

2026-09-23

### Fixed

- The request that filled the cache was served different bytes from every
  request after it. The caller now gets the response back as it was stored.

## v0.0.4.19 and earlier

See the [release history](https://github.com/se7enxweb/exponential-velocity/releases)
and `git log`. Entries before this file existed were not written up.

**`v0.0.4.21`, `v0.0.4.22` and `v0.0.4.26` are tags with no release.** Their
builds did not produce a usable artifact, and the gaps are left in place rather
than backfilled — a version number that never shipped anything is more honest
as a hole than as a release with nothing behind it.

They are not, however, absent. Packagist read each of those tags and they are
installable versions of this package; there is simply no release page and no
binary. If you have pinned one, move to the next version above it. They are
left alone rather than deleted because withdrawing a published version breaks
anything that already resolved it, and because re-cutting a tag is the one
repair that makes things worse.
