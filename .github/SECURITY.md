# Security Policy

## Supported Versions

| Version | Supported          |
| ------- | ------------------ |
| 0.1.x   | :white_check_mark: (once tagged, after its REQ-SEC-004 audit) |
| < 0.1.0 (unreleased `main` before the first tag) | :x: |

DocumentExtractKitBundle is tagged 0.x per minor (0.1.0 core + review UI, 0.2.0 REST API), each after its own
REQ-SEC-004 audit (it takes untrusted uploads and can send documents to a remote provider); only the latest 0.x minor
receives fixes until 1.0.0. See [docs/ROADMAP.md](../docs/ROADMAP.md).

## Reporting a Vulnerability

We take the security of DocumentExtractKitBundle seriously. If you believe you have found a security vulnerability, please report it privately:

- **Email**: hectorfranco@nowo.tech
- **Do not** open a public GitHub issue for security-sensitive bugs.

Please include:

- Type of issue (e.g., access bypass, cross-tenant read, upload or preview XSS, malware-scan bypass, prompt injection
  leading to an action, remote-engine gate bypass, secret leak, CSV injection)
- Affected file(s) and version/tag/commit
- Steps to reproduce
- Impact assessment
- PoC (if available; please use synthetic documents, never real personal data)

## Response Timeline

- Initial acknowledgment: within 48 hours
- Follow-up status: within 7 days
- Resolution: depends on complexity and impact

## Disclosure Policy

- We confirm receipt and validate the report.
- We prepare and publish a fix as soon as possible.
- We coordinate disclosure with the reporter.
- We credit responsible disclosure (unless anonymity is requested).

For technical details and the threat model, see [docs/SECURITY.md](../docs/SECURITY.md).
