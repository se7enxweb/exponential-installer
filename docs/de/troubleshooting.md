# Fehlersuche

## Es scheint zu hängen

Der Installer wartet nie stumm. Solange ein Schritt läuft, sehen Sie immer, dass er lebt:

- die Vollbild-Oberfläche zeigt den Schritt, seine Laufzeit und die letzten Ausgabezeilen;
- die einfache Ausgabe (`--plain`, CI, Pipes) schreibt alle 5 Sekunden eine Zeile:
  `[..] install still running, 35s - last: setup wizard: SiteTypes`;
- jede Frage steht auf dem Bildschirm; nichts wartet auf eine Taste, ohne es zu zeigen.

Manche Schritte sind von Natur aus langsam: das Laden der Composer-Pakete und der Import des Site-Pakets im
Setup-Assistenten älterer Exponential-Versionen (auf einem langsamen Rechner einige Minuten).

Ein Schritt, der länger als sein Limit läuft, scheitert mit seinem Namen und dem Pfad des Journals:

    Step install did not finish within 1800 s

Das Limit ist `EXP_INSTALL_STEP_TIMEOUT` Sekunden (Standard 1800). Downloads haben 20 s für den Verbindungsaufbau
und 30 s je Lesevorgang; die Seiten des Setup-Assistenten 10 s für den Verbindungsaufbau und insgesamt 15 Minuten.

## Einen Lauf anhalten

Strg-C hält den Lauf am nächsten sauberen Punkt an (auch in der Vollbild-Oberfläche). Der Lauf endet mit Exit-Code
130, nichts wird von selbst rückgängig gemacht, das Journal bleibt. Führen Sie denselben Befehl erneut aus, um
fortzusetzen: fertige Schritte werden geprüft und übersprungen. `exp-install rollback <lauf>` zeigt, was ein Lauf
rückgängig machen kann.

## Wo nachsehen

- Das Journal des Laufs: `/var/log/exp-install/runs/<lauf>.jsonl` (root) oder
  `~/.local/state/exp-install/runs/<lauf>.jsonl`. Jeder Schritt, jeder Befehl und eine Zusammenfassung seiner Ausgabe.
- Der Bericht: `exp-install report --path=<installation>` (Logs am Ende aufgelistet).
- Der aktuelle Zustand: `exp-install status --path=<installation>`.

## Häufige Fehler

| Fehlerklasse | Bedeutung | Was tun |
|---|---|---|
| composer.failed | Composer konnte nicht auflösen oder laden | die Composer-Zeilen darüber lesen; Netz oder `--mirror` prüfen; ältere Versionen: siehe versions.md |
| exponential.install | die Installation des Kernels oder der Setup-Assistent hielt an | die Meldung nennt den Schritt des Assistenten und sein Problem |
| db.connect | der Datenbankserver nahm die Verbindung nicht an | `--set=db_user=... --set=db_password=...`; für 6.0.0 MySQL/MariaDB oder PostgreSQL |
| serve.failed | der Webserver startete nicht oder antwortete nicht | `exp-install status`, das Web-Log im Bericht |
| step.timeout | ein Schritt lief über sein Limit | das Journal; `EXP_INSTALL_STEP_TIMEOUT` erhöhen |
| user.abort | Strg-C | erneut ausführen, um fortzusetzen |

## Der temporäre Ordner

`installer.sh` legt seine Downloads in einem privaten temporären Ordner ab und entfernt ihn am Ende ohne ein
interaktives `rm` (Rechner, die `rm` umhüllen oder verweigern, sind kein Problem). Bleibt etwas übrig, nennt eine
Zeile den Ordner, der gefahrlos entfernt werden kann.
