# Password protection: HTTP Basic auth and .htpasswd

**Yes: Velocity protects whole sites and single folders with a user name and a password (HTTP Basic auth) by itself.
It reads Apache's `.htpasswd` files as they are. No Apache and no nginx in front is needed.**

You name the folder and the password file in the server's settings, under `Q.webserver.hosts.<host>.access.auth`.
Velocity does not read `AuthType`, `AuthUserFile` or `Require` from a `.htaccess` file: a folder that is protected
only there is **open** until you add it to the settings. Available from v0.0.4.64.

## Apache and Velocity side by side

| Apache | Velocity, in `Q.webserver.hosts.<host>` | From |
|---|---|---|
| `AuthType Basic` | `access.auth` | v0.0.4.64 |
| `AuthName "Staff"` | `"realm": "Staff"` | v0.0.4.64 |
| `AuthUserFile /path/.htpasswd` | `"userFile": "/path/.htpasswd"` | v0.0.4.64 |
| `Require valid-user` | always: every user in the file may enter | v0.0.4.64 |
| A folder open inside a protected one (`Require all granted`) | `"off": true` | v0.0.4.64 |
| `Require all denied` | `access.deny` | v0.0.4.64 |
| `<Files>`, `<FilesMatch>` with `Require all denied` | `access.deny` with `files` or `filesMatch` | v0.0.4.64 |
| `Require user anna` | not yet; give the folder a file with only that user | |
| `AuthGroupFile`, `Require group` | not yet | |
| `Require ip`, `<RequireAny>` (a password or an address) | not yet | |
| `AuthType Digest` | not yet | |
| A limit for wrong passwords | not yet; see [Common mistakes](#common-mistakes) | |
| `htpasswd` (the command) | none of its own; use `htpasswd`, `openssl` or PHP | |

## Examples

The settings are a JSON file given with `--config=`, or a site's file under `/etc/vc` ([layout.md](layout.md)).
Restart or reload the server after a change to the settings. A change to a password file needs neither.

### A whole site

```json
{
  "Q": { "webserver": { "hosts": {
    "www.example.com": {
      "root": "/var/www/example/web",
      "access": {
        "auth": [
          { "dir": "", "realm": "Staff", "userFile": "/var/www/example/.htpasswd" }
        ]
      }
    }
  } } }
}
```

`"dir": ""` is the document root and everything below it. Keep the password file outside the document root.

### One folder

```json
"access": { "auth": [
  { "dir": "admin", "realm": "Staff", "userFile": "/var/www/example/.htpasswd" }
] }
```

This covers `/admin`, `/admin/` and everything below, static files and PHP alike.

### An open folder inside a protected site

```json
"access": { "auth": [
  { "dir": "", "realm": "Staff", "userFile": "/var/www/example/.htpasswd" },
  { "dir": "public", "off": true }
] }
```

The deepest entry that covers the path decides.

### Several folders, each with its own file

```json
"access": { "auth": [
  { "dir": "admin", "realm": "Administration", "userFile": "/var/www/example/admin.htpasswd" },
  { "dir": "clients", "realm": "Clients", "userFile": "/var/www/example/clients.htpasswd" }
] }
```

### Behind a load balancer or a proxy

Nothing changes in the settings. The proxy has to pass on two headers: `Host`, because the rules belong to a host, and
`Authorization`, which nginx, HAProxy and Apache pass on by default. In nginx write
`proxy_set_header Host $host;`, because `proxy_pass` alone sends another host name.

Let the load balancer check `/Q/health`. It answers without a password unless the host it asks for has one for
everything; ask by address in that case.

### Making the password file

```sh
htpasswd -cB /var/www/example/.htpasswd anna         # Apache's command; -c makes a new file, leave it out to add a user
printf 'anna:%s\n' "$(openssl passwd -apr1)" >> /var/www/example/.htpasswd
php -r 'echo "anna:", password_hash(trim(fgets(STDIN)), PASSWORD_BCRYPT), "\n";' >> /var/www/example/.htpasswd
```

The server's user has to be able to read the file.

### Checking it

```console
$ curl -s -o /dev/null -w '%{http_code}\n' https://www.example.com/admin/
401
$ curl -s -o /dev/null -w '%{http_code}\n' -u anna https://www.example.com/admin/
Enter host password for user 'anna':
200
```

### Moving from .htaccess

This `.htaccess` in the folder `admin`

```apache
AuthType Basic
AuthName "Staff"
AuthUserFile /var/www/example/.htpasswd
Require valid-user
```

becomes the entry of "One folder" above. The `.htpasswd` file stays as it is. Check with `curl` that the folder
answers 401 before you send visitors to Velocity.

## Passwords that are accepted

| In the file | Made by | Accepted |
|---|---|---|
| `$2y$`, `$2a$`, `$2b$` (bcrypt) | `htpasswd -B`, PHP `PASSWORD_BCRYPT` | yes |
| `$apr1$` (Apache MD5) | `htpasswd`, `openssl passwd -apr1` | yes |
| `{SHA}` | `htpasswd -s` | yes; weak, for old files |
| `$5$`, `$6$` (SHA-256, SHA-512 crypt) | `htpasswd -2`, `htpasswd -5`, `openssl passwd -6` | yes |
| `$1$`, 13 characters (old `crypt`) | older systems | yes, where the system's `crypt()` knows it; weak |
| plain text | `htpasswd -p` | no, 401 |
| `$argon2id$`, `$y$` | PHP `PASSWORD_ARGON2ID`, yescrypt | no, 401 |

A bcrypt check is slow on purpose, and it runs for every request to a protected address. With cost 12 it took about
0.2 seconds on our test machine. Use cost 10 or lower, or `$apr1$`, for pages with many images.

## What happens, in order

1. Redirects and rewrites of the virtual host (`serverRewrite`).
2. `access.deny`: 403, also for someone with the right password.
3. `access.auth`: 401 without a valid user and password.
4. The folder's rewrite rules (`rewrite`) and the index file. A rewrite into a protected folder asks for the password.
5. The cache, the file or the script.

- **Cached pages** are given only after the password check. An answer to a request with a password is not stored in the
  page cache.
- **Static files, `HEAD`, `POST`, ranges and WebSocket upgrades** are checked in the same way; so are requests over HTTP/2.
- **The same file under another name.** In releases after v0.0.4.100 a host name without settings of its own follows
  the rules of the site whose document root holds the file.
- **A password file that is missing or cannot be read** never opens the folder. A request without a password gets 401,
  one with a password gets 500, and the error log says `access: cannot read user file`.
- **A changed password file** counts from the next request, in releases after v0.0.4.100; before, after up to about
  20 seconds.
- **Hosts passed to another server** with `Q.webserver.upstreams` are passed on before these rules. The other server
  checks the password.

## What PHP sees

`$_SERVER['PHP_AUTH_USER']`, `$_SERVER['PHP_AUTH_PW']` and `$_SERVER['HTTP_AUTHORIZATION']`. `REMOTE_USER` and
`AUTH_TYPE` are not set.

## Use HTTPS

The browser sends the password with every request, readable by anyone on the way unless the connection is encrypted.
See [https.md](https.md).

## Common mistakes

- **The rules stand in `.htaccess` only.** They are not read from there. Add them to the settings.
- **The password file lies in the document root.** `.htaccess` and `.htpasswd` are refused with 403, a file with another
  name may not be. Keep it outside.
- **The host name in the settings is not the one visitors use.** List each name, or make one an alias
  ([multiuser.md](multiuser.md)).
- **The folder is written with the server's path.** `dir` is relative to the document root: `admin`, not
  `/var/www/example/web/admin`.
- **Wrong passwords are not limited.** Use long passwords, and count failures in front of the server (for example
  fail2ban on the access log, status 401).

## Questions and answers

**Does Velocity support `.htpasswd`?** Yes, from v0.0.4.64. It reads Apache's files unchanged.

**Do I need Apache or nginx for a password?** No.

**Is my `.htaccess` password protection taken over by itself?** No. Copy it to the settings as shown above.

**Can I protect just one folder, or only leave one open?** Both.

**Can only certain users of one file enter a folder?** Not yet. Give the folder its own file.

**Can people from the office enter without a password?** Not yet.

**How do I add or remove a user?** Change the file, by hand or with `htpasswd`. No restart.

**How do I sign out?** Basic auth has no sign-out. Close the browser.

**Is this the password of the control panel?** No. The panel has its own ([passwords.md](passwords.md)).
