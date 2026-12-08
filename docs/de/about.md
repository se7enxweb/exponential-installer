# Über und Danksagungen

`exp-install about` und `exp-install credits` (auch **About** und **Credits** im Vollbildmenü) zeigen zwei Seiten
unter dem Box-Zeichen, den gestapelten Kästen des alten Logos als Text:

- **About**: was Exponential ist, woher es kommt (eZ Publish, 1999 zuerst von eZ Systems veröffentlicht, dann
  Exponential), was der Installer tut, Version und Lizenz, die Links (Installation, Dokumentation, Share, GitHub,
  die Awesome-Liste) und die Site-Pakete des Setup-Assistenten mit je einer Zeile, gelesen aus dem Paketindex.
- **Credits**: 7x und die Exponential Foundation, CJW Network, eZ Systems und die ursprünglichen Autoren, die
  Community, die Mitwirkenden an Kernel und Installer aus ihrer Git-Historie (nur Namen) und jede Bibliothek, auf
  der Installer und Kernel aufbauen, mit ihrer Lizenz (aus ihren composer.lock-Dateien).

Im Terminal sind die Seiten ein Pager: Pfeile oder j/k blättern eine Zeile, Leertaste und b eine Seite, g springt
nach oben, q oder Enter schließt die Seite (aus dem Menü: zurück ins Menü). `--plain` gibt sie als Text mit 80 Spalten
aus, `--json` die Abschnitte als Daten. Die Farben folgen dem Terminal: 24 Bit, 16 Farben oder keine (`NO_COLOR`);
das Box-Zeichen behält seine Form auch ohne Farbe.

Die Daten der Credits stehen in `src/Ui/credits.json`, geschrieben von `bin/credits --kernel=<Checkout des Kernels>`
vor einem Release.

## Tasten und das Protokoll eines Laufs

Auf jedem Bildschirm des Vollbild-Installers: Esc (oder Alt+Links) geht eine Ebene zurück; in Menüs, Listen und
Seiten auch Rücktaste und Links (in Texteingaben bearbeiten sie den Text); q schließt eine Seite und fragt im
Hauptmenü vor dem Beenden; Strg+C beendet sauber. Zurück aus einer Frage der benutzerdefinierten Installation zeigt
die Frage davor mit der gegebenen Antwort; zurück aus der ersten Frage führt ins Menü. Die Fußzeile jedes Bildschirms
nennt seine Tasten.

Nach jedem Lauf verlässt der Installer das Vollbild und gibt ein Protokoll als Text in der Shell aus, wo es zum
Markieren und Kopieren stehen bleibt: was wohin installiert wurde, die URLs, der Anmeldename, die Datei mit dem
Passwort (das Passwort selbst erscheint einmal, bei der ersten Installation, und nie im Protokoll), jeder Schritt mit
Ergebnis und Dauer, ein Fehler mit dem Journal und die nächsten Schritte. Das Protokoll liegt in var/log der
Installation und im Verlaufsordner des Installers: `exp-install history` listet die Läufe, `exp-install history
--last` (oder eine Nummer oder Lauf-ID) gibt eines erneut aus, `--json` für Skripte.
