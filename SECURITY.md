# Security policy

Dot.Pulse (https://pulse.infodot.co.za) is part of the Dot ecosystem run by BluePin Inc. Sign-in and accounts are
provided by InfoDot (infodot.co.za).

## Reporting a vulnerability

Email **privacy@infodot.co.za** (BluePin's Information Officer, who also handles security reports) with
"Security report: Dot.Pulse" in the subject, and include:

- what you found and where (URL, request, or file and line);
- the steps to reproduce it, and what an attacker could do with it;
- how to reach you.

Please do **not** open a public GitHub issue or pull request for a vulnerability: this repository is public. Do not
access, change or delete other people's posts, messages or business pages beyond what is needed to show the problem;
use your own accounts. Do not run load or denial-of-service tests against the live site.

## What happens next

- We acknowledge your report within **3 working days**.
- We tell you what we found and our plan within **10 working days**.
- Critical and high-severity issues are fixed first, and we tell you when the fix is live.
- We credit you when the fix ships, unless you would rather we did not.

## Scope

pulse.infodot.co.za and the code in this repository. Report problems in the central sign-in itself (infodot.co.za) to
the same address.

Out of scope: denial-of-service and volumetric testing, social engineering, physical attacks, reports from automated
scanners without a demonstrated impact, and missing headers or best practices with no exploitable effect.

## Supported versions

Only the version deployed at https://pulse.infodot.co.za (the `main` branch) is supported.

The machine-readable contact is https://pulse.infodot.co.za/.well-known/security.txt. The ecosystem-wide policy is at
https://infodot.co.za/security.
