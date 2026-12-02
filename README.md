<div align="center">

<img src="public/images/logo.png" alt="Dot.Pulse" width="320" />

<br /><br />

**Introductions that say why: needs, offers and roles matched on what is true, then a conversation with a clear outcome.**

<br />

![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?style=flat-square&logo=laravel&logoColor=white) ![PHP](https://img.shields.io/badge/PHP-8.3%2B-777BB4?style=flat-square&logo=php&logoColor=white) ![Livewire](https://img.shields.io/badge/Livewire-3-FB70A9?style=flat-square) ![SQLite](https://img.shields.io/badge/SQLite-production-003B57?style=flat-square&logo=sqlite&logoColor=white)

<br /><br />

**Part of the [InfoDot Ecosystem](https://github.com/sakhileb/InfoDot)** &nbsp;·&nbsp; `pulse.infodot.app`

</div>

---

## What is Dot.Pulse?

Dot.Pulse is the business-social and marketplace platform of the Dot ecosystem. People and businesses say what they need, offer or hire for; Pulse matches them and states the reason each match fits; they talk on Lines, mark the outcome together, and review each other. It is not a general social network and it never lets a business message a person it has not been introduced to.

## What it does today

- **The Floor:** a feed of beats (needs, offers, roles, posts, events) ordered by why they fit you, with four modes (Trade, Work, Local, Learn). Every row says why it is there.
- **Needs, offers and roles:** people and business pages publish them; the rules check each before it goes live, and a person decides what they hold.
- **Lines:** a request with a card, then a conversation. Strangers spend a small knock budget, pages can open doors, and either side can mute, block or report.
- **Outcomes and reviews:** both sides confirm what a line came to; reviews open once both have written one, with a ring check for repeated pairs.
- **Business pages:** a team with roles, verification steps, listings and an offer list.
- **Communities, posts and comments:** public and private, with reactions, follows and hashtags.
- **Notifications and email:** in-app by category, email instant, daily or weekly, quiet hours, and an optional daily summary. Safety messages always reach you.
- **Moderation and operations:** a held-post and listing queue, reports, a platform moderator desk and an operator dashboard.
- **Privacy:** export your data, erase your account (what other people hold is kept, minus your name), and a consent ledger. See [docs/privacy-and-moderation.md](docs/privacy-and-moderation.md).
- **Realtime:** Laravel Reverb nudges open pages to refresh; every channel is private.

## Who can see what

Dot.Pulse is one global network, deliberately. Tenancy is not a feature here.

| Thing | Who can see it |
|---|---|
| Profiles, follower counts, the people directory | Every signed-in user |
| Public community, its posts, comments | Every signed-in user |
| Posts with no community | Every signed-in user |
| Private community: name, industry, member count | Every signed-in user (in the directory, so they can ask to join) |
| Private community: page, description, posts, comments, hashtags | Its members (and its creator) only; everyone else gets a 404 |
| A post that is pending, held or removed | Its author and the moderators responsible for it |
| Moderation queue and reports | Platform moderators (everything) and a community's own moderators (that community) |
| Who reported something | Nobody on the platform; reporter ids are stored but never shown or notified |

`team_id` on posts and communities is informational (the author's current team, when they have one). It grants no access and nothing is filtered by team. A user with no team can post.

Nothing is anonymous to the database administrator. Private means private from other users, not encrypted at rest.

## The Floor: shell and component kit (R-41)

The interface is "The Floor" (`DESIGN.md`): cobalt masthead, a rail of verbs (Floor, Trade, Work, Lines, You) and a Compose button, a 680 px column of beats, and a context column from 1200 px. Tokens live in `resources/css/pulse/tokens.css` (light, dark by `prefers-color-scheme`, `html[data-theme]` override, `?theme=light|dark` for previews); Roboto (shared dot-ui, `public/dot-ui/fonts/roboto/`) and JetBrains Mono (readouts, `public/fonts/`) are self-hosted. Tailwind 3 stays for the Jetstream screens; the new system is plain CSS under `resources/css/pulse/`.

| Breakpoint | Layout |
|---|---|
| 1200 px and up | Rail 232, floor 680, context 320, masthead 64. |
| 860 to 1199 px | Rail and floor; the context column becomes a drawer (button in the masthead). |
| under 860 px | Bottom bar of the same five verbs, floating Compose, full-width floor with 16 px gutters, mode dial on its own row. |

Layouts: `<x-app-layout title="..." width="wide|floor" :dial="...">` (slots `header`, `context`), `<x-guest-layout>`, `<x-public-layout>`. Links to screens that are not built yet go through `pulse_route('name')`, which answers `#` for an unregistered route. The shell polls `GET /api/pulse/pulse-check` every 30 s while the page is visible to fill the Lines and notification badges, and stays silent on 404 or errors.

The kit is `resources/views/components/pulse/*` (each file documents its props at the top). Open `/dev/kit` (local and testing only) for every component, `/dev/floor` for a Floor-shaped page built only from the kit. `resources/css/pulse/legacy.css` maps the pre-R-41 `.dot-*` classes onto the tokens until the old screens are rebuilt; do not use it in new screens.

Tests: `tests/Feature/Pulse/ResponsiveShellTest.php` (shell markup contract on the real routes) and `tests/Feature/Pulse/KitComponentsTest.php` (every component renders; the meter draws only from real reasons; copy has no em or en dashes).

**Adding a wide table:** wrap it in `<div class="table-scroll">` so the table scrolls inside its own box instead of the page.

## Tech stack

| Layer | Technology |
|---|---|
| Framework | Laravel 13 (see `composer.json`) |
| Language | PHP 8.3+ |
| Frontend | Livewire 3 · Alpine.js · Vite; plain CSS under `resources/css/pulse/` (Tailwind only for the Jetstream screens) |
| Database | SQLite in production (WAL, immediate transactions, 5 s busy timeout; the host engine is still to be confirmed by the owner), PostgreSQL in CI; the app creates its own `users` table, sharing a database with other apps is a deployment choice, not something the code enforces |
| Realtime | Laravel Reverb, private channels only |
| Auth | Jetstream/Fortify sessions; sign-in through InfoDot via `/auth/ecosystem` (signed redeem, see [Ecosystem](#ecosystem)) |
| AI | Anthropic Messages API for the moderation first pass; model from `ANTHROPIC_MODEL` |
| Queue | Laravel queue (`database` by default); **a worker is required**, see below |

Not used, despite older versions of this file: Meilisearch / Laravel Scout (the package is installed but nothing is searchable through it; community search is SQL `LIKE`), Horizon, Redis, S3 or any file upload.

## Quick start

```bash
git clone https://github.com/sakhilebhayi/Dot.Pulse.git
cd Dot.Pulse
cp .env.example .env
composer install
npm install && npm run build
php artisan key:generate
php artisan migrate
php artisan serve
```

In a second and third terminal (or under a process manager in production):

```bash
php artisan queue:work          # runs the automated moderation check on new posts
php artisan schedule:work       # (or a cron running schedule:run every minute)
php artisan reverb:start        # realtime
```

**Without a queue worker nothing is published**: new posts wait in "pending", and after 15 minutes the scheduled `pulse:sweep-pending` moves them to the human moderation queue. That is deliberate (the system fails closed), but it means a deploy needs a worker. Likewise without `ANTHROPIC_API_KEY` every post is held for a human.

### Configuration

| Variable | Default | |
|---|---|---|
| `ANTHROPIC_API_KEY` | empty | Empty means every post is held for human review |
| `ANTHROPIC_MODEL` | `claude-sonnet-4-6` | |
| `ANTHROPIC_TIMEOUT` | `10` | seconds per call |
| `PULSE_EDIT_WINDOW_MINUTES` | `30` | `0` switches editing off |
| `PULSE_LIMIT_POST` / `_COMMENT` / `_REACT` / `_REPORT` / `_JOIN_REQUEST` | 20 / 30 / 60 / 10 / 10 | per user per minute; `0` removes a limit |
| `PULSE_JOIN_REQUEST_COOLDOWN_DAYS` | `7` | after a denied request |
| `INFODOT_SERVICE_SECRET` | empty | Must equal `ECOSYSTEM_SECRET_PULSE` in InfoDot. Empty means InfoDot sign-in is off (only a token already in this database is accepted) |
| `INFODOT_PLATFORM_KEY` | `pulse` | This platform's key in InfoDot |
| `INFODOT_REDEEM_URL` | `https://infodot.co.za/api/ecosystem/redeem` | |
| `INFODOT_REDEEM_TIMEOUT` | `5` | seconds |
| `INFODOT_PROVISION_USERS` | `true` | `false` stops InfoDot creating accounts here; people who already have one still sign in |
| `ANALYTICS_INGEST_URL` | empty | Full Dot.Analytics URL, ending `/api/ingest/snapshots`. Empty means nothing is published |
| `ANALYTICS_INGEST_SECRET` | empty | Same value as `ANALYTICS_INGEST_SECRET_PULSE` in Dot.Analytics. Empty means nothing is published |
| `ANALYTICS_PLATFORM_KEY` | `pulse` | This platform's key in Dot.Analytics' metric catalogue |
| `ANALYTICS_COMPANY_UUID` | empty | InfoDot company uuid the platform-wide numbers are filed under. Empty means nothing is published |

### Operations

```bash
php artisan pulse:recount --dry-run   # exits 1 if any counter has drifted
php artisan pulse:recount             # repair members / reactions / comments / hashtag counters
php artisan pulse:sweep-pending       # hold posts stuck in "pending" for a human
php artisan pulse:publish-metrics --dry-run   # print the Dot.Analytics snapshot; sends and queues nothing
php artisan infodot:link-team {team} {uuid} --promote   # link an existing team to its InfoDot company
```

### Tests

```bash
DB_CONNECTION=sqlite DB_DATABASE=:memory: ./vendor/bin/phpunit
```

The suite also passes on PostgreSQL 16.

## Ecosystem

Dot.Pulse is one of the apps in the InfoDot ecosystem.

### Signing in through InfoDot

`GET /auth/ecosystem?token=...` is the sign-in hand-off from the InfoDot hub. Each Dot app has its own database, so Pulse does not look the token up locally: it sends it to InfoDot's redeem endpoint with `Authorization: Bearer INFODOT_SERVICE_SECRET` and `{token, platform: "pulse"}`, and InfoDot answers with the person and their companies.

- The email must be verified by InfoDot (exactly `true`), otherwise the sign-in is refused.
- A person with no account here gets one, in the same state as a self-registered user: random password nobody knows, a personal team, and a `PulseProfile` (role `customer`) so they can post at once. An existing account is matched by email; an unverified local one is adopted and its password replaced.
- Platform roles (`moderator`, `admin` on `PulseProfile`) are never read from InfoDot and never granted by sign-in. An existing moderator keeps theirs.
- InfoDot's companies are synced to Jetstream teams on every sign-in (`teams.infodot_team_uuid`): owners/admins create a company here, members are attached to it, and a company InfoDot stops listing is detached at the next sign-in. Pulse stays one global network: teams are not a visibility boundary.
- InfoDot unreachable or erroring gives 503 (try again); a refused token gives 403. The route is throttled to 10 requests a minute and the session id is regenerated at sign-in. A `redirect` is honoured only if it is a path on this app.
- A token already in this database (shared-database setups) is still accepted first and spent.

Deploying it needs both ends set:

1. In InfoDot: `ECOSYSTEM_SECRET_PULSE` set, and Pulse marked live (InfoDot refuses to redeem for a platform that is not live).
2. Here: `INFODOT_SERVICE_SECRET` (the same value), `INFODOT_PLATFORM_KEY=pulse`, then `php artisan migrate`.
3. For teams that already exist here, link each to its company so sign-in reuses it instead of creating a second one: `php artisan infodot:link-team {team} {uuid} --promote` (`--promote` turns a personal team into the company).

### Publishing metrics to Dot.Analytics

Once a day Pulse queues one signed, aggregate-only snapshot for Dot.Analytics (`php artisan pulse:publish-metrics`, scheduled daily at 00:10 UTC).

**These numbers describe the platform, not a customer company.** Pulse is one global social network by owner decision: posts, comments and reactions belong to people, not to companies or teams. So the snapshot is a platform-wide aggregate, filed under one InfoDot company that you name in `ANALYTICS_COMPANY_UUID` (the operator's own company). It is not split per team, and no team or customer is ever described by it.

What is sent (exactly these keys, all whole numbers, nothing else):

| Key | Meaning |
|---|---|
| `posts_7d` | Posts published in the last 7 days. Held, pending, draft, removed and deleted posts are not counted |
| `active_users_7d` | Distinct people who published a post, wrote a comment or reacted in the last 7 days, on live content only (a published, non-deleted post; a non-deleted comment) |
| `held_posts` | Posts held for human review right now (status `flagged`) |

The body is `{platform, company_uuid, taken_at, period: "day", metrics: {...}}`. `taken_at` is the start of the UTC day, so a retry or a second run the same day is an idempotent replay at Dot.Analytics. Windows are the 7 x 24 hours up to the moment the command runs, on the UTC clock. **No names, emails, titles, bodies or any row data are sent**, and posts in private communities are counted in the totals but never described.

Nothing is sent until **all three** of `ANALYTICS_INGEST_URL`, `ANALYTICS_INGEST_SECRET` and `ANALYTICS_COMPANY_UUID` are set. The secret must be the same value as `ANALYTICS_INGEST_SECRET_PULSE` in Dot.Analytics' `.env`. Requests are signed with `X-InfoDot-Timestamp` and `X-InfoDot-Signature: sha256=` + HMAC-SHA256 of `"{timestamp}.{raw body}"`, computed at send time.

It cannot hurt Pulse: the send is a queued job (5 second timeout, 3 tries with backoff) that never throws, and a circuit breaker leaves Dot.Analytics alone for 5 minutes after 3 failed deliveries in a row. A Dot.Analytics outage or a wrong setting only means the day's snapshot is not delivered.

To run it you need the scheduler (`* * * * * php artisan schedule:run`) and a queue worker (`php artisan queue:work`). Check what would be sent with `php artisan pulse:publish-metrics --dry-run`; it prints the payload and sends nothing.

## License

MIT © [SK Digital / BluPin Incorporated](https://github.com/sakhileb)
