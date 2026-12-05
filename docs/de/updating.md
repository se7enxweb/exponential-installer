# exp-install aktualisieren

exp-install aktualisiert sich nie von selbst und fragt auch nicht danach. Es sagt Ihnen, wenn eine neuere Version
da ist, und Sie aktualisieren mit einem Befehl, wann es Ihnen passt.

## Der Hinweis auf eine neue Version

Höchstens einmal in 24 Stunden fragt exp-install nach einem Befehl das signierte Manifest seines Kanals (stable,
beta oder main) nach dem neuesten Launcher. Ist dieser neuer als der laufende, steht eine Zeile auf stderr, nach der
Ausgabe des Befehls:

```
exp-install 0.0.0.7 is available (this is 0.0.0.6): run exp-install self-update
```

- Das Manifest zählt nur, wenn seine minisign-Signatur mit dem Release-Schlüssel übereinstimmt, genau wie bei
  `self-update`. Ein Manifest, das nicht stimmt, wird wortlos übergangen.
- Die Prüfung hat insgesamt etwa 3 Sekunden. Ohne Netz, hinter einer Firewall oder bei einem Fehler bleibt sie
  still; Ausgabe und Exit-Code des Befehls ändern sich nie.
- Zeit und Ergebnis der letzten Prüfung stehen in `~/.config/exp-install/update-check.json`
  (`$XDG_CONFIG_HOME/exp-install/`, wenn gesetzt; unter Windows
  `%ProgramData%\Exponential\installer\config\exp-install\`, ohne Administratorrechte `%LOCALAPPDATA%\...`).
  Auch ein gescheiterter Versuch zählt: Ein Server, der nicht antwortet, wird einmal am Tag gefragt, nicht bei
  jedem Aufruf.
- Keine Prüfung bei `self-update` (es prüft ohnehin), `self-version` und `-V`, bei `--json` (Ausgabe für
  Programme) und mit `EXP_INSTALL_OFFLINE=1`.

### Abschalten

```
exp-install <befehl> --no-update-check      für einen Aufruf
export EXP_INSTALL_NO_UPDATE_CHECK=1        für alle Aufrufe
```

Auch in CI wird nichts gefragt: Ist `CI` gesetzt (`CI=true`, wie bei GitHub Actions, GitLab CI und den meisten
anderen), entfällt die Prüfung.

## self-update

```
exp-install self-update [--channel=stable|beta|main]
```

Lädt den Launcher, den das signierte Manifest des Kanals nennt, prüft seine sha256 gegen das Manifest und ersetzt
erst dann das laufende phar. Nach einer Aktualisierung zeigt es die wichtigsten Punkte des Changelogs für jede
Version zwischen der alten und der neuen (das Manifest trägt sie) und den Link zu den Release-Notes auf GitHub. Ein
self-update zählt zugleich als Prüfung des Tages; der Hinweis wiederholt also nicht, was gerade geschehen ist.

## installer.sh, install.ps1 und installer.bat

- `installer.sh` und `install.ps1` werden immer frisch vom Server geholt; jeder Lauf prüft das signierte Manifest
  und lädt den genannten Launcher, wenn der vorhandene ein anderer ist. Sie brauchen keinen eigenen Hinweis.
- `installer.bat` ist eine Datei, die Sie behalten (`%TEMP%\exp-installer.bat`). Sie führt nur das install.ps1
  aus, dessen sha256 sie festschreibt. Liefert der Server ein neueres install.ps1, nimmt sie ihre eigene
  versionierte Kopie aus `dl/` und sagt, dass es eine neuere installer.bat gibt, mit der Zeile, die sie holt:

  ```bat
  curl -fsSLo %TEMP%\exp-installer.bat https://install.exponential.earth/installer.bat && %TEMP%\exp-installer.bat
  ```
