# Migrating from Apache

If you have an existing Apache + mod_php or Apache + php-fpm setup, Velocity replaces both. Pages behind a front controller (`index.php`) work at once; what else a `.htaccess` file does is written into the server's settings (below).

## Quick start

```bash
# Stop Apache
sudo systemctl stop apache2  # or httpd

# Start Velocity
./qbixserver --root=/var/www/html --port=80
```

## .htaccess compatibility

**No directive of a `.htaccess` file takes effect.** That includes passwords (`AuthType`, `Require`) and every rewrite
rule, those that block an address with `[F]` too: a folder that only a `.htaccess` protects is open until its rule is
in the settings. The `.htaccess` file itself is never sent to a visitor (403). When the server starts, it names each site
whose document root has a `.htaccess` with such rules and whose settings have none (from v0.0.4.101).

What works without any setting is the front controller: an address that is no file goes to `index.php` in the document
root. That is all the `.htaccess` files of WordPress, Laravel, Drupal and Joomla need for their normal pages. Read
the file for lines beyond that, such as redirects and blocked folders, and write those into the settings of the host.

### The three common cases

Each example goes into `Q.webserver.hosts.<host>`, beside `root`, in the file given with `--config=` or in the site's
file under `/etc/vc` ([layout.md](layout.md)). Restart or reload the server afterwards.

#### Front controller

```apache
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule . /index.php [L]
```

Nothing to do for `index.php`. Write the rule out when the host has other `rewrite` rules as well, or another script:

```json
"rewrite": [ { "dir": "", "base": "/", "rules": [
  { "pattern": ".", "target": "/index.php", "flags": { "L": true },
    "conds": [ { "test": "%{REQUEST_FILENAME}", "file": "-f", "negate": true },
               { "test": "%{REQUEST_FILENAME}", "file": "-d", "negate": true } ] }
] } ]
```

#### Redirect

```apache
RewriteRule ^old/(.*)$ /new/$1 [R=301,L]
```

```json
"rewrite": [ { "dir": "", "base": "/", "rules": [
  { "pattern": "^old/(.*)$", "target": "/new/$1", "flags": { "R": 301, "L": true } }
] } ]
```

#### Blocked path

```apache
RewriteRule ^private/ - [F]
```

```json
"access": { "deny": [ { "dir": "private/" } ] }
```

or, as the same rule:

```json
"rewrite": [ { "dir": "", "base": "/", "rules": [
  { "pattern": "^private/", "target": "-", "flags": { "F": true } }
] } ]
```

Several rules go into one `rules` list, in the order of the file. All forms are in
[multiuser.md](multiuser.md#access-control-and-url-rules-per-host-what-a-sites-htaccess-does); a tool that serves Apache
sites can write them from the sites' files.

### Every directive and its setting

| Apache | Velocity (`Q.webserver.hosts.<host>`) |
|---|---|
| `Require all denied`, `<Files>`, `<FilesMatch>` | `access.deny` |
| `AuthType Basic` + `AuthUserFile` | `access.auth`, with the same `.htpasswd` file ([password-protection.md](password-protection.md)) |
| `DirectoryIndex` | `index` |
| `ErrorDocument` | `errorDocuments` |
| `RewriteRule`, `RewriteCond`, `RewriteBase` in a `.htaccess` | `rewrite` |
| `RewriteRule` in the virtual host | `serverRewrite` |
| `RewriteMap` (`txt:`, `int:`) | `maps`, looked up as `${name:key\|default}` |
| `RewriteRule ... [E=NAME:value]`, `%{ENV:NAME}` | `flags.E`, for the rules after it (not handed to PHP) |
| `Options FollowSymLinks` / `SymLinksIfOwnerMatch` | `followSymlinks` |
| `Options -Indexes` | the default for a host listed there: a root without an index answers 403 |

`Header always set` in the server context becomes `Q.webserver.headers` (added to
every response the server builds, and to scripts' responses too with
`Q.webserver.headersOnScripts: true`); HSTS is `Q.webserver.hsts`. There is no
per-directory `Header` equivalent.

## Configuration mapping

### VirtualHost → domains config

```apache
<VirtualHost *:80>
    ServerName app.example.com
    DocumentRoot /var/www/app/public
</VirtualHost>
```

Becomes:

```json
{
  "Q": {
    "webserver": {
      "domains": {
        "app.example.com": { "root": "/var/www/app/public" }
      }
    }
  }
}
```

### mod_rewrite → front controller built in, other rules in the settings

The server tries the file first and then `index.php`, without any rule. Other rules go into `rewrite` ([above](#the-three-common-cases)).

### mod_ssl → https config

```json
{ "Q": { "web": { "https": { "mode": "files",
  "cert": "/etc/ssl/example.com/fullchain.pem", "key": "/etc/ssl/example.com/privkey.pem" } } } }
```

Or `"mode": "letsencrypt"` with `"acme": { "email": ..., "domains": [...] }` to have
the server get and renew the certificate. Every mode is in [https.md](https.md).

### ProxyPass → upstreams by host

```json
{ "Q": { "webserver": { "upstreams": { "api.example.com": "127.0.0.1:3000" } } } }
```

A whole host is handed to another server; proxying one path of a site is not
supported. See [multiuser.md](multiuser.md).

### What you keep

- Clean addresses through `index.php`, without a rule
- Your `.htpasswd` files ([password-protection.md](password-protection.md))
- `$_SERVER` superglobals populated identically
- `php.ini` settings: the server runs on the PHP that starts it, so give PHP the ini file as usual (`php -c /path/php.ini sbin/qbixserver.php ...`, or `PHPRC`)
- File upload handling works the same way

### Running beside Apache, or without root

Velocity can take Apache's ports without running as root, and hand a host it
cannot serve back to the server that served it before: see
[running-without-root.md](running-without-root.md) and
[host-fallback.md](host-fallback.md).

### What you gain

- Workers forked from a preloaded parent, sharing its memory copy-on-write
- Single binary deployment — no Apache modules to install
- Built-in cert provisioning and auto-renewal
- Control panel with framework-aware package management
