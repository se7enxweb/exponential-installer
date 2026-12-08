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
