# Enterprise readiness audit: Phase 1 baseline and remediation plan (Dot.Pulse)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26), run on Dot.Pulse on 2026-12-01. The structure follows
InfoDot R-72 and the Dot.Files and Dot.Design EA runs. Every finding below was measured afresh on this repository.

**What was audited:** `main` at `7bb16e9`.
- `gh repo view` confirms `main` is the default branch. The local `origin/HEAD` still points at the stale `feature/ecosystem-sso`
  branch (last commit 2026-08-10); that branch is not the trunk.
- `7bb16e9` is what production runs. Deploy run 46042050060 (2026-11-27) completed every step up to and including the cron
  install, then went red at the final smoke check (see O-07).
- Live site: `https://pulse.infodot.co.za`. Deploys are manual (`deploy.yml`, `workflow_dispatch`), so merging does not deploy.

**Method:**
- Five read-only reviews in parallel:
  1. authentication, authorisation, tenant isolation and OWASP application security;
  2. user-generated-content safety: XSS, moderation, reporting, blocking, spam, scraping and rate limits;
  3. privacy and POPIA: matching consent, Lines consent, data-subject rights, retention, exposure;
  4. email, notifications, the essential-cron list, deploy, backups and monitoring;
  5. UX/UI, accessibility and performance on a local copy, using the `impeccable` skill in audit mode against `DESIGN.md`.
- Tooling: the full PHPUnit suite, Pint, `composer audit` and `npm audit`.
- Live checks from an ordinary client: status codes, headers, cookies, exposure probes, the SSO sign-in path and mail DNS. Plus the
  logs of the last three production deploys.
- A rendered pass on a local copy (SQLite, `pulse:demo-seed`, local-only dev sign-in as a member and as a moderator):
  - axe-core 4.10.2 (WCAG 2.x A/AA) on 17 pages at 1440, 768 and 375 px, light and dark;
  - keyboard focus, touch targets, overflow and reduced motion;
  - query counts per page;
  - `pulse:bench --scale=0.2`.
- Each High finding was reproduced with a temporary test (deleted afterwards) or re-checked against the code or the deploy log.

Nothing in production was changed and no real data was touched.

The repository is public, so exploit detail for the security findings is kept out of it. It is in the owner's private audit folder
(`~/Dot/pulse-audit-private/SECURITY_DETAILS.md`).

`docs/ENTERPRISE_VENDOR_SECURITY_BLUEPRINT.md` is not on `main`. It exists only on the stale `feature/ecosystem-sso` branch
(`ce62222`, 2026-07-14). It is a generic governance checklist written before R-41 and describes none of the current product, so it
was read as background only. Where `docs/privacy-and-moderation.md` and `docs/programme/R41_*.md` make claims, they were checked
against the code; the wrong ones are listed (D-08, O-04).

## 1. Measured baseline

| Measure | Value | Source |
| --- | --- | --- |
| Size | 278 PHP files in `app/`, 239 Blade views, 26 migrations, 179 test files. 9 classes over 500 lines; the largest are `PulseBench` (958), `Matcher` (897) and `LineService` (865) | file counts |
| PHP tests | **1,983 tests: 1,975 pass, 7 skipped, 1 error.** 12,915 assertions, about 5 minutes on SQLite. The error is `ConsentLedgerTest`, which hard-codes a quote valid until `2026-11-30`; since 2026-12-01 validation correctly refuses it. **CI on `main` is therefore red, and `deploy.yml` uses CI as its gate, so every deploy is blocked** (O-01, fixed in this PR) | `phpunit` |
| Test runner | `php artisan test` with default settings dies with "premature end of PHP process" (memory). `phpunit -d memory_limit=1G` runs clean. CI is not affected | local runs |
| Style | `pint --test` passes | `pint` |
| Static analysis | **None.** No PHPStan or Larastan configuration and no analysis in CI | repository |
| Dependencies | `composer audit`: **6 advisories in 4 packages**: symfony/mailer ×2 (STARTTLS handling), symfony/routing ×2, symfony/http-kernel, laravel/framework (low). `npm audit --omit=dev`: 0. No Dependabot configuration | audits |
| CI | PHPUnit only, PHP 8.4, SQLite in memory. No Pint, audit, build, static analysis, accessibility or database matrix job | `ci.yml` |
| Deploys | **The last three production deploys are all red** (2026-11-25, 11-27, 11-27). Each finished the release and failed only at the smoke check, which still expects `/login` to answer 200; with SSO on it correctly answers 302 to `/sso/login` | runs 45575475989, 45998549553, 46042050060 |
| Live headers | CSP **enforced** with nonces, `script-src-attr 'none'`, `frame-ancestors 'none'`, `form-action 'self'`. It keeps `'unsafe-eval'` (Livewire/Alpine) and a leftover `ws://localhost:8080` in `connect-src`. HSTS one year with `includeSubDomains`. `X-Frame-Options: DENY`, nosniff, Referrer-Policy, Permissions-Policy | `curl -I` |
| Live cookies | `dotpulse-session`: secure, httponly, `samesite=lax`, 2 hours. `XSRF-TOKEN`: secure, lax | `curl -I` |
| Live sign-in | `/login` 302 to `/sso/login`. `/api/user` 401 | `curl` |
| Live exposure | `.env`, `.git/config` and `storage/logs/laravel.log` 403. **`/privacy`, `/terms` and `/.well-known/security.txt` all 404**: there is no public privacy notice, terms page or disclosure policy | `curl` |
| Mail DNS (infodot.co.za) | SPF `~all` (softfail). DMARC `p=none` with no reporting address. DKIM `default._domainkey` present | `dig` |
| Production mail | **Unverified.** The code default and `.env.example` are `log`. The host value cannot be read from here | `config/mail.php`, owner item |
| Production database | **Unconfirmed.** The docs and README say PostgreSQL 16, but the fleet backup tool lists only Dot.Projects as PostgreSQL. If it is SQLite, it runs with no busy timeout, no WAL and deferred transactions (the Dot.Design lost-write risk) | docs, `InfoDot/docs/programme/BACKUPS.md`, owner item |
| Accessibility (axe) | **15 of 17 pages clean at every width.** The exceptions: `/floor` at 1440 shows 1–2 "serious" contrast nodes, caused by reason text held at opacity 0 until a scroll observer fires (Y-01). No horizontal overflow at 375 or 768 on any page | local axe run |
| Queries per page | Business page 69–71, Lines inbox 47, search 43, beat 42, floor 41–45, need 29, thread 27, privacy 22. Background poll 11–13 every 30 s | `DB::listen` on demo data |
| Benchmarks | `pulse:bench --scale=0.2 --runs=5` on SQLite: every target met (floor and search p95 under 300 ms, inbox 15 ms, thread 23 ms). Full scale and PostgreSQL not re-run | `pulse:bench` |

## 2. Essential cron: what actually runs in production

By owner order (2026-11-27) the host runs only scheduled work that sends email or notifications. `App\Support\EssentialCron` skips
every scheduled event whose command does not contain a name from `config/dot_cron.php`. **The list is not empty**: `pulse:digest`
and `pulse:expire` run. The queue worker has its own crontab line every two minutes and is not affected by the switch.

| Scheduled job | Cadence | Sends mail or notifications? | Runs now? |
| --- | --- | --- | --- |
| `pulse:digest` | hourly | yes, the digest email | yes |
| `pulse:expire` | hourly | yes, "hiring signal lapsed" | yes |
| `pulse:lines:sweep` | hourly | **yes**: tells senders a request expired, tells both sides a quote expired; also lapses open doors and reveals blind reviews | **no** (E-01) |
| `pulse:match` | 10 min | no direct send, but it writes the matches the digest is built from | **no** (E-02) |
| `pulse:sweep-pending` | 5 min | no; hands posts stuck in "pending" to human moderation | **no** (M-04) |
| `pulse:retention` | daily | no; purges data past its documented retention | **no** (D-03) |
| `pulse:index` | hourly | no | no |
| `pulse:publish-metrics` | daily | no | no |

`EssentialCronTest` checks that the named jobs run and others are skipped. It does not check that every job that sends a notification
is on the list, which is how `pulse:lines:sweep` was missed (E-09).

## 3. Initial scorecard (brief's weights)

| Area | Weight | Initial | Basis |
| --- | ---: | ---: | --- |
| Security and data protection | 20% | **6.0** | No Critical. Object-level authorisation is unusually thorough: locked Livewire IDs, policy and service checks on every action sampled, 404 rather than 403. The SSO client uses PKCE, nonce, RS256 and replay guards. Uploads are re-encoded and served through an authorising controller. No XSS sink was found. Post moderation fails closed. Matching is opt-in and explainable, and respects blocks; Lines gate contact details until consent.<br>Points lost on:<br>• an unverified email change that lets a member take over page invitations and lock the real person out of SSO (S-01);<br>• comments and replies skipping every content rule (M-01);<br>• blocks not reaching follows, comments, profiles or the feed (A-01);<br>• account deletion destroying other people's records and co-owned pages (D-01);<br>• no privacy notice, including the undisclosed transfer of post text to an AI provider abroad (D-02);<br>• retention paused (D-03);<br>• 6 dependency advisories (S-03). |
| Functional correctness and regression stability | 15% | **6.5** | 1,975 of 1,983 tests pass; the suite is broad (Lines, discovery, moderation, privacy, SSO, drift).<br>Points lost on:<br>• CI red on `main`, blocking every deploy (O-01);<br>• long Lines hiding their newest messages (X-01);<br>• requests, quotes, doors and blind reviews never expiring or revealing while `lines:sweep` is paused (E-01);<br>• digests starved because `pulse:match` is paused (E-02);<br>• a held post editable while a moderator reviews it (M-03). |
| UX/UI quality and usability | 15% | **7.5** (partially verified) | "The Floor" is coherent in both themes and at every width tested. Copy is specific, empty states are real, every control tried did something and saved.<br>Points lost on: X-01 (seen in the browser); the same "You" heading on every Me page (X-02); the brand logo reused as the member's avatar (X-03); about 95 font sizes off the documented ramp (X-05). Not exercised: post and community pages (no posts in the demo data), a real SSO round trip. |
| Accessibility | 10% | **8.0** (partially verified) | axe near-clean on 17 pages at three widths, skip links, visible focus, labelled dialogs, reduced motion in CSS and JS.<br>Points lost on: reason text hidden until a scroll observer fires (Y-01, the same failure class as InfoDot R-68); touch targets under 44 px in Lines on phones (Y-02); no accessibility check in CI; no screen-reader pass yet. |
| Email and notification reliability | 10% | **5.0** | The design is sound: mail is queued after commit, preferences and quiet hours are respected, notices are coalesced, Markdown in user text is escaped, the digest has a signed one-click unsubscribe and List-Unsubscribe headers.<br>Points lost on:<br>• Lines notifications silenced and the digest starved by the essential-cron list (E-01, E-02);<br>• production mailer and sender unverified (E-07);<br>• one SMTP error aborting the whole digest run (E-03);<br>• daily or weekly digest users never getting Lines mail (E-04);<br>• failed mail lost silently (E-05);<br>• security mail answering 500 when SMTP is down (E-06);<br>• DMARC `p=none`. |
| Performance and scalability | 10% | **7.0** | Good indexes on matches, signals, conversations and messages; feeds are capped; benchmarks met at 0.2 scale.<br>Points lost on: the thread poll re-rendering the whole conversation every 10 s (P-01); repeated membership lookups (P-02); unbounded lists (P-03); production engine unconfirmed, and untuned if it is SQLite (O-04); never measured on the production engine. |
| Code quality and architecture | 10% | **6.5** | Clear service layer (Lines, Discovery, Entities, Operator), policies, a large suite, Pint clean.<br>Points lost on: no static analysis; nine classes over 500 lines; two parallel account surfaces (Jetstream's `/user/profile` and the Me hub) that bypass each other's rules (M-02, D-01); docs that contradict the code on the database, the cron and retention (D-08, O-04). |
| Infrastructure and operational reliability | 10% | **5.5** | Deploy engineering is strong: forced production settings, a crontab write under `flock` with read-back and restore, an app-folder deny guard, a database-aware `/up`, secret names only in logs.<br>Points lost on:<br>• three red deploys in a row, so a real failure would look the same as the stale check (O-07);<br>• CI red and blocking releases (O-01);<br>• no database backup inside the deploy before `migrate` (O-02);<br>• the host resets to `origin/main`, not the SHA CI tested (O-03);<br>• nothing watches the scheduler, the queue or `failed_jobs` (O-05);<br>• no disclosure policy, no Dependabot. |
| **Weighted total** | 100% | **6.5 / 10** | 1.20 + 0.98 + 1.13 + 0.80 + 0.50 + 0.70 + 0.65 + 0.55 |

**Gate:** no Critical finding is open, so the score stands. The brief requires every High to be resolved before the 9.5 target can be
claimed. It cannot be claimed on code work alone: several Highs need owner decisions (section 7).

## 4. Findings register

Severity: **Critical** = immediate security, data-integrity or production-failure risk. **High** = serious vulnerability, broken
functionality or significant operational risk. **Medium** = material usability, maintainability or reliability issue.
**Low** = minor. "Reproduced" means proven by a temporary test or in the browser. "Owner" marks items only the owner can do or decide.

### Security and authentication (S)

| ID | Sev | Finding | Evidence | Fix (phase) |
| --- | --- | --- | --- | --- |
| S-01 | **High** | A signed-in member can change their email address with no verification and stay "verified". Page invitations and SSO linking both key on that address, so this lets a member take over another company's page invitation and block the real person's first InfoDot sign-in. Reproduced | Fortify `updateProfileInformation` on; `User` lacks `MustVerifyEmail`; details private | InfoDot owns the email address: turn the local email change off and sync it from SSO claims at each sign-in (EA-1) |
| S-02 | Medium | The R-50 company-entitlement decision runs only on the legacy InfoDot redeem path, not on the OIDC path production is moving to | `App\Sso\PulseProvisioner::afterSignIn`, `EnsureCompanyEntitled` | Run team sync and the entitlement decision in `afterSignIn`; fail closed when absent (EA-1) |
| S-03 | Medium | 6 dependency advisories, including two in symfony/mailer that weaken STARTTLS (SSO claim codes travel by mail) | `composer audit` | Update symfony/* and laravel/framework; add `composer audit` to CI (EA-1) |
| S-04 | Low | The legacy redeem's login-CSRF origin check is looser than it should be when its URL setting is unset | `EcosystemAuthController.php:79` | Refuse when unset (EA-1) |
| S-05 | Low | SSO sign-ins skip local two-factor, yet the local 2FA screens are still offered | `SsoController`, Fortify features | Remove local 2FA; InfoDot's 2FA applies (EA-1) |
| S-06 | Low | A client-writable list in the quote request can reveal names of pages the user may not see (sending is still gated) | `Lines\QuoteRequest::$selected` | Filter by `Gate::allows('view')` or lock the property (EA-1) |
| S-07 | Low | `PulseProfile::$fillable` includes `role` and `is_verified` (no current path writes them from input) | `app/Models/PulseProfile.php` | Remove from `$fillable`; `forceFill` in the admin path (EA-1) |
| S-08 | Low | CSP keeps `'unsafe-eval'` and a leftover `ws://localhost:8080`; `.env.example` ships `APP_DEBUG=true`, `LOG_LEVEL=debug` | `SecurityHeaders.php:63`, live header | Drop the localhost source; production-safe example; Alpine CSP build when feasible (EA-1) |

### User-generated content, moderation and abuse (M, A, U)

| ID | Sev | Finding | Evidence | Fix (phase) |
| --- | --- | --- | --- | --- |
| M-01 | **High** | Comments and replies skip every automatic content rule (threats, scams, contact details, link floods) and are public at once. Reproduced | `PostShow::postComment`, `postReply`, comment edit; no observer on `PulseComment`; admitted in `privacy-and-moderation.md:118` | Run `ContentGate`/LocalRules on comment create and edit; hold like posts; held comments in the moderation queue (EA-1) |
| A-01 | **High** | Blocking stops Lines and discovery but not the social layer: a blocked person can still comment on the blocker's posts, open their profile and re-follow them (each follow notifies). Reproduced | `BlockService` not consulted in `FollowButton`, `PulsePostPolicy`, `UserProfile`, `HomeFeed`, community join | Enforce blocks both ways in those policies and components; 404 on `/u` (EA-1) |
| A-02 | Medium | Follow/unfollow toggling floods the target with notifications (40 toggles = 20 notices). Reproduced | `FollowButton.php:30-55` | Throttle follows; one `NewFollower` per pair per day (EA-1) |
| M-02 | Medium | The old Jetstream profile form writes headline and bio past the profile moderation gate, and profile cards show a held bio anyway. Reproduced | `UpdatePulseProfileForm.php:55-77`, `ProfileService::card` | Route through `ProfileService::update` or remove the form; hide held text (EA-1) |
| M-03 | Medium | A held post can be edited while a moderator reviews it, and "approve" publishes whatever the text is at that moment | `PulsePostPolicy::update`, `ModerationQueue::heldPost` | Block edits while held, or approve only the version the moderator saw (EA-1) |
| M-04 | Medium | A post whose moderation job is lost stays "pending" for ever, invisible to the public and to moderators, because `pulse:sweep-pending` is paused | `routes/console.php:13`, `dot_cron.php` | Owner decision to make it essential, or show stale pending posts in the queue (EA-3) |
| A-03 | Low | Repeated join request/cancel notifies every community manager each time (cap 10/min) | `CommunityMembershipService` | Cooldown after cancel; notify once per pair per day (EA-1) |
| M-05 | Low | The AI moderation prompt strips only exact delimiter strings (the model's verdict is advisory only) | `AiModerationService::buildPrompt` | Escape `<`/`>` or use a random delimiter (EA-1) |
| M-06 | Low | The moderation desk shows 50 oldest items with no filter, search or paging (every decision is logged) | `ModerationDesk::LIMIT` | Filters and paging (EA-5) |
| A-04 | Low | Post reports and Lines reports share one rate-limit key | `PulseThrottle`, `Lines\Throttle` | Separate prefixes (EA-1) |
| A-05 | Low | People's profiles use sequential IDs with no route throttle, so a signed-in account can walk them | `/u/{id}` | Throttle; non-sequential handles (EA-1) |
| U-01 | Low | Display names are never content-checked (output is escaped; not XSS) | profile update | Run names through LocalRules (EA-1) |

### Privacy and data protection (D)

| ID | Sev | Finding | Evidence | Fix (phase) |
| --- | --- | --- | --- | --- |
| D-01 | **High** | Deleting an account hard-deletes other people's records (the enquiry and messages in another business's thread, reviews of a page) and deleted a whole co-owned page in the test. It bypasses the documented pseudonymising eraser and leaves uploaded files on disk. Reproduced | `Actions/Jetstream/DeleteUser.php:20-27`; `cascadeOnDelete` foreign keys; `/user/profile` still renders the delete form | Route deletion through `PrivacyEraser`, refuse while sole owner of a page, change those keys to `nullOnDelete` (EA-2) |
| D-02 | **High** (owner/legal) | No privacy notice or terms page: no responsible party, Information Officer, purposes, complaint route, or disclosure that post text is sent to an AI provider in the US (POPIA s72 cross-border transfer). `/me/privacy` is a consent ledger, not a notice | `config/jetstream.php:63`; live `/privacy` 404 | Draft notice and route in EA-2; **wording and operator details need the owner's (and ideally a lawyer's) approval before deploy** |
| D-03 | **High** (owner decision) | The retention policy is documented but not running: `pulse:retention` is paused, so nothing ages out. Low impact today (data from 2026-11-08); the first purges fall due late December | `dot_cron.php`, `R41_PRIVACY.md` | One line in `dot_cron.essential`, or correct the docs (EA-3) |
| D-04 | Medium | Erasure and deletion leave names behind in follower and join-request notifications, and orphan the user's own notifications. Reproduced | `PrivacyEraser.php:112, 200` | Scrub every notification type by id as well as name (EA-2) |
| D-05 | Medium | Uploaded files stay on disk after account deletion | `DeleteUser` | Covered by D-01 (EA-2) |
| D-06 | Medium (owner) | "Erase my data" never removes the account record; reviews are pseudonymised, not unlinked as documented. There is no deletion hand-off from InfoDot | `PrivacyEraser.php:117` | Decide the account-lifecycle contract with InfoDot (deprovision webhook); null `user_id` on erased reviews (EA-2) |
| D-07 | Low | The database default for the digest is "on" while the code default is opt-in | migration `2026_11_08_100000:300` | Migration to default false (EA-2) |
| D-08 | Low | Docs are wrong in places: blocks "stay" (they cascade), sweep-pending "runs every 5 minutes" (paused), messages and media "have no code" (they do) | `R41_PRIVACY.md`, `privacy-and-moderation.md` | Correct the docs (EA-2) |
| D-09 | Low | Account deletion is not audited (export and erase are) | `DeleteUser` | Audit row `account.delete` (EA-2) |

### Functional correctness (F, X)

| ID | Sev | Finding | Evidence | Fix (phase) |
| --- | --- | --- | --- | --- |
| O-01 | **High** | CI red on `main` from an expired test date; the deploy gate blocks every release | `ConsentLedgerTest.php:132` | **Fixed in this PR** (relative date) |
| X-01 | **High** | A Line with more than 200 messages shows the oldest 200 and never the newest, with no control to load more. Reproduced in the browser | `LinePresenter.php:85-95`, `Thread::render` | Load the newest 200 with an "earlier messages" cursor (EA-4) |
| E-01 | **High** | (also listed under email) while `pulse:lines:sweep` is paused, requests never close, quote slips never expire, open doors never lapse and blind reviews are revealed only by their read-time checks | `SweepLines.php` | Owner decision on the essential list (EA-3) |

### UX/UI and accessibility (X, Y)

| ID | Sev | Finding | Evidence | Fix (phase) |
| --- | --- | --- | --- | --- |
| Y-01 | Medium | Match reason text and its "Stop using this" button sit at opacity 0 until a scroll observer fires, and lose their ready state after Livewire morphs; axe flags them. Same failure class as InfoDot R-68 | `kit.css:615`, `shell.js:176-197` | Hide only under `js-motion`, never hide the text or button, re-run after `livewire:morphed` (EA-5) |
| Y-02 | Medium | Touch targets under 44 px on phones: Lines header actions, "Report this message" (24 px), "What was asked", "Back to the floor", the need-form "Clear" (20 px) | measured at 375 px | `--tap` minimum below 860 px (EA-5) |
| X-02 | Low | Every Me page has the same H1, "You" | `/me/*` | Tab name in the H1 (EA-5) |
| X-03 | Low | The Floor hero reuses the brand logo as the member's avatar | `/floor` | Member initials or photo (EA-5) |
| X-05 | Low | About 95 font sizes are off the documented type ramp | `operator.css:101`, `shell.css:383`, `public.css` | Record the real steps in `DESIGN.md` or snap to the ramp (EA-5) |
| Y-03 | Low | The profile-photo file input is 1×1 px; keyboard focus on its label not verified | `kit.css:1649` | Confirm and fix the focus ring (EA-5) |

### Email and notifications (E)

| ID | Sev | Finding | Evidence | Fix (phase) |
| --- | --- | --- | --- | --- |
| E-01 | **High** (owner decision) | `pulse:lines:sweep` sends Lines notifications but is not on the essential list, so request-expiry and quote-expiry notices are never sent | `dot_cron.php:19-22`, `SweepLines.php:59`, `QuoteService.php:303/308` | Add to `dot_cron.essential` (EA-3) |
| E-02 | **High** (owner decision) | `pulse:match` is paused, so the digest, which reads only stored matches, carries only matches computed inline when someone posts. New signals from others are never matched, so digests are mostly empty | `DigestBuilder.php:56-80` | Make it essential, or say plainly that digests are off (EA-3) |
| E-03 | Medium | One SMTP error aborts the whole hourly digest run for everyone after that user | `DigestSender.php:98` | Per-user try/catch with `report()`, or queue the digest (EA-3) |
| E-04 | Medium | People on daily or weekly frequency never get Lines or outcome email: the code defers it to the digest, which carries matches only | `Notifier.php:57-58` | Put unread Lines items in the digest, or send transactional mail regardless (EA-3) |
| E-05 | Medium | A failed mail is lost silently: no retries/backoff on the notice, nothing watches or prunes `failed_jobs` | `PulseNotice`, no `Queue::failing` | Tries and backoff; failed-jobs count in health and an alert (EA-3) |
| E-06 | Medium | Security mail (step-up code, SSO claim, invitation, password reset) is sent synchronously and answers 500 when SMTP is down; the step-up rate-limit hit is spent first | `StepUp.php:58-63` | Catch, show a clear message, refund the attempt (EA-3) |
| E-07 | Medium (owner) | Production mailer and sender unverified; the code falls back to `log` and to `hello@example.com`, and a literal `null` sender breaks every email (the Dot.Files failure) | `config/mail.php:17, 114` | Owner confirms host `MAIL_*`; code fallback `no-reply@infodot.co.za` (EA-3) |
| E-08 | Low | If the mailer is `log`, SSO claim codes are written to the log that `server-logs.yml` tails into Actions logs | `server-logs.yml:58-63` | Redact codes; never `log` in production (EA-3) |
| E-09 | Low | The essential-cron test cannot catch a missing notification job | `EssentialCronTest.php` | Assert every notifying job is listed (EA-3) |
| E-10 | Low | Quiet hours drop the email instead of deferring it; one line of dead code | `Notifier.php:52, 60` | Defer to the end of quiet hours (EA-3) |
| E-11 | Low (owner) | Broadcast notifications are queued; with `BROADCAST_CONNECTION=reverb` and no Reverb server they land in `failed_jobs`. The deploy only warns | `deploy.yml:387` | Owner sets `log` on the host (EA-3 checks it) |

### Performance and scalability (P)

| ID | Sev | Finding | Evidence | Fix (phase) |
| --- | --- | --- | --- | --- |
| P-01 | Medium | The thread polls every 10 s and re-renders the whole 200-message conversation even when nothing changed | `thread.blade.php:15` | Poll with an after-id cursor and append (EA-4) |
| P-02 | Low | The same membership lookup runs 12× per Lines inbox request; the business page fetches its entity 4× | `PulseConversation.php:207`, `Inbox.php:172` | Memoize per request (EA-4) |
| P-03 | Low | Unbounded lists on growing data: comments, held posts, blocks and mutes, a user's reviews | `PostShow.php:70`, `ModerationQueue.php:112`, `Me/Privacy.php:212` | Cap or paginate (EA-4) |
| P-04 | Low | `notifications` has only the morph index; the unread badge query is polled | migrations | `(notifiable_id, read_at)` index (EA-4) |

### Code quality (Q)

| ID | Sev | Finding | Evidence | Fix (phase) |
| --- | --- | --- | --- | --- |
| Q-01 | Medium | No static analysis anywhere | repository | Larastan at a baseline level in CI (adding a dev dependency needs the owner's OK) (EA-6) |
| Q-02 | Low | Two account surfaces (Jetstream `/user/profile` and the Me hub) with different rules; the first is the root of S-01, M-02 and D-01 | routes, views | Retire the Jetstream profile surface where the Me hub covers it (EA-1/EA-2) |
| Q-03 | Low | Nine classes over 500 lines | file counts | Split only where a fix touches them; no rewrite |
| Q-04 | Low | The default test command dies on memory | local run | Set `memory_limit` in `phpunit.xml` (EA-6) |

### Operations and CI (O)

| ID | Sev | Finding | Evidence | Fix (phase) |
| --- | --- | --- | --- | --- |
| O-07 | **High** | The smoke check has failed on every deploy since SSO went on (it expects `/login` 200). Three red deploys in a row mean a real failure would look identical | `deploy.yml:593`; runs above | Accept 302 to `/sso/login`; keep the other checks (EA-6) |
| O-02 | **High** | No database backup inside the deploy before `migrate --force`; the rollback copy holds code and files only | `deploy.yml:244-245` | Engine-aware dump before migrate (`sqlite3 .backup` / `pg_dump`), plus the fleet `backups.yml` run/verify before each deploy (EA-6) |
| O-03 | Medium | The host runs `git reset --hard origin/main`, not the SHA CI tested | `deploy.yml:327-330` | Pass `github.sha`, require it on `main`, reset to it (EA-6) |
| O-04 | Medium (owner) | Production database engine unconfirmed; docs say PostgreSQL, the fleet backup tool suggests otherwise. If SQLite, it is untuned | `config/database.php:41-44` | Owner runs `backups.yml mode=inventory`; if SQLite, WAL, busy_timeout and IMMEDIATE plus a concurrency test (EA-4/EA-6) |
| O-05 | Medium | Nothing monitors the scheduler, the queue worker or `failed_jobs`; a dead worker shows only as posts stuck in "pending" | no heartbeat job | Heartbeat timestamps and failed-job count in `/up` or a status endpoint for the fleet watchdog (EA-6) |
| O-06 | Medium | `pulse:sweep-pending` and `pulse:retention` paused (see M-04, D-03) | `dot_cron.php` | Owner decision (EA-3) |
| O-08 | Low | A release that fails after `artisan down` leaves the site in maintenance mode with no alert | `deploy.yml:250-252` | Notify on failure (EA-6) |
| O-09 | Low | CI runs PHPUnit only, on SQLite, on PHP 8.4 (composer allows 8.3) | `ci.yml` | Pint, audits, build and a database job matching production (EA-6) |
| O-10 | Low | Logging defaults to one unrotated file at `debug`; the deploy does not force the level | `.env.example` | Daily channel at `warning` (EA-6) |
| O-11 | Low | No `security.txt`, `SECURITY.md` or Dependabot | live 404, repository | Add them (EA-6) |

## 5. Verified sound (positive evidence)

- **Authorisation:** every signed-in route group has `auth:sanctum`, the session middleware, entitlement, `verified` and
  `onboarded`. Entity, offer, role, need, line, quote, signal and report IDs are `#[Locked]` in Livewire. Every action sampled
  re-authorises in a service or policy. Team managers cannot touch owners or admins. Operator role is set only in the database and is
  re-checked on every call.
- **SSO client:** authorisation code with PKCE S256, single-use state, nonce, RS256 only, issuer/audience/expiry checks, callback
  replay refused, session regenerated, back-channel logout with replay guard. Local credential posts blocked while SSO is on.
  Registration closed. Password reset does not reveal accounts.
- **Content rendering:** all user text through `{{ }}`; the four `{!! !!}` uses wrap `nl2br(e(...))`. No Markdown, linkify or
  JSON-LD rendering. URL fields accept only http/https and render `rel="nofollow noopener ugc"`. Mail escapes Markdown.
- **Post moderation fails closed:** posts wait as "pending"; the local rules work with no AI key; model failures hold for a human;
  editing a live post sends it back to "pending". Listings (needs, offers, roles, pages, profiles via the Me hub) are checked on
  create and edit. Reports cover almost every content type, are throttled and de-duplicated.
- **Privacy by design:** discoverability defaults to off; matching respects blocks, mutes and suspensions in both directions and
  explains every match in plain sentences; protected traits are excluded. Anonymous talent cards use a k≥5 cohort. Lines withhold
  contact details until acceptance; consent is recorded and withdrawable in one tap; reveals are audited. Blind reviews hold at read
  time. Export and erasure need a typed phrase plus an emailed code and are throttled. Logs carry IDs only; the analytics snapshot is
  platform-wide counts.
- **Uploads:** re-encoded with GD, MIME-checked, size-capped, served by an authorising controller with `nosniff` and a sandbox CSP.
- **Deploy hygiene:** forced `APP_DEBUG=false`/`APP_ENV=production`, crontab written under `flock` with read-back and restore, an
  app-folder deny guard, targeted cache clears, secret names only in logs, queue `retry_after` longer than the worker's run.
- **Accessibility and UX:** skip links, 3 px focus rings, reduced motion, labelled dialogs, both themes, no overflow at 375 px,
  branded error pages that leak nothing.

## 6. Remediation plan

One PR per phase, merged on green CI with the owner's go-ahead, deployed only on the owner's instruction, one deploy at a time across
the Dot fleet, after InfoDot `backups.yml` `mode=run` then `mode=verify` for this app.

| Phase | Scope | Findings | Notes |
| --- | --- | --- | --- |
| **EA-0** (this PR) | Baseline report and plan; one test fix so CI is green again | O-01 | Docs plus one test file. No application code |
| **EA-1** Security and content safety | Email change locked to InfoDot; entitlement on the OIDC path; dependency updates; comment moderation; blocks across the social layer; follow and join throttles; held-post edit lock; legacy surface fixes | S-01–S-08, M-01–M-03, M-05, A-01–A-05, U-01, Q-02 | Regression test for each. No migration expected |
| **EA-2** Privacy and data lifecycle | Safe account deletion through the eraser; notification scrubbing; digest default; account-deletion audit; doc corrections; privacy notice and terms pages | D-01, D-02 (draft), D-04–D-09 | `nullOnDelete` foreign-key migrations. **Notice wording needs owner approval before deploy** |
| **EA-3** Communication and cron | Essential list per owner decision; a test that every notifying job is essential; digest resilience; transactional mail for digest users; retries and failed-job visibility; friendly security-mail failures; sender fallback; log redaction | E-01–E-11, M-04, D-03, O-06 | Mail copy follows the Dot.Files `mail-config.yml` pattern if the owner wants InfoDot's mail settings |
| **EA-4** Lines and performance | Newest-messages cursor; incremental thread poll; memoized lookups; caps; notifications index; SQLite tuning if production is SQLite, with a concurrency test that saves are not lost | X-01, P-01–P-04, O-04 | Verified with `pulse:bench` and a concurrency test, so the fix cannot add a write-lock regression |
| **EA-5** UX and accessibility | Reason text always visible; 44 px targets; Me headings; avatar; type ramp; moderation desk filters; axe in CI as a gate | Y-01–Y-03, X-02, X-03, X-05, M-06 | Through the design skills (impeccable) inside "The Floor" direction |
| **EA-6** CI, deploy and operations | Smoke check fixed; deploy pinned to the tested SHA; engine-aware DB backup before migrate; heartbeat and failed-jobs health; failure alert; CI jobs (Pint, audits, build, static analysis); Dependabot; `security.txt` and `SECURITY.md`; logging | O-02, O-03, O-05, O-07–O-11, Q-01, Q-04, S-03 gate | Larastan needs the owner's OK to add a dev dependency |
| **EA-7** Independent re-score | Three fresh reviewers who have not seen this work re-score every area from evidence | all | Lesson from Dot.Design: each fix is re-checked for new problems |
| **EA-8** Re-score fixes and final report | Fix what EA-7 finds; `EA_FINAL_REPORT.md` with the Phase 13 deliverables | as found | |

## 7. Owner items (not done here)

1. **Go-ahead** to merge this PR and start EA-1.
2. **Essential cron decision:** add `pulse:lines:sweep` (sends Lines notifications), `pulse:match` (feeds the digest),
   `pulse:sweep-pending` (moderation safety net) and `pulse:retention` (POPIA retention) to `config/dot_cron.php`? The first is a
   notification job under the existing order; the other three are a judgement call for the owner.
3. **Privacy notice:** the responsible party, the Information Officer's contact details, and approval of the wording, including the
   cross-border AI moderation disclosure (D-02).
4. **Account lifecycle with InfoDot:** should deleting an InfoDot account erase the Pulse account (D-06)?
5. **Host `.env`:** confirm `MAIL_MAILER=smtp`, a real `MAIL_FROM_ADDRESS`, `BROADCAST_CONNECTION=log`, `LOG_LEVEL=warning`,
   and `DB_CONNECTION` (or run InfoDot `backups.yml` with `mode=inventory`).
6. **Mail DNS:** DMARC from `p=none` to `quarantine` with a reporting address; SPF from `~all` to `-all` once all senders are listed.
7. **Branch protection** on `main` requiring CI.
8. **Dev dependency:** OK to add Larastan for static analysis (EA-6).
9. **Later, with access only the owner has:** a timed restore drill, and a manual screen-reader pass.
