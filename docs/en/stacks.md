# Web server stacks

Which web server serves a site, and how to choose another.

    exp-install --set=serve=auto          # the default: the installer chooses (below)
    exp-install --set=serve=qbix          # Exponential Velocity (6.0.15 and later)
    exp-install --set=serve=apache-fpm    # Apache httpd with a PHP-FPM pool of the site
    exp-install --set=serve=nginx-fpm     # nginx with a PHP-FPM pool of the site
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

## Coming next

OpenLiteSpeed (with nginx in front), Caddy with FrankenPHP, Apache behind nginx, IIS on Windows, Velocity behind
Apache or nginx with a domain and TLS, and `exp-install server switch <stack>` with zero downtime and automatic
failover (see the design).
