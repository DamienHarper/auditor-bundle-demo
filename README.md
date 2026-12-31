# auditor-bundle Demo

A demo application showcasing **[damienharper/auditor-bundle](https://github.com/DamienHarper/auditor-bundle) v8** with Symfony 8.2, running the 5.4 / 2.4 / 8.5 releases of the auditor family. It is the Symfony counterpart of
[auditor-laravel-demo](https://github.com/DamienHarper/auditor-laravel-demo).

## Stack

- PHP 8.4+ (with `ext-intl` and `ext-sodium`) / Symfony 8.2
- Doctrine ORM 3.8+ / DBAL 4.6+
- auditor `^5.4`, auditor-doctrine-provider `^2.4`, auditor-bundle `^8.5`, auditor-mcp `^1.2`
- `symfony/ux-twig-component` for the `<twig:DhAuditor:History>` component
- SQLite (single file)

## Quick Start

```bash
composer install
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console audit:schema:update --force
php bin/console app:fixtures:load --no-interaction
symfony server:start
```

The audit tables (and the `audit_root` index of the audit roots) are managed by `audit:schema:update`, not by the
Doctrine migrations.

Sign in with one of the demo users (password: `password`) to read the audit trail:

| User | Email | Sees |
|------|-------|------|
| Admin | `admin@blog.com` | histories, last changes, `/history` and the viewer, with the technical details of the actions; reverts an action; acts as another user; MCP |
| Editor | `editor@blog.com` | histories, last changes, `/history` and the viewer; MCP |
| Viewer | `viewer@blog.com` | histories, last changes, `/history` and the viewer |

The blog itself is open to guests, whose changes are recorded without a user.

To see how the viewer reads large audit tables, add comments by batches (one action per batch):

```bash
php bin/console app:audit:volume 100000
```

If a change does not show up in the audit trail, `php bin/console audit:doctor` checks the setup and says what is wrong.

### Upgrading an existing demo database

From the 8.3 demo, there is no schema change. Reload the fixtures to get the actions of the assistant and of the bulk
update.

From audit schema v1 (auditor-bundle 7.x):

```bash
php bin/console audit:schema:migrate --force --convert-all
php bin/console audit:schema:update --force
php bin/console audit:roots:rebuild
```

From the 8.2 demo, `audit:schema:update --force` adds the `hash` columns and the tables of the integrity
(`audit_chain`, `audit_checkpoint`, `audit_verification`). Reload the fixtures to chain and seal the entries, or keep
them and chain them where they are:

```bash
php bin/console audit:schema:update --force
touch var/audit-checkpoints.ndjson                              # the anchored copy, created empty once
php bin/console audit:integrity:adopt
php bin/console audit:checkpoint
php bin/console audit:verify --anchor=var/audit-checkpoints.ndjson
```

From an earlier 8.x-dev demo, `audit:schema:update --force` adds the `audit_root` table; reload the fixtures (or run
`audit:roots:rebuild`) to index the existing entries under their roots.

## What the demo shows

| Feature | Where |
|---|---|
| **Audit roots**: `#[AuditRoot('author')]` on `Post`, `#[AuditRoot('post')]` and `#[AuditRoot('post.author')]` on `Comment` | The history of a post includes its comments; the history of an author includes their posts and the comments on them |
| **`<twig:DhAuditor:History>`**: the history of an object in the pages of the application, told as phrases | `/posts/{id}`, `/authors/{id}` |
| **Last change of a field**: `dh_auditor_last_changes()`, `dh_auditor_field_label()` | "Last changes" card of `/posts/{id}` and `/authors/{id}` |
| **Phrases and labels**: `translations/dh_auditor_fields+intl-icu.en.yaml`, `translations/dh_auditor_history+intl-icu.en.yaml` | "moved “…” from Published to Archived", "tagged “…” with php and symfony", "Summary" for `excerpt` |
| **Enum values**: `Post::$status` is a `PostStatus` enum implementing `TranslatableInterface` | Its label in the phrases ("Draft → Published") and the "status" icon |
| **`#[DiffLabel]`**: `App\Audit\TagColorLabelResolver` on `Tag::$color` | "changed Colour: Violet → Purple" instead of hex codes |
| **`entity_label_resolver`**: `App\Audit\EntityLabelResolver` | A comment is labelled "Jane Doe’s comment" in the diffs |
| **Blame context**: `BlameContextStack::run(new BlameContext('import', …))` in the fixtures; the automatic `console` context of commands | "via import · Import batch #1" / "via console · app:fixtures:load" badges |
| **Snapshot**: tags created with auditing disabled, then `Snapshotter` (what `audit:snapshot` runs) | "recorded the initial state of 15 tags" in `/audit/App-Entity-Tag` |
| **Custom journal**: the audit tables merged into a `RootQuery` (`fetchTransactions()`, cursor pagination), `HistoryGrouper::byTransaction()` and the `HistoryRows` of the viewer | `/history`: one line per transaction across the four audit tables, filtered by entity, with export links |
| **Access log**: `viewer.access_log`, channel `auditor` of `config/packages/monolog.yaml` | Who read or exported the audit trail, in `var/log/auditor-*.log` |
| **Anonymized IPs**: `anonymize_ip` in `dh_auditor.yaml` | `127.0.0.0` in the technical details of an action and in the access log |
| **Testing**: `DH\AuditorBundle\Test\AuditAssertionsTrait` (`assertAuditCount()`, `assertAuditFieldChanged()`, `getAuditEntries()`) | `tests/` |
| **Filters on what an entry records** (auditor 5.2): origin, made by a guest or while acting as another user, value set, route (`App\Audit\JournalFilters`: filters of the Doctrine reader) | `/history?origin=console`, `?who=anonymous`, `?who=impersonated`, `?field=status&value=archived`, `?route=app_post_edit` |
| **Counts** (auditor 5.2): `AuditStatisticsInterface::count()` and `countActionsByDay()` on the same filters, as `EntryCriteria` | "Activity of the last 30 days" card of `/history` |
| **Impersonation**: `switch_user` for the admin ("Act as Editor"); the impersonator is recorded in the blame | "Acting as Editor User" in the navigation bar, the impersonator in the technical details |
| **Extra data**: `extra_data_provider: dh_auditor.extra_data_provider`: the route of the request | `{"route": "app_post_edit"}` in the technical details of an action |
| **`#[Mask]`**: `Author::$email`: the change is recorded, not the addresses | "changed Email" with `***` in the diffs |
| **MCP server** (auditor-bundle 8.2, auditor-mcp): `dh_auditor.mcp`: `audit:mcp` (stdio) and `/audit/mcp` (HTTP, tokens of `app:mcp-token`) | An AI assistant answers "who archived this post?" from the audit trail, see [AI assistants](#ai-assistants-mcp) |
| **Verifiable integrity** (auditor 5.3): `integrity` in `dh_auditor.yaml`: every audit table is a hash chain, sealed by signed checkpoints copied to `var/audit-checkpoints.ndjson`; `app:fixtures:load` seals and verifies the tables, `app:audit:tamper` changes an entry | The "Integrity" section of `/audit`, the panel of `/audit/App-Entity-Post`, the "Sealed" mark of the actions; see [Verifiable integrity](#verifiable-integrity) |
| **Read access**: `roles: { view: [ROLE_USER] }` on every entity in `dh_auditor.yaml`, `dh_auditor_is_viewable()` in the templates | The post and author pages are public; their history and last changes are shown to signed-in users only |
| **AI agents** (auditor 5.4): `BlameContext::agent()` in `App\Assistant\EditorialAssistant`, a fake agent: a script that calls no AI model | "Ask the assistant to publish" on a draft post, `/history?origin=agent`; see [AI agents and reverts](#ai-agents-and-reverts) |
| **Revert of an action** (auditor-bundle 8.5): `viewer.revert_role: ROLE_ADMIN` | "Revert…" on `/audit/transaction/{id}`, as the admin; `audit:revert` |
| **Direct queries** (auditor-bundle 8.5): `direct_queries: audit` on `Post`; `PostRepository::archivePublishedOf()` is one DQL `UPDATE`, outside of a flush | "Archive the published posts" on `/authors/{id}`: one entry per post, with the `SQL` badge |
| **Diagnostic** (auditor-bundle 8.5): `audit:doctor`, and the "Auditor" panel of the Symfony profiler | `php bin/console audit:doctor User` tells why `User` is not audited; the panel lists the changes of a request and why some are not audited |

## AI agents and reverts

> **The assistant of this demo is fake.** `App\Assistant\EditorialAssistant` is a plain PHP script: it calls no AI model
> and needs no API key. The summary it writes is the beginning of the post. Only the way its changes are recorded is
> real, and it is what an actual agent leaves in the audit trail.

It finishes draft posts with two tools, `write_summaries` and `publish_posts`. Each tool call is one action of the audit
trail, attributed to the agent on behalf of the signed-in user, and both carry the same run identifier. An application
that uses Symfony AI needs no such code: auditor-bundle opens the same context around the tools of its agents.

As the admin, open one of these actions in the viewer and press "Revert…": the page shows what would be put back, and
writes nothing until you confirm. The fixtures hold a run on five posts, which one command reverts as a whole:

```bash
php bin/console audit:revert --agent-run=0197c1f0-6f0e-7b1c-9a52-3f1f7f0f4a11 --dry-run   # what would be done
php bin/console audit:revert --agent-run=0197c1f0-6f0e-7b1c-9a52-3f1f7f0f4a11
```

A revert is audited as any other change, so it can be reverted too. When a value was changed since the action, the
revert is refused, unless you choose to skip that value or to overwrite it (`--conflict`).

## Verifiable integrity

Every audit table of the demo is chained: each entry carries the hash of the one before it, written in the
transaction of the change. `app:fixtures:load` then seals each table (`audit:checkpoint`: a checkpoint of its last
entry, signed with the demo key of `.env.dev`, and appended to `var/audit-checkpoints.ndjson`) and verifies it
(`audit:verify --anchor=var/audit-checkpoints.ndjson`), which records the result. The viewer shows that record: the "Integrity" section of `/audit`,
the panel above the actions of each entity, and the "Sealed" mark of the actions the seal covers. Nothing is verified
when a page loads.

To see a change found:

```bash
php bin/console app:audit:tamper     # rewrites the author of an entry of post_audit in SQL
php bin/console audit:verify --anchor=var/audit-checkpoints.ndjson   # "modified_entry", exit code 1, recorded: /audit shows it
php bin/console app:fixtures:load    # starts over
```

The demo key is public: generate your own with `audit:integrity:keygen` and put it in `.env.dev.local` (`.env.dev`
overrides `.env.local` and the vault), then reload the fixtures, or add the public key of the demo key to `verify_keys`
to keep the checkpoints it signed valid.
`dh_auditor.yaml` lists, commented out, the scheduled seals and verifications (Symfony Scheduler) and the RFC 3161
timestamps. See [Integrity](https://damienharper.github.io/auditor-docs/auditor-bundle/maintenance/integrity).

## URLs

| URL | Description |
|-----|-------------|
| `/` | Blog homepage: published posts |
| `/posts` | All posts with CRUD |
| `/posts/{id}` | Post, its history (post + comments) and the last change of its fields |
| `/authors` | Authors with CRUD |
| `/authors/{id}` | Author, their history (author + posts + comments) and the last change of their fields |
| `/tags` | Tags with CRUD |
| `/login` | Login (`admin@blog.com` / `password`) |
| `/history` | **Custom audit journal**: one action per transaction, told as a phrase (login required) |
| `/audit` | **Native auditor-bundle viewer** |
| `/audit/App-Entity-Post/{id}` | History of a post in the viewer |
| `/audit/transaction/{id}` | One action (ULID transaction) |
| `/audit/transaction/{id}/revert` | What reverting the action would write, then its confirmation (admin) |
| `/audit/user/{id}` | Per-user audit timeline |
| `/audit/App-Entity-Post/{id}/revisions` | Pick two revisions to compare |
| `/audit/export?format=csv\|json\|ndjson` | Audit export (`entity`, `id`, `blame_id`, `from`, `to`, `anonymize`) |
| `/audit/mcp` | **MCP endpoint** (Streamable HTTP, bearer token of `app:mcp-token`) |

## AI assistants (MCP)

The read-only MCP server of auditor-mcp lets an AI assistant (Claude Code, Claude Desktop, an IDE…) read the audit
trail, as a user of the demo: the `view` roles of the entities apply, `email` is never sent (`redacted_fields`), and it
cannot write anything.

**Locally (stdio).** `.mcp.json` declares the server for Claude Code, reading as the admin:

```bash
php bin/console audit:mcp --user=admin@blog.com
```

**Over HTTP.** Give a user a token, then point the client at `/audit/mcp`:

```bash
php bin/console app:mcp-token editor@blog.com
```

```json
{
    "mcpServers": {
        "auditor-demo": {
            "type": "http",
            "url": "http://127.0.0.1:8000/audit/mcp",
            "headers": { "Authorization": "Bearer <token>" }
        }
    }
}
```

The `audit_mcp` firewall of `config/packages/security.yaml` authenticates the token (`App\Security\McpTokenHandler`,
which finds the user by its SHA-256). Without a token the endpoint answers `401`, with the token of the viewer `403`
(`required_role: ROLE_EDITOR`).

Questions to try: "Who archived posts last?", "What did the import batch add?", "Which changes were made by guests?",
"What did the editorial assistant change?", "How many actions per day on the posts this month?", "What changed on author 3
between its creation and now?".

## Fixture Lots

`app:fixtures:load` loads 19 lots, each in its own transaction, so each is one action of the audit trail:

| Lot | Content | Audit Events |
|-----|---------|--------------|
| **0** | 15 tags created with auditing disabled, then snapshotted | `insert ×15` flagged as snapshot |
| **1** | 3 users (not audited), 15 authors | `insert ×15` |
| **2–3** | 60 draft posts | `insert ×60` |
| **4** | Main author on every post | `update`, `associate` |
| **5–6** | 2–4 tags per post | `associate` |
| **7–8** | ~200 comments | `insert` |
| **9** | ~100 comments imported in an `import` blame context | `insert`, `via: import` |
| **10** | 40 posts published, with a summary | `update ×40` |
| **11** | Author bios | `update ×15` |
| **12** | Co-authors, body revisions | `update`, `associate` |
| **13** | Title revisions | `update ×15` |
| **14** | Tags removed, comments deleted | `dissociate`, `remove` |
| **15** | 5 posts archived, a tag colour changed | `update ×6` |
| **16–17** | 5 drafts summarized, then published, by the editorial assistant (a script) for the editor | `update ×5` each, `via: agent` |
| **18** | The published posts of an author archived by one DQL `UPDATE` | `update ×3`, marked direct |

## Audited Entities

- `Author`: name, email (`#[Audit\Mask]`), bio
- `Post`: title, body, excerpt, status (`PostStatus` enum), author (ManyToOne), coauthor (ManyToOne), tags (ManyToMany); root: `author`
- `Comment`: body, authorName, post (ManyToOne); roots: `post`, `post.author`
- `Tag`: name, color (`#[DiffLabel]`)

`created_at` and `updated_at` fields are ignored from auditing via `#[Audit\Ignore]`.

`User` is **not audited** (no `#[Auditable]` attribute).

## Styling note

The pages need no front-end build: they use a plain stylesheet (`public/css/demo.css`) and script (`public/js/demo.js`),
the same as auditor-laravel-demo. The History component and the rows of `/history` are styled with the Tailwind classes
of the viewer: the pages that show them load `bundles/dhauditor/app.css`, the demo stylesheet declares the Tailwind
layer order and keeps its own utility classes in the `utilities` layer, and the theme switch also sets the `dark` class
the bundle templates follow and the theme of the viewer (same `dh_auditor_theme` key).

## Tests

```bash
bin/phpunit                                  # functional and page tests (SQLite file var/test.db)
vendor/bin/php-cs-fixer fix --dry-run --diff # code style
```

The tests assert what the audit trail records with the `AuditAssertionsTrait` of auditor-bundle; `tests/bootstrap.php`
creates the test database (migrations, then `audit:schema:update`) and each test starts from empty tables.
