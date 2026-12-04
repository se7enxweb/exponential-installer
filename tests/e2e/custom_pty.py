#!/usr/bin/env python3
"""Drives an interactive exp-install run under a real pseudo-TTY, like a person at a terminal (expect style).

    tests/e2e/custom_pty.py [--answers k=v ...] [--stall 60] [--timeout 1500] -- <command...>

Every prompt is answered with its default (Enter), except the answers given: an answer is typed when the screen shows
its key (for example "Site title=My site", "Install into=/srv/site"); "Exponential version=@down:2" picks the third entry of a list. The run fails when nothing progresses for
--stall seconds: progress is new visible text on the screen or a new line in the run's journal (the spinner alone is
not progress). Exit 0 when the command ends with 0 and the screen showed PASS.
"""
import os
import pty
import re
import select
import signal
import sys
import time

ANSI = re.compile(rb"\x1b\[[0-9;?]*[ -/]*[@-~]|\x1b[()][0-9A-Za-z]|\x1b[=>]|\r")


def main() -> int:
    args = sys.argv[1:]
    answers = []
    stall = 60.0
    timeout = 1500.0
    journal_dir = os.environ.get("EXP_E2E_JOURNAL_DIR", "/var/log/exp-install/runs")
    while args and args[0] != "--":
        a = args.pop(0)
        if a == "--answers":
            while args and args[0] not in ("--", "--stall", "--timeout") and "=" in args[0]:
                k, v = args.pop(0).split("=", 1)
                answers.append((k, v))
        elif a == "--stall":
            stall = float(args.pop(0))
        elif a == "--timeout":
            timeout = float(args.pop(0))
    if not args or args[0] != "--":
        print(__doc__)
        return 2
    cmd = args[1:]

    def journal_size() -> int:
        try:
            return sum(os.path.getsize(os.path.join(journal_dir, f)) for f in os.listdir(journal_dir))
        except OSError:
            return 0

    pid, fd = pty.fork()
    if pid == 0:
        os.environ.setdefault("TERM", "xterm-256color")
        os.environ["COLUMNS"], os.environ["LINES"] = "120", "40"
        os.execvp(cmd[0], cmd)
    import fcntl, struct, termios
    fcntl.ioctl(fd, termios.TIOCSWINSZ, struct.pack("HHHH", 40, 120, 0, 0))

    seen = b""          # all visible text so far
    answered = set()
    last_progress = time.time()
    last_text_len = 0
    last_journal = journal_size()
    last_key = 0.0
    blind_at = 0.0
    blind_answers = []
    start = time.time()
    status = None
    log = open(os.environ.get("EXP_E2E_PTY_LOG", "custom-pty.log"), "wb")
    while True:
        r, _, _ = select.select([fd], [], [], 0.5)
        if r:
            try:
                chunk = os.read(fd, 65536)
            except OSError:
                chunk = b""
            if not chunk:
                break
            log.write(chunk)
            log.flush()
            seen += ANSI.sub(b"", chunk)
        now = time.time()
        visible = re.sub(rb"\s+", b" ", seen)
        if len(visible) > last_text_len + 8:
            # new words on the screen; a spinner frame or a clock tick alone changes a few bytes only
            tail = visible[last_text_len:]
            if re.search(rb"[A-Za-z]{3,}", re.sub(rb"\d+(\.\d+)?\s*s\b|\xe2[\xa0-\xa3][\x80-\xbf]", b"", tail)):
                last_progress = now
            last_text_len = len(visible)
        js = journal_size()
        if js != last_journal:
            last_journal, last_progress = js, now
        # answers: type the value once when its key appears (after the last time it was answered)
        for k, v in answers:
            if k not in answered and k.encode() in seen[-4000:]:
                time.sleep(0.5)
                if v.startswith("@down:"):
                    # a choice list: move down N rows, then Enter
                    for _ in range(int(v[6:])):
                        os.write(fd, b"\x1b[B")
                        time.sleep(0.1)
                    os.write(fd, b"\r")
                else:
                    # a text field: clear the default with backspaces as a person would, type, Enter
                    os.write(fd, b"\x7f" * 160)
                    time.sleep(0.2)
                    os.write(fd, v.encode() + b"\r")
                answered.add(k)
                last_key = now
        # anything else that waits for a person: Enter accepts the default
        if blind_at and now - blind_at < 2 and last_progress > blind_at:
            # an Enter pressed while no question was on the screen moved the run on: it waited on an invisible prompt
            blind_answers.append(visible[-200:].decode("utf-8", "replace"))
            blind_at = 0.0
        if now - last_key > 3 and now - last_progress > 3:
            # no new words for 3 s (a clock or spinner may still redraw): whatever it waits for, Enter takes the default
            screen = visible[-1500:]
            if not re.search(rb"(\[ Yes \]|Yes  \[|y / n|\[Y/n\]|\(y/n\)|\xe2\x80\xba|\xe2\x94\x8c|\xe2\x8f\x8e close|enter close)", screen):
                blind_at = now
            os.write(fd, b"\r")
            last_key = now
        elif r == [] and now - last_key > 2.5 and re.search(rb"(\?\s*$|\[Y/n\]|\(y/n\)|Enter|choose|\xe2\x80\xba|>\s*$)", visible[-300:] or b""):
            os.write(fd, b"\r")
            last_key = now
        if now - last_progress > stall:
            print(f"FAIL: no progress for {stall:.0f} s; last screen text:\n" + visible[-800:].decode("utf-8", "replace"))
            os.kill(pid, signal.SIGINT)
            time.sleep(3)
            try:
                os.kill(pid, signal.SIGKILL)
            except ProcessLookupError:
                pass
            return 1
        if now - start > timeout:
            print(f"FAIL: still running after {timeout:.0f} s")
            os.kill(pid, signal.SIGKILL)
            return 1
        done, st = os.waitpid(pid, os.WNOHANG)
        if done:
            status = st
            # drain what is left
            try:
                while True:
                    r, _, _ = select.select([fd], [], [], 0.2)
                    if not r:
                        break
                    chunk = os.read(fd, 65536)
                    if not chunk:
                        break
                    seen += ANSI.sub(b"", chunk)
            except OSError:
                pass
            break
    if status is None:
        _, status = os.waitpid(pid, 0)
    code = os.waitstatus_to_exitcode(status)
    text = seen.decode("utf-8", "replace")
    missing = [k for k, _ in answers if k not in answered]
    if blind_answers:
        print("FAIL: the run waited on a question that was not on the screen; it was answered blind after:\n" + "\n".join(blind_answers))
        return 1
    if code == 0 and "PASS" in text and not missing:
        print(f"PASS: interactive run ended with 0 in {time.time() - start:.0f} s, answers typed: {', '.join(sorted(answered)) or 'none'}")
        return 0
    print(f"FAIL: exit {code}, answers not asked: {missing}; last screen text:\n" + re.sub(r"\s+", " ", text)[-800:])
    return 1


if __name__ == "__main__":
    sys.exit(main())
