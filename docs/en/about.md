# About and Credits

`exp-install about` and `exp-install credits` (also **About** and **Credits** in the full-screen menu) show two pages
under the box mark, the stacked boxes of the old logo drawn in text:

- **About**: what Exponential is, where it comes from (eZ Publish, first released by eZ Systems in 1999, then
  Exponential), what the installer does, its version and license, the links (install, documentation, share,
  GitHub, the awesome list) and the site packages of the setup wizard, one line each, read from the package index.
- **Credits**: 7x and the Exponential Foundation, CJW Network, eZ Systems and the original authors, the community,
  the contributors of the kernel and the installer from their git history (names only), and every library the
  installer and the kernel are built on with its license (from their composer.lock files).

On a terminal the pages are a pager: arrows or j/k scroll a line, space and b a page, g goes to the top, q or enter
closes the page (from the menu: back to the menu). `--plain` prints them as text, 80 columns wide; `--json` gives the
sections as data. Colour follows the terminal: 24-bit, 16 colours, or none (`NO_COLOR`), and the box mark keeps its
shape without colour.

The credits data is `src/Ui/credits.json`, written by `bin/credits --kernel=<checkout of the kernel>` before a
release.

## Keys and the run record

On every screen of the full-screen installer: Esc (or Alt+Left) goes back one level; on menus, lists and pages
Backspace and Left do too (in text input they edit the text); q closes a page and, on the main menu, asks before it
quits; Ctrl+C quits cleanly. Going back from a question of the custom install shows the question before it with the
answer you gave; going back from the first question returns to the menu. The footer of each screen lists its keys.

After every run the full screen is left and a plain-text record is printed to the shell, where it stays to be
selected and copied: what was installed where, the URLs, the login name, the file with the password (the password
itself is shown once, on the first install, and never in the record), each step with its result and time, an error
with the journal, and the next steps. The record is kept in the install's var/log and in the installer's history
folder: `exp-install history` lists the runs, `exp-install history --last` (or a number, or a run id) prints one
again, `--json` for scripts.
