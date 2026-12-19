# SSH sandboxes

An SSH sandbox is a machine you already have — a VM, a spare server, a
workstation — that an agent uses as its sandbox through one dedicated account.
Its id is `ssh:<name>`, it sits beside the Docker sandboxes, and you assign it
to an agent the same way.

It suits a small team that has machines and doesn't want Docker on the DepthNet
host, or wants the agent working where the code and tools already are.

## What it is and isn't

- **Registered, not created.** DepthNet never creates, resets or deletes
  anything on the machine. "Stop" only closes the kept-open connection.
- **One account.** Every command runs as the account the host was registered
  with. Requests for another user (for example `root` for package installs) run
  as that account and fail with the usual permission errors. Root accounts are
  refused, both when adding and when a check sees uid 0.
- **Isolation is the Unix account.** Whatever that user can read, the agent can
  read. There are no snapshots and no memory/CPU limits unless the machine sets
  them for the account.

## Security

- DepthNet generates its own ed25519 key for each host. The private key is
  stored encrypted with `APP_KEY`; nothing else is offered (no ssh-agent, no
  `~/.ssh`, no system ssh config).
- The host key is pinned when the host is added. A different key refuses to
  connect. If the machine was reinstalled, re-pin it with `sandbox:ssh pin`.
- Put the key in `authorized_keys` with `restrict` (the add command prints the
  line). It turns off forwarding and pty allocation, and DepthNet needs neither.
- Use a dedicated account with no sudo, keep other homes `chmod 700`, and keep
  the host on a LAN or VPN. Tokens, cookies or keys in that account's home are
  readable by the agent.

## Requirements on the host

Required: `bash`, `timeout` (coreutils), `tar`.
Recommended: `tmux` (the terminal plugin), `python3` (skills, lsp-runner),
`git`, `lsp-runner` (code intelligence).

`sandbox:ssh check` lists what is missing and prints the install commands. It
does not install anything itself.

## Setup

The hypervisor page (Admin → Sandboxes) does all of this: **Add SSH host**
scans the host key and shows its fingerprints, gives you the commands for the
machine, and **Check** reports what is missing. The same steps from the console:

1. Enable the backend in `.env` and restart:

   ```
   SANDBOX_SSH_ENABLED=true
   ```

2. Register the host. DepthNet scans its host keys and shows their fingerprints.
   Compare them with `ssh-keygen -lf` on the machine before you confirm:

   ```bash
   make artisan cmd="sandbox:ssh add build-vm agent@10.0.0.5"
   # or with the fingerprint already known:
   make artisan cmd="sandbox:ssh add build-vm agent@10.0.0.5:2222 --fingerprint=SHA256:…"
   ```

3. On the host, create the account and install the printed key line
   (`restrict ssh-ed25519 … depthnet-sandbox-build-vm`) into its
   `~/.ssh/authorized_keys`.

4. Check:

   ```bash
   make artisan cmd="sandbox:ssh check build-vm"
   ```

5. Assign `ssh:build-vm` to an agent like any other sandbox.

## Commands

| Command | |
|---|---|
| `sandbox:ssh list` | Registered hosts, enabled state, last check |
| `sandbox:ssh add <name> <user@host[:port]>` | Pin the host key, generate a key, print setup steps |
| `sandbox:ssh check <name>` | Connect, refuse root, list missing tools |
| `sandbox:ssh pubkey <name>` | Print DepthNet's public key for the host |
| `sandbox:ssh pin <name>` | Re-scan and re-pin the host key after a legitimate change |
| `sandbox:ssh enable/disable <name>` | Make the host available to agents, or not |
| `sandbox:ssh remove <name>` | Forget the host. Nothing on the machine is touched |

## Settings

| Variable | Default | |
|---|---|---|
| `SANDBOX_SSH_ENABLED` | `false` | Turn the backend on |
| `SANDBOX_SSH_RUNTIME_DIR` | `<tmp>/depthnet-ssh-<uid>` | Decrypted keys, pinned known_hosts, control sockets (0700) |
| `SANDBOX_SSH_CONNECT_TIMEOUT` | `10` | Seconds to connect |
| `SANDBOX_SSH_CONTROL_PERSIST` | `300` | Seconds a connection stays open after the last command |

DepthNet keeps one connection per host open for a few minutes (ssh
ControlMaster), so a stream of small commands costs milliseconds, not a
handshake each.
