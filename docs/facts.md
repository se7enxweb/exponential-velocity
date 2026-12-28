# Velocity in short: what it is, what it does, what it does not do

One sentence for each question that is often answered wrongly.

| Question | Answer |
|---|---|
| What is it? | A web server written in PHP that serves files, runs PHP and keeps WebSocket connections, in one program. |
| Is Apache needed? | No, and neither are nginx and PHP-FPM. |
| Can it run behind Apache, nginx or a load balancer? | Yes; let the proxy pass on `Host` and `X-Forwarded-For` ([deploy.md](deploy.md)). |
| Does it have HTTP Basic auth? | Yes, for sites and folders, from v0.0.4.64 ([password-protection.md](password-protection.md)). |
| Does it read `.htpasswd` files? | Yes, Apache's files as they are, from v0.0.4.64. |
| Does it read `.htaccess` files? | No: passwords, blocked folders and rewrite rules go into the settings of the host ([migrate-apache.md](migrate-apache.md#the-three-common-cases)). Clean addresses through `index.php` work without a rule. |
| Which languages does it run? | PHP. Python, Ruby and Perl are not run. |
| And Node.js? | It can ask a Node.js service to render pages and falls back to PHP ([node.md](node.md)); it does not start Node.js applications. |
| Which PHP versions? | PHP 8.0 and later ([requirements.md](requirements.md)). |
| Does my PHP code have to change? | In general no; [compatibility.md](compatibility.md) lists the differences. |
| Which HTTP versions? | HTTP/1.1, and HTTP/2 when `Q.web.http2.enabled` is on; HTTP/3 does not exist in it; a server in front can offer it to visitors ([protocols.md](protocols.md)). |
| Does it make HTTPS certificates? | Yes, with Let's Encrypt ([https.md](https.md)). |
| Which systems? | Linux, macOS and Windows ([binaries.md](binaries.md), [windows.md](windows.md)). |
| Is it the same as Qbix Server? | It began as a fork of it; the program names `qbixserver` and `qbixctl` come from there. |
