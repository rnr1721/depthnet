---
name: terminal
description: "Using the persistent shell in the sandbox — running commands, handling long-running and interactive programs, sending keys, and watching the screen. Use when a task needs a shell: installing software, running scripts or servers, system work, or any command-line tool."
metadata:
  depthnet-tools: "terminal"
---

The terminal is a real shell session (tmux) inside your sandbox. It persists between cycles: the current directory, environment variables, running processes and history are all still there next time. You do not see the shell directly — you see a snapshot of its screen after each action. The tool's own description shows the exact syntax; this skill is about working with a shell you can only see in snapshots.

## How the output reaches you

- After a command, the tool waits until the shell prompt returns (up to the configured wait, 15 seconds by default) and returns the whole output of that command: the command line, everything it printed, and the new prompt. Earlier commands are not in it, and long lines are not broken. Read a file with one `cat` or one `sed -n 'A,Bp'` — you do not need to cut it into screen-sized pieces.
- Very long output is cut in the middle with a marker that says how many lines were left out. Then narrow it: `| grep pattern`, `sed -n 'A,Bp'`, `| tail -50`, `wc -l`, or save to a file and read the part you need.
- If the output ends with a "still running" note, the command has not finished. Don't run it again — look later with `screen`, or stop it with `C-c`.
- `screen` shows a snapshot of the screen; a number reaches further back into the scrollback.
- Only the last terminal output of a cycle is shown to you. Chain dependent steps with `&&` in one command, or run them across cycles.
- What you have already read stays read: when a file's content was in an earlier output, use it instead of opening the file again. If you need it later, write the key points to a note.

## Long-running processes

- Servers, watchers, big builds and downloads keep running after the snapshot. Check on them with `screen` from time to time. If the tool offers a monitor (`on` / `off`), it shows the current screen every cycle without a call; turn it `off` when done — it costs context every cycle.
- To keep a process running and still use the shell, start it in the background with its output in a log: `cmd > ~/app.log 2>&1 &`, then check the log with `tail`.
- To stop a running foreground process, send `C-c`.

## Interactive programs and keys

- Prefer non-interactive forms whenever they exist: `-y` / `--yes`, `--no-pager` or `PAGER=cat`, `DEBIAN_FRONTEND=noninteractive`, config flags instead of wizards.
- When a program does ask something, answer with `send`: plain text is typed and followed by Enter; key names (`C-c`, `C-d`, `Up`, `Tab`, `Escape`, `F10`) are pressed as keys; `text | Enter` types text and then presses keys. An empty `send` presses Enter.
- Full-screen programs (editors, pagers, `top`, `mc`) are hard to drive through snapshots. Avoid them; edit files with non-interactive tools instead. If you end up inside one, leave it: `q` for pagers, `Escape` then `:q!` and Enter for vim, `C-x` for nano, `F10` for mc.

## When the shell gets stuck

- A missing prompt usually means something is still running or waiting for input — look at the `screen` first and work out which.
- Try `C-c`, then `C-d`. `status` shows whether the session is alive.
- `reset` kills the session and starts a fresh shell — running processes stop and the current directory and environment are lost. Use it last.

## The sandbox environment

- Files in your home directory survive sandbox restarts; system-wide installs may not. Prefer user-level installs (`pip install --user`, a project virtualenv, a local npm prefix).
- `/tmp` may be small and not allow running programs; use a directory in your home for temporary files.
- Commands run as an ordinary user. Use `sudo` only if it is available and the task truly needs system-wide changes.
