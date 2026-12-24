# Security

Please report vulnerabilities privately: **Security → Report a vulnerability**
(<https://github.com/rnr1721/depthnet/security/advisories/new>).
Do not open a public issue.

DepthNet is self-hosted, and its agents run commands by design. An administrator
or an agent running code in its sandbox is not a vulnerability; escaping the
sandbox or reaching this without the right to is.

The same goes for host-level plugins such as Shell that an administrator has
enabled. Talking an agent into something its own tools allow is a known risk of
LLM agents, not a vulnerability by itself; getting around the platform's access
checks that way is.

The project is maintained by one person. Expect a first reply within a week or two.
There is no bug bounty; confirmed reports are credited in the advisory.

## What helps in a report

The affected version or commit, steps to reproduce, and what you expected versus
what actually happened. A proof of concept is welcome but not required — a clear
description is enough to start.

## Security model

How DepthNet isolates command execution, and what the user roles can and cannot
do, is described in [docs/security.md](docs/security.md).
