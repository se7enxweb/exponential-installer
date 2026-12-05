# Web server stacks

Which web server serves a site, and how to choose another.

    exp-install --set=serve=auto          # the default: the installer chooses (below)
    exp-install --set=serve=qbix          # Exponential Velocity (6.0.15 and later)
    exp-install --set=serve=apache-fpm    # Apache httpd with a PHP-FPM pool of the site
    exp-install --set=serve=nginx-fpm     # nginx with a PHP-FPM pool of the site
    exp-install --set=serve=openlitespeed # OpenLiteSpeed with a PHP-FPM pool of the site
    exp-install --set=serve=caddy-frankenphp   # Caddy with FrankenPHP: one binary, PHP built in, no PHP-FPM
    exp-install --set=serve=iis           # IIS with PHP over FastCGI (Windows, docs/en/windows.md)
    exp-install --set=serve=php           # PHP's own server: development only

## How the installer chooses

1. **An existing web server is respected.** When Apache or nginx already answers on port 80 or 443, it stays the
   front. With Exponential 6.0.15 and later, Velocity runs behind it; for older versions that server serves the site
   through PHP-FPM.
2. **Otherwise, in this order:** Exponential Velocity, then Apache with PHP-FPM, then nginx with PHP-FPM, then PHP's
   own server.
3. **PHP's own server is for development.** It is chosen on its own only for an unprivileged user or a machine without
   systemd (a container, a laptop). On a production host (root, systemd) it runs only when asked for, and then with a
   loud warning, because it serves one request at a time and does not restart.

The run says what it chose and why (`web stack: ...`), and the results report lists the stack with its native
commands.

## Apache and nginx with PHP-FPM

What the installer sets up, and what an uninstall takes out again:

| Part | Where | Notes |
|---|---|---|
| The web server | the distribution's package (apache2 / httpd / nginx) | only when missing; the packages that arrive are recorded and removed again by an uninstall. A new web server is not installed when another program holds port 80 or 443. |
| PHP-FPM | the distribution's `phpX.Y-fpm` for the system PHP, or the PHP-FPM build of the installer's static PHP (sha256 from the signed manifest) | one pool per site, run as the owner of the install folder, on its own socket `/run/exp<id>-fpm.sock` |
| The pool's master | a systemd unit `exp<id>-fpm.service` (without systemd: a plain process) | `systemctl status exp<id>-fpm` |
| The virtual host | Debian/Ubuntu `/etc/apache2/sites-available/exp<id>.conf` (enabled), RHEL family `/etc/httpd/conf.d/exp<id>.conf`, nginx `/etc/nginx/conf.d/exp<id>.conf`, Alpine `/etc/apache2/conf.d/` and `/etc/nginx/http.d/` | tested (`apache2ctl configtest`, `httpd -t`, `nginx -t`) before the server reloads; taken out again when the test fails |

The rules are the kernel's own:

- **Apache** gets the install's `.htaccess_root` inside the virtual host's `<Directory>`, with `AllowOverride None`.
  Rules in a `<Directory>` section work exactly as in `.htaccess`, so every Exponential version gets its own rules,
  without the cost of reading `.htaccess` on every request.
- **nginx** gets the kernel's rule-for-rule translation of `.htaccess_root`; front controllers an older version does
  not have (`index_image.php`, `index_rest.php`) are left out.

An uninstall never stops a web server that other sites may use: it removes the site's virtual host and reloads the
server. Only when the installer installed the web server itself does it remove the packages again.

## Caddy with FrankenPHP

`--set=serve=caddy-frankenphp` serves the site with FrankenPHP, Caddy with PHP built in, for every Exponential
version (6.0.0 on, also those before Velocity). It is chosen only when asked for.

| What | Where |
|---|---|
| The binary | FrankenPHP's static Linux build, pinned by sha256 in the signed manifest (`frankenphp`, currently 1.13.6), in `/usr/local/lib/exp-install/frankenphp/<version>/` as root, else `~/.exp-install/frankenphp/<version>/` |
| The configuration | `var/exp-install/Caddyfile`: the kernel's own FrankenPHP rules (`doc/eng-us/examples/web-servers/frankenphp.Caddyfile.example`), never `php_server` (it would serve settings and the SQLite database); validated with `frankenphp validate` before it is used |
| Caddy's state | `var/exp-install/caddy` (XDG data and config), its admin endpoint the unix socket `var/exp-install/caddy-admin.sock`, so sites never meet on localhost:2019 |
| The service | the systemd unit `exp<id>-caddy.service`, as the folder's owner, allowed to bind a low port; a plain process where there is no systemd |
| Logs | `var/log/caddy.log`, `var/log/caddy-access.log` (JSON) |

Uninstall stops it and removes the unit, the binary and the configuration.

## OpenLiteSpeed with PHP-FPM

`--set=serve=openlitespeed` serves the site with OpenLiteSpeed, for every Exponential version, on Debian and Ubuntu.
It is chosen only when asked for. On the RHEL family LiteSpeed's packages need the Remi and EPEL repositories as well
(libgd.so.103), which the installer does not add: an OpenLiteSpeed installed there by hand is used as it is. PHP runs in the site's own PHP-FPM pool, as with Apache and nginx (an OpenLiteSpeed FastCGI app on the
pool's socket instead of LSAPI), so every stack runs the same PHP and a switch between them shares the pool.

| What | Where |
|---|---|
| The packages | `openlitespeed` from LiteSpeed's own repository (`rpms.litespeedtech.com`), added with its signing key checked against a sha256 pinned in the installer: `/etc/apt/keyrings/exp-install-litespeed.gpg` with `/etc/apt/sources.list.d/exp-install-litespeed.list` (signed-by). Its dependencies (LiteSpeed's `lsphp83` packages) arrive with it; all of it is journaled and removed by uninstall. |
| The server configuration | one line at the end of `/usr/local/lsws/conf/httpd_config.conf`: `include /usr/local/lsws/conf/exp-install`. Uninstall takes it out again when no other site of the installer is left there. |
| The site | `/usr/local/lsws/conf/exp-install/exp<id>.conf` (the virtual host and one listener per port) and `/usr/local/lsws/conf/vhosts/exp<id>/vhconf.conf`: the kernel's translation of `.htaccess_root` (`doc/eng-us/examples/web-servers/openlitespeed-vhost.conf`), front controllers an older version does not have left out |
| PHP-FPM | the site's pool on `/run/exp<id>-fpm.sock`, its socket in OpenLiteSpeed's group (`nobody`/`nogroup`) |
| Checks and reloads | `openlitespeed -t` before every reload; `systemctl reload lshttpd` (`lswsctrl restart`, a graceful restart) |
| Logs | `var/log/ols-error.log`, `var/log/ols-access.log` |

OpenLiteSpeed's own defaults stay as the package ships them: its example site on port 8088 and WebAdmin on 7080.
The package adds a user `lsadm`, which stays after uninstall. Port 8088 is also Velocity's default; a host that runs both gives one of them another port. Saving the server
configuration in WebAdmin may rewrite `httpd_config.conf`: check that the include line is still there afterwards.

## The server-stack plugin API

A stack is a step action (see the plugin section of the README) with the name `stack.serve` or a vendor-prefixed name
of its own, and it follows the same contract as the built-in stacks:

| Duty | How |
|---|---|
| check() | done when its configuration is in place and the site answers |
| apply() | installs what is missing and journals what arrived (`created` events: `packages`, `files`, `paths`), writes and tests its configuration, starts or reloads, waits until the site answers |
| services | exports `services`: a list of `{name, what, kind, shared, commands: {start, stop, restart, reload, status}, logs}`; the report shows them, `exp-install start|stop|...` runs them, uninstall stops what is not `shared` |
| never | writes a file it does not journal, stops a shared server, or leaves a refused configuration in place |

The journal events are what make an uninstall exact: whatever a stack journals as created is removed again, in
reverse order, and nothing else.

## Switching the web server

    exp-install server switch nginx-fpm --set=path=/srv/exponential
    exp-install server switch caddy-frankenphp --set=path=/srv/exponential
    exp-install server switch velocity --set=path=/srv/exponential                          # qbix, Exponential 6.0.15+
    exp-install server switch apache-fpm --set=path=/srv/exponential --set=allow_gap=1   # without nftables

`server switch` moves an install to another stack without a refused request, in any direction between Apache +
PHP-FPM (`apache-fpm`), nginx + PHP-FPM (`nginx-fpm`), OpenLiteSpeed + PHP-FPM (`openlitespeed`), Caddy + FrankenPHP (`caddy-frankenphp`) and Exponential
Velocity (`velocity` or `qbix`); PHP's own server and Velocity's other engines can be switched away from. The short
names `apache`, `nginx`, `ols` and `caddy` work as well. One exception: a switch *to* `openlitespeed` can let about one
request in a few hundred time out while OpenLiteSpeed takes the front port. It reads the install's report (which stack serves it, on which
port), then:

1. **Side port.** The new stack starts on a free port beside the front port (front + 10000): its packages when
   missing, the site's PHP-FPM pool (between Apache and nginx the running pool is shared; its socket belongs to the
   new server's user and stays in the old one's group until the switch is over), its virtual host. It is verified
   there: the front page, the admin login page and `design/standard/stylesheets/core.css` sent by the web server
   itself, each with 200. Caddy starts with its pinned FrankenPHP binary and a Caddyfile on the side port; Velocity
   starts with the side port in `settings/override/velocity.ini.append.php` (the installer's own block, replaced and
   never stacked). Nothing of the old stack has been touched yet; a failure here only takes the new stack out again.
2. **Handover.** An nftables table of its own (`inet exp_switch_<id>`) sends new connections for the front port to
   the side port, for this host's own addresses only (`fib daddr type local`, never outgoing connections to other
   hosts). The old stack lets go of the site: an Apache or nginx loses the site's vhost and reloads gracefully (it is
   never stopped while it may serve other sites; one the installer brought only for this site is stopped and disabled
   when it still holds the port); Caddy stops and its unit is disabled; Velocity or PHP's own server stops. Apache,
   nginx and Caddy then take the front port as well (both ports for a moment, a graceful reload), the redirect table
   goes, then the side port goes (OpenLiteSpeed's side listener goes at its next graceful restart: a restart only for
   that reset a request under load). Open connections finish where they are.
   Velocity listens on one port, so it moves by a restart: a bridge, Velocity's php engine (PHP's own server with the
   kernel's router) on a further side port, takes the redirect while Velocity stops on the side port and starts on the front port; Velocity is
   asked on the front port past the redirect, then the redirect goes and the bridge stops. After a switch from
   Apache or nginx to Caddy or Velocity the site's PHP-FPM pool, which nothing uses any more, is stopped and
   disabled (its unit stays until uninstall).
3. **Rollback.** A failure after the handover started puts the old stack back: its vhost and reload, Caddy started
   again, or its start command from the report, and only then does the redirect go; the new stack and a bridge stop.

When the new server's distribution configuration listens on 80 or 443 and the old server holds that port (nginx's
default site on Debian, `Listen 80` of Apache), that listener is taken out so the new server can start beside the old
one, journaled with a backup (or the link's target) and put back by uninstall.

Without nftables, or not as root, the switch refuses, unless `--set=allow_gap=1`: then the old stack stops and the new
one takes the port right after, and the gap is measured and shown. The report is updated, not replaced (the web
services, the engine, and a `history` entry for the run); uninstall removes both stacks' journaled parts.

CI proves it on every change: Debian 12 Apache to nginx, Apache to Velocity, Velocity to Caddy and PHP's own server
(Exponential 6.0.14) to Apache; Rocky Linux 9 nginx to Apache, nginx to Velocity and Caddy (Exponential 6.0.14) to
nginx. Each runs under a probe that asks for the front page every 50 ms during the switch, with no failed request
allowed, checks the static file and the report afterwards; also Ubuntu 24.04 OpenLiteSpeed (Exponential 6.0.14) to
Apache. A switch *to* OpenLiteSpeed works, but its graceful restart (about 3 s) can let one request in a few hundred
time out under the 50 ms probe, so it is not yet in the zero-failure CI set, then is uninstalled back to the state before.

## Automatic failover

    exp-install server failover enable nginx-fpm --path=/srv/exponential
    exp-install server failover status --path=/srv/exponential
    exp-install server failover disable --path=/srv/exponential

A second stack serves the site on a side port (front + 20000) as the fallback, the same way a switch starts its new
stack. A health watcher, a systemd timer every 10 s (`exp<id>-failover.timer`, running
`exp-install server failover check`), asks the primary on the front port and the fallback on its port:

| When | Then |
|---|---|
| the primary fails 3 checks in a row and the fallback answers | the front port is redirected to the fallback (the nftables table of the switch) |
| the primary answers 5 checks in a row while the fallback serves | the redirect goes, the primary has the front port again |
| a check fails in between | the count starts again (hysteresis: a flapping primary does not flip the site) |
| the redirect disappeared while the primary is down (a reboot, a firewall reload) | it is put back |

The watcher asks the primary past the redirect: its probe leaves from a source port in 61000-61099, which the table
lets through, so a primary that is back is seen while the fallback still serves. Every flip is written to
`/var/log/exp-install/failover/<id>.jsonl`; `status` shows both stacks, which one serves, and the last flips. Without
systemd (a container) the watcher is not scheduled: run `exp-install server failover check` from your own scheduler.
Uninstall removes the watcher, the fallback's vhost and the redirect table.

CI proves it on Debian 12 and Rocky Linux 9: Apache is stopped, three checks move the front port to nginx, Apache
starts again, five checks move it back, then uninstall leaves the host as before.

## Coming next

nginx in front of OpenLiteSpeed, Apache behind nginx, Velocity behind
Apache or nginx with a domain and TLS, switching with TLS, Caddy and Velocity as failover stacks (see the design).
