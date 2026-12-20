# Security policy

## Supported versions

Security fixes go into the latest release only.

## Reporting a vulnerability

Do not open a public issue. Report it privately through GitHub's [Report a vulnerability](https://github.com/vennacor/php-metrics/security/advisories/new) form, or email support@vennacor.com.

Include the affected version, how to reproduce the problem, and its impact. You'll get a reply within five working days. Once a fix is released, we'll publish an advisory and credit you unless you'd rather stay anonymous.

Things that are in scope include:

- recorded label values that leak secrets the app didn't pass in;
- input that can crash the app or a worker through a recording call.
