# Security

Please report vulnerabilities privately: **Security → Report a vulnerability**
(<https://github.com/rnr1721/depthnet/security/advisories/new>).
Do not open a public issue.

DepthNet is self-hosted, and its agents run commands by design. An administrator
or an agent running code in its sandbox is not a vulnerability; escaping the
sandbox or reaching this without the right to is.

The project is maintained by one person. Expect a first reply within a week or two.
There is no bug bounty; confirmed reports are credited in the advisory.

## What helps in a report

The affected version or commit, steps to reproduce, and what you expected versus
what actually happened. A proof of concept is welcome but not required — a clear
description is enough to start.

## Security model

How DepthNet isolates command execution, and what the user roles can and cannot
do, is described in [docs/security.md](docs/security.md).
