# Troubleshooting

## It seems to hang

The installer never waits silently. While a step runs you always see that it is alive:

- the full screen shows the step, its elapsed time and the latest output lines;
- plain output (`--plain`, CI, pipes) prints a line every 5 seconds:
  `[..] install still running, 35s - last: setup wizard: SiteTypes`;
- every question is on the screen; nothing waits for a key it does not show.

Some steps are slow by nature: downloading Composer packages, and the setup wizard's site package import of older
Exponential versions (it can take a few minutes on a slow machine).

A step that runs longer than its limit fails with its name and the journal path:

    Step install did not finish within 1800 s

The limit is `EXP_INSTALL_STEP_TIMEOUT` seconds (default 1800). Downloads have a 20 s connect limit and a 30 s
limit per read; the setup wizard's pages have a 10 s connect limit and 15 minutes in all.

## Stopping a run

Ctrl-C stops the run at the next clean point (also in the full screen). The run ends with exit 130, nothing is undone
on its own, and the journal is kept. Run the same command again to continue: finished steps are checked and skipped.
`exp-install rollback <run>` lists what a run can undo.

## Where to look

- The journal of the run: `/var/log/exp-install/runs/<run>.jsonl` (root) or
  `~/.local/state/exp-install/runs/<run>.jsonl`. Every step, every command and its output digest.
- The report: `exp-install report --path=<install>` (logs listed at the end).
- The live state: `exp-install status --path=<install>`.

## Common failures

| Error class | Meaning | What to do |
|---|---|---|
| composer.failed | Composer could not resolve or download | read the Composer lines above; check the network or `--mirror`; older versions: see versions.md |
| exponential.install | the kernel's install or the setup wizard stopped | the message names the wizard step and its issue |
| db.connect | the database server did not accept the connection | `--set=db_user=... --set=db_password=...`; for 6.0.0 use MySQL/MariaDB or PostgreSQL |
| serve.failed | the web server did not start or answer | `exp-install status`, the web log in the report |
| step.timeout | a step ran past its limit | the journal; raise `EXP_INSTALL_STEP_TIMEOUT` |
| user.abort | Ctrl-C | run again to continue |

## The temporary folder

`installer.sh` keeps its downloads in one private temporary folder and removes it at the end without an
interactive `rm` (hosts that wrap or refuse `rm` are fine). If something stays, it prints one line naming the folder,
which is safe to remove.
