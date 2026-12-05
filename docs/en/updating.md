# Updating exp-install

exp-install never updates itself on its own and never asks. It tells you when a newer version is out, and you
update with one command when it suits you.

## The update notice

At most once every 24 hours, after a command has finished, exp-install asks the signed manifest of its channel
(stable, beta or main) for the newest launcher. When that is newer than the one running, one line goes to stderr,
after the command's own output:

```
exp-install 0.0.0.7 is available (this is 0.0.0.6): run exp-install self-update
```

- The manifest is used only when its minisign signature verifies against the release key, exactly as
  `self-update` checks it. A manifest that does not verify is ignored without a word.
- The check has about 3 seconds in all. Offline, behind a firewall, or on any error it stays silent, and the
  command's output and exit code are never changed.
- The time and result of the last check are kept in `~/.config/exp-install/update-check.json`
  (`$XDG_CONFIG_HOME/exp-install/` when set; on Windows
  `%ProgramData%\Exponential\installer\config\exp-install\`, or `%LOCALAPPDATA%\...` without elevation). The
  attempt counts even when it failed, so a server that is down is asked once a day, not on every run.
- No check is made for `self-update` (it checks anyway), `self-version` and `-V`, for `--json` (machine output),
  and with `EXP_INSTALL_OFFLINE=1`.

### Turning it off

```
exp-install <command> --no-update-check     for one run
export EXP_INSTALL_NO_UPDATE_CHECK=1        for every run
```

CI runs make no check either: when `CI` is set (`CI=true`, as GitHub Actions, GitLab CI and most others set it),
nothing is asked.

## self-update

```
exp-install self-update [--channel=stable|beta|main]
```

It downloads the launcher named in the channel's signed manifest, checks its sha256 against the manifest, and only
then replaces the running phar. After an update it lists the highlights of the changelog for every version between
the old and the new one (the manifest carries them), and the link to the release notes on GitHub. A self-update
also counts as the day's check, so the notice does not repeat what it just did.

## installer.sh, install.ps1 and installer.bat

- `installer.sh` and `install.ps1` are always fetched fresh from the server, and each run checks the signed
  manifest and downloads the launcher it names when the one in place differs. They need no notice of their own.
- `installer.bat` is a file you keep (`%TEMP%\exp-installer.bat`). It runs only the install.ps1 whose sha256 it
  pins. When the server's install.ps1 is a newer one, it runs its own versioned copy from `dl/` and says that a
  newer installer.bat is out, with the line that fetches it:

  ```bat
  curl -fsSLo %TEMP%\exp-installer.bat https://install.exponential.earth/installer.bat && %TEMP%\exp-installer.bat
  ```
