# Security policy

## Supported versions

Security fixes are made against the [latest release](https://github.com/connexcs/freescout-mcp/releases/latest). Upgrade to it before reporting a problem, if you can.

## Reporting a vulnerability

Report vulnerabilities privately through [GitHub private vulnerability reporting](https://github.com/connexcs/freescout-mcp/security/advisories/new). Do not open a public issue, pull request, or discussion for a suspected vulnerability.

Please include:

- the module version, and the FreeScout and PHP versions;
- what an attacker can do, and what access they need first (for example an MCP token with a given scope, or none);
- the steps or a minimal request that reproduces it;
- any relevant configuration, and a suggested fix if you have one.

Remove tokens, passwords, and customer data from logs and examples before you submit them.

For how the module is designed to be secured, see [docs/security.md](docs/security.md).
