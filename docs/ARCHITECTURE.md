# AIYA CMS architecture

AIYA CMS is a conventional WordPress plugin. It does not depend on an active theme and does not provide front-end templates.

## Companion shell theme

`themes/aiya-headless/` in this repository is the project's companion
placeholder shell theme (占位主题壳), versioned here as the sync source for
its runtime location `wp-content/themes/aiya-headless/`. It exists only so
direct hits on the WP host render a harmless document while the Astro
application serves the public frontend: it boots no framework, reads none
of this plugin's own data (custom fields, custom tables) and renders
identically with the plugin deactivated — its one guarded plugin-awareness
(injecting the `resource` CPT into the post-only listing queries — home
and the date/author archives — and rendering the taxonomies this plugin
registers, the resource family plus `page_category`, on the singular meta
line) keys on the `AIYA_CORE_VERSION` constant only; search and term
archives stay on native behavior (search runs post_type "any", term
archives scope themselves to the types carrying the taxonomy).
HeadlessModule owns the
headless trims around it. See that directory's README for the details;
keep the two copies byte-identical.

## Current foundation

```text
Plugin runtime
  -> module registry
  -> settings registry
       -> page schema
       -> field schema
       -> value normalizer
       -> WordPress admin adapter
       -> option storage adapter
  -> metadata storage adapters
```

The public registration seam is the `aiya_core_register` action, fired on `init` priority `0`, or `aiya_core()->settings()` before `admin_menu`.

```php
add_action('aiya_core_register', static function (Aiya\Core\Settings\Registry $settings): void {
    $settings->addPage([
        'slug' => 'site',
        'title' => 'Site settings',
        'fields' => [
            ['id' => 'site_name', 'type' => 'text', 'label' => 'Site name'],
            ['id' => 'logo', 'type' => 'media', 'label' => 'Logo'],
        ],
    ]);
});
```

Repeater children cover scalar and choice fields plus `media` (0.83.0) and `multicheck` (0.93.0, whose options are validated against their lazy source at save time). Nested repeaters and editor fields inside repeaters remain out until their Backbone lifecycle is modelled explicitly.

Two further field-schema facts. Non-persistent triggers: `action_checkbox` (0.125.0) posts under the dedicated `aiya_core_actions` namespace and fires the field's `action` hook when ticked — like `note`/`heading` it never stores a value. Per-type option filtering: a choice field backed by the `terms` source may declare `terms_by_type` (0.135.2) — a sibling radio field's id plus a value→taxonomy map; the renderer emits a `data-aiya-type-filter-*` contract and the behavior layer shows only the items of the taxonomy the row's radio selects, unticking hidden items on a change so the visible state is what a save stores (the home-section rows' category filter is the consumer).

## Lifecycle

The plugin owns a full lifecycle and can be activated normally from `wp-content/plugins/`:

- `register()` registers modules and hooks; idempotent. The settings registry is populated only when `init` fires, so on the activation request it is still empty.
- `boot()` runs on every request and delegates to `register()`.
- `activate()` records the `aiya_core_schema_version` option. Field defaults are applied lazily at read time, so no eager seeding is needed.
- `deactivate()` clears scheduled events; modules declare their cron hooks through the `aiya_core_scheduled_events` filter.
- `uninstall.php` never erases data silently. Deleting from the Plugins screen stops at a confirmation
  first: keep everything (the default, built for delete-and-reinstall updates) or erase the plugin's
  data along with the files. Off-screen uninstalls (WP-CLI, scripted calls) follow the standing answer:
  the `uninstall_purge` switch on the Uninstall page (default off = keep), force-overridden everywhere
  by `AIYA_CORE_UNINSTALL_PURGE === true` in wp-config.php. When purging, every option under the
  `aiya_core_` prefix, the plugin-owned tables, meta residue, transients and cron events are removed
  across all sites in multisite; uploaded media, the `aiya_thumbnail/` tree and the pic-bed pool stay.

Schema upgrades run through the `Runtime/SchemaVersionRunner` (in place since 0.8.0) when stored shapes change; migrations register through the `aiya_core_schema_migrations` filter, and a failure holds the stored version back so it retries on the next request.

## Data and API layer (contract first)

The Astro front end consumes a versioned HTTP API and never sees WordPress internals:

```text
Api/Rest/       controllers for the aiya/core/v1 namespace;
                validate parameters, call read services and presenters;
                never issue content/data queries themselves (identity
                lookups, write readbacks and viewer-preference reads
                excepted)
Api/Presenter/  the ONLY layer allowed to touch WP_Post / WP_Term /
                WP_Query results; maps them to DTOs; runs the_content
                filters here (content HTML is contract data)
Api/Contract/   pure value objects (PostSummary, PostDetail, Term,
                Author, Image, Tier, Comment, Notification, MenuItem,
                Pagination, Breadcrumb, ...) plus a contract version constant;
                zero WordPress dependency; TS types for the front end
                are generated from these shapes
Domain/Content/ read services (ContentQuery, CommentQuery,
                RelatedPostsQuery, …) wrapping WordPress
                queries; presenters and controllers call them
```

First-party REST namespaces announce themselves through the
`aiya_core_firstparty_rest_namespaces` filter (each controller adds its own
prefix in `registerRoutes()`); the headless REST gate
(`Infrastructure/Headless`) consumes that list when it trims `rest_endpoints`
and the namespace index. The seam is the extension point for future domains:
registering routes under a new namespace plus announcing it there is all a
new domain needs to stay reachable while `/wp/v2` stays gated.

List filters (`q` / `category` / `tag` / `sort`) reach `ContentQuery::list()`
as request params; the two term filters are comma-separated multi-selects.
Within a leg the operator is `IN` — two chosen tags answer the union of their
rows, and a type carrying several tag vocabularies (resource maps five) nests
them under one `OR`. Only across legs (category × tag, keyword × tag) does
WordPress' default `AND` narrow the set. Keyword runs are segmented by
`SearchSegmenter` before they become `IN` legs: pure-CJK runs are split
against the site's own term vocabulary (`SearchDictionary`, 0.133.0 — the
long-tail words a generic lexicon misses, cached twelve hours and dropped on
any term write) ahead of the generic bigram fallback; the vocabulary is
overridable through the `aiya_core_search_dictionary` filter.

## Projection convention

Every REST payload is built in exactly one of two places — controllers never
assemble DTOs inline:

- `Api/Presenter/*` owns the mapping of WP objects and domain rows into the
  contract (posts, comments, users, profiles, menus-of-record pages,
  notifications, smilies packs, file lists, the membership surface,
  uploads). If a projection is reused or converts dates, that is its home.
- A Domain service may construct Contract value objects when the DTO is the
  service's own natural product and no WP-object mapping is involved:
  `Domain/Blocks/ContentBlocks` emits the whole `/site` blocks group
  (`MenuItem`/`AdSlot`/`HomeSection`/`SiteBlocks`) — that payload is the
  service's product, not a mapping. Every other Contract construction is
  presenter work: `Domain/Media/CardThumbnailService` answers derivative
  facts as plain arrays and `PostPresenter` builds the `Image` from them
  (the file-generation metadata — alt/width/height — stays with the
  generator that owns the derived file, as plain data). `Api/Contract` is a
  zero-dependency leaf vocabulary, so this edge is not a layer crossing; the
  forbidden directions stay Domain → HTTP and Domain → Admin.

## Infrastructure packages (`packages/`)

Unit features that used to live in the legacy theme's `plugins/` directory become independent composer packages: `aiya/<slug>`, `type: library`, PSR-4 `Aiya\Infra\<Name>\`. Packages MUST NOT depend on aiya-core, call WordPress functions, or register hooks; a core-side adapter — a module under `src/Modules/`, or the owning domain's module for the payment packages — instantiates the package service, registers its settings into that feature's own settings page (the legacy shared add-ons page is deliberately not inherited), and wires it into the module system. The dependency arrow is one-directional: core -> package.

Package -> package is allowed (acyclic, undeclared in `require`) — `payment-afdian` -> `slug-toolkit` uses it. A port does **not** need one: what a remote backend is packaged for is its **request exit** (HTTP, protocol, error categories), not the site's vocabulary. `aiya/openlist` is exactly that — `Client` + `Gateway` answering rows as plain arrays and failures as its own `Error` — while the vocabulary (`Entry`, `Failure`, the `Adapter` contract) lives in core, where the domain and every adapter can reach it without a package depending back on core. Core consumes backends only through `Domain/FileServe/AdapterRegistry`, so it names none of them.

Loading: packages ship in-tree and are **not** composer-installed — there is no path repository, no `vendor/aiya`, and nothing of theirs in Composer's autoload map. `Runtime\Packages` reads each package's own `composer.json` (`autoload.psr-4`, `Aiya\Infra\` prefixes only) lazily, the first time an `Aiya\Infra\*` class is requested, and the autoloader in `aiya-core.php` serves the file; `tests/bootstrap.php` mirrors that pair. A package's manifest therefore stays its own description, and the consequences of adding one are explicit: drop the directory in, and declare its third-party dependencies in the **root** `composer.json` (packages keep no vendor/ of their own). PHPStan fully analyses seven packages' src/ (gofile-api, image-processor, openlist, opencc-convert, payment-epay, payment-afdian, telegram-api); everything else is symbol-scanned (`scanDirectories`) but not analysed — including slug-toolkit and typesetting, which are wired (SlugModule / TypographyModule consume them) but kept out of the analyse set for their small, stable APIs.

The opencc-convert package is consumed by `Api/Rest/ScriptVariant` — the API
layer owns the package's adapter here rather than `src/Modules/`, because the
package's only concern is the contract's outbound text (the exit filter runs on
`rest_post_dispatch` after the envelope, converting string leaves for
Traditional-variant viewers of `aiya/core/v1` only).

## Zero-routing rule and reference markers

The back end never bakes front-end paths into any output — JSON payloads,
rich-text HTML and template-part markup carry *semantic references*
(kind + handle) only, and every route template lives in the front end.
Verified surfaces: `PostSummary` carries no `url` field (the field went
with the zero-routing batch — the front end builds routes from `type` +
`slug`), threads carry no self-page field at all, and the related-post
card emits `data-aiya-ref` markers instead of anchors.

The marker vocabulary (compliant tags + `data-aiya-*` attributes; no
`href` — unresolved environments degrade to readable, inert text; the
front end's ref-resolution pass turns them into real anchors during SSR
or after the client-side sanitizer):

| kind | attributes | front-end route |
|---|---|---|
| post | type, slug | /posts\|pages\|resources/{slug}/ |
| user | nicename | /profile/{nicename}/ |
| term | taxonomy, slug | /categories/{slug}/ |
| search | q | /search/{q}/ |
| comment | post, comment | post route + #comment-{id} |
| thread | id | no self page — the front end decides the presentation (inline expansion) |

Exempt surfaces (deliberate): the FrontendDomain origin consumers
(password-reset links, admin-bar shortcut, gate redirects), the wp-login
gate's own URL, the muted core mails, and admin-authored link content
(navigation repeater, ad slots, beian links — the operator knows the
front end when configuring them).

Status: the post card and breadcrumbs are converted, @mentions are
live on the comment and community surfaces (marker form, `data-aiya-ref
="user"`), and the `[ref]` template-part shortcode (2026-10-03, replacing
`[post_id]`) emits every kind of the vocabulary above inside body HTML —
so term / search / comment markers have their usage surfaces through it.

## Admin surfaces and the domain boundary (1.0.0 rulings)

Three layering rulings settled with the 1.0.0 review batches:

- **Page classes live in `src/Admin/`** — every `*Page.php` (settings-like
  screens, tool screens, audit screens) is an Admin class, whichever
  domain's data it serves. A domain *module* may still act as the
  assembler that instantiates and registers its pages (the DevTools
  module is the precedent): the boundary that matters is the class
  placement and its `Aiya\Core\Admin` namespace, not which module wires it.
- **HTTP transport knowledge stops at the infrastructure edge** — the
  visitor fingerprint (`Infrastructure/Http/VisitorFingerprint`) is
  resolved from the superglobals at the REST boundary and passed into
  the engagement domain as a plain string; the presenter layer may also
  resolve it (per-viewer cache keys on the projection path); domain
  services never read `$_SERVER` nor depend on the HTTP layer.
- **Account writes route through the domain** —
  `Domain/Identity/AccountService` owns the email-change re-auth gate,
  the revoke-sessions-before-the-password-moves ordering, and
  registration with server-minted UUID login names. Controllers collect
  and validate parameters, then orchestrate; a second writer (CLI, admin)
  must walk the same service.
- **Account deletion is an application workflow** — Identity owns the
  request marker, recovery and scheduling. `Runtime/AccountDeletionExecutor`
  owns the lock, transaction and final WordPress user deletion; `Plugin`
  assembles its ordered cleanup callbacks. Each domain exposes its own
  cleanup operation and owns its SQL, with a false result stopping the
  workflow and rolling back. Content owns comment anonymization, Discussion
  owns thread reassignment and reply/like recounting, and Mail subscribes
  to `aiya_core_account_deletion_requested` for the request notice.

## Error handling conventions

- **REST layer** (`Api/Rest/`): every failure is a `WP_Error` with an
  `aiya_*` code and an explicit `['status' => …]`; the envelope turns it
  into the JSON error shape. Status mapping: 400 client input, 401
  unauthenticated, 403 forbidden, 404 missing, 409 conflict, 500 plugin/db
  failure, 502 upstream unavailable. An uncaught `RuntimeException` from
  the domain would escape as a bare 500, so REST callbacks catch
  exceptions at the boundary and convert them (see
  `AuthController::sessionResponse`).
- **Domain layer**: returns `WP_Error` for caller-actionable failures;
  throws `RuntimeException` only when continuing is meaningless (e.g. a
  token write failed). Metrics and denormalized counters may degrade
  silently; anything that breaks a business or security invariant must be
  reportable (return values, logs) — e.g. `TokenStore::revokeAll()`
  returns `bool`, gateway callbacks answer "fail" so the platform retries.
- **Admin pages**: capability check + `wp_die`, nonce via
  `check_admin_referer`, outcome via flash redirect; a domain `WP_Error`
  is logged (`error_log` with the `aiya-core` prefix) before collapsing
  into the generic flash so operators can diagnose.
- **Tolerated silence** (declared, not accidental): logout token
  revocation, webhook debug log writes, best-effort avatar file cleanup.

## Contract v1 freeze

The `aiya/core/v1` wire shapes are frozen as of 0.36.0 (snapshot
baseline: `front-station/src/lib/core/contracts.snapshot.v1.json`).
Only additive evolution is allowed — new fields, new endpoints, filling
reserved fields. Breaking changes require a new namespace or an
explicit contract-version policy. Enforcement: the front-end vitest
suite asserts the living snapshot against the v1 baseline.

2026-09-13 amendment (pre-launch re-baseline, owner decision): the
Discussion contract was reshaped in place — the three-value `type`
became customizable boards (`board` object) and `status` collapsed to
two values — and `PostSummary` gained `badges` while `PostDetail` gained
`locked` (password gate). The living snapshot and the front-end zod
schemas moved together; the v1 baseline file records the frozen 0.36.0
state for reference. Update
endpoints deliberately accept the WP `EDITABLE` verb set
(POST/PUT/PATCH) — core convention, not accidental redundancy.

2026-09-24 amendment (0.93.0, owner decision): `CarouselSlide` left the
contract and `HomeSection` took its place — `SiteBlocks.carousel`
became `sections`, carrying query templates (type / categories / count /
optional "more" target) that the front end resolves against the public
list reads; `Tier` gained `cycles` and `description`. The snapshot and
the front-end zod schemas moved together.

2026-10-04 amendment (snapshot sync semantics): the living snapshot and
the frozen baseline compare as **JSON semantic equality** — deep
equality of the parsed values. Key order, whitespace and the POT-era
ordering of `WIRE_SHAPES` entries do not matter; field presence, value
shapes and literal strings do. A byte-identical diff is neither
required nor expected across generators.

## HTTP surface policy (CORS and caching)

- **Bearer authentication**: runs on `rest_authentication_errors` after
  WordPress has resolved `rest_route`, before cookie nonce validation.
  Only an exact allowed namespace root or its descendants can establish
  the bearer identity; raw URL/query hints never widen that scope.
  Established identities emit `set_current_user`, which Operations observes
  for activity tracking. Revocation checks both DELETE execution and the
  cache-generation update before reporting success.
- **CORS**: WordPress core's permissive origin echo is removed; contract
  routes emit CORS headers only for origins on the Optimization page's
  allowlist (`rest_allowed_origins` / `aiya_core_rest_allowed_origins`
  filter). No credentials — the bearer token travels in the Authorization
  header. The core removal must re-hook on `rest_api_init` at priority 20
  because core re-adds its filter there at 10 on every request.
- **Caching**: tiered on the contract namespace only — shell reads
  max-age=300, lists 60, other public GETs revalidate-only, session reads
  and all writes no-store. ETags hash the envelope's `data` portion only;
  `requestId` is per-request and never part of the hash. The front end is
  the cache consumer (honoring headers lands with the Astro wiring batch).

## Direction of dependencies

- Admin code may depend on Settings schema.
- WordPress storage adapters may depend on WordPress functions.
- Schema and normalization must not depend on admin HTML.
- Content domains must not depend on Admin, Api, or HTTP transports.
- `Api/Contract/` depends on nothing; `Api/Presenter/` is the only WordPress-data touch point; `Api/Rest/` only orchestrates.
- `contentHtml` is a **public, shared-cacheable payload**, so only viewer-independent markup may ride inside it (bodies, rendered parts, the related-post card). Anything that would differ per viewer — a gated body, a per-user permission flag — belongs in a per-viewer field served `no-store`, or nowhere (the legacy `sponsor_ship` part was dropped for exactly this reason). Newly registered shortcodes enter the community-thread body's execution surface automatically (`do_shortcode` semantics), so every new expandable shortcode must be designed to this public-cached-HTML standard from day one: viewer-independent output, every attribute escaped. The poll (0.139.0) is the standard's first interactive application: the `[poll]` part renders a bare `<aiya-poll data-poll-id>` marker inside the scope-cached body, and the tally plus the viewer's ballot travel only through the `GET/POST /polls/{id}(/vote)` endpoints — never the body HTML.
- `Domain/Shared` is the plugin's zero-dependency vocabulary layer: `PublicType`/`PublicTypes` (the public-type registry every reader resolves types through), `FrontendDomain` (the front-end origin normalizer), `FrontendLocales` (the front-end locale whitelist) and `ReadingTime` (the pure reading-time estimate). Several domains need exactly these, so they live nowhere else; the layer depends on nothing and must never grow a dependency.
- `Domain/Identity` is the account layer and may be consulted by other domains for account-level facts: the credit ledger, the membership gates and the integrations ticket flow all ask `UserBan` before acting (the account disable switch), the NSFW filter asks `ShowNsfw`, and the REST layer's namespace-wide write gate (`Api/Rest/BanGate`) plus `AuthController::login` consult `UserBan` so "disabled" means the same thing for every write route, including ones added later — reads and sign-out stay open. It is a leaf — its only outbound edge is `Domain/Shared` — so this edge never runs backwards.
- `Domain/Operations` is a **read-only reporting consumer**: it reads the credit, membership and payment fact tables and writes nothing but its own two counter tables plus one internal bookkeeping option (the daily expiry scan's dedupe watermark, `aiya_core_stats_expiry_watermark` — operational state, not a settings value). Monthly reporting needs figures the ledger has already pruned, so the durable copy is the point; the alternative — hosting revenue and membership aggregation inside the domains that own those tables — would put reporting queries into domains nothing else asks them of. The write direction stays one-way: the ledger publishes `aiya_core_credit_granted` / `aiya_core_credit_spent`, and no accounting path depends on who listens.
- Cross-domain fact consumption is one-way and reader-shaped: FileServe applies Content's visibility gate to its downloads and spends through the credit ledger (the ledger only bookkeeps); Membership mints its cycle grants through the ledger. No accounting or content path depends on any of these consumers.
- `Domain/Payment` owns the gateway seam, the money log (`aiya_payment_orders`), the callback routes' transport and the checkout sweep; its settle chains call Membership's `EntitlementService::activateFromPayment()` — a one-way Payment → Membership edge, because settlement must complete synchronously inside the gateway callback (the fail/retry answer depends on the activation outcome, so an event hop would strand the platform's retry semantics). The only remaining read of the membership tier list from this domain is the Epay callback whitelist (owned by `EpayGateway`, a frozen wire artifact: a signed push naming a since-disabled tier must still settle). Afdian does NOT read it: since 2026-10-27 that channel holds its own plan table (`aiya_core_membership_payments.afdian_tiers`, read through `AfdianTiers`), where each row maps a platform `plan_id` to the entitlement snapshot its orders activate — one product line per table, and the settle path picks the tier by `plan_id`, never by amount. The tier-deletion gate is split the same way: the membership module vetoes on covering members, the payment module on live checkouts — same filter tag, same message, each domain reading only its own table.
- `Domain/Redeem` owns the codes table and the redemption flow; redeeming consults Membership (tier resolution, entitlement queueing) and nothing else. Its route (`POST /credits/redeem`) is contract placement, not domain placement — the path is frozen, the controller is the domain's. Afdian attribution rides that route: a deep-link order settles for its bound holder, and a storefront order (no binding) additionally requires the caller's own Afdian user id — the trade number alone is not proof of purchase. Settlement itself is plan-routed: the queried order's `plan_id` selects a row of the payment domain's Afdian plan table, and a plan that table does not list books the money with an empty `tier_key` and grants nothing (2026-10-27 ruling — never swallowed, never guessed); re-submitting the same order number after the plan is added completes the activation.
- `Domain/Notification` is the plugin's **aggregation consumer** (the event surface is designed to grow with it): Content delegates the comment/publish workflow through `aiya_core_comment_posted` / `aiya_core_post_approved|published|updated`, Discussion / Follow / Credit / Entitlement fire their own `aiya_core_*` points, and the notification listener reads sibling services (threads, mentions, followers, favorites, the entitlement queue window, smilies) to phrase its rows. The reads stay reader-shaped — service methods only (`EntitlementService::queueEndsBetween` for the queue tail, never raw sibling tables) — and rows go out through `NotificationService::create()` as the single write path. One constant-level read rides the event contract: the listener filters `aiya_core_credit_granted` on the grant's `source` and asks `LedgerService::SOURCE_ADMIN` for that vocabulary — part of the event's public shape, not a sibling-table read. No content or accounting path depends on the notification domain.
- `Domain/Mail` subscribes to membership activation (`aiya_core_membership_activated`, reading the order through Membership) and account-deletion requests (`aiya_core_account_deletion_requested`, receiving the notice facts). Other mail behaviour rides WordPress's own mail hooks: the `wp_mail` brand takeover, native-mail rewrites and silenced admin notices.
- `Domain/Telegram` owns the bot's three content routes and nothing user-facing: the publish push listens on the content events and edits one channel message in place per post, the channel mirror ingests the source channels' posts into its own table (instant-public, the channel is the single source of truth), and the support relay moves chat messages between the web thread and the owner's private chat. Its edges: a one-way read-only consumption of `Domain/Media` (`MediaPaths` for the pool's telegram subtree, `MimeType` for the stored extension — the domain brings no pipeline of its own), `Domain/Shared` for the front-end origin, and the `aiya_core_post_published|updated` events as a pure listener. The transport seam is `packages/telegram-api` (WordPress-free, closure transport); the webhook intake route and the contract controllers are assembled by the Api layer, the operator CLI by the entry file — the domain registers settings, listeners and migrations only. Webhook registration is operator-facing since 0.132.0: the settings page carries a connect/disconnect toggle (`toggle_action` driving `WebhookRegistrar`) and the CLI gained a `status` reporter alongside `set-webhook` / `delete-webhook`. On development hosts a workspace mu-plugin (`aiya-telegram-dev-intake.php`, a development dependency that is never deployed to production) drives the same update funnel through a WP-Cron minute bucket; production never carries that file — the platform pushes the webhook directly — and the CLI long poll stays the interactive debugger of the same machinery. The chat-id whitelists in `UpdateProcessor` are the bot-has-no-user-features stance in code: updates from any chat the site has not configured drop before route logic sees them. The one bootstrap exception is the `/id` discovery probe — default off, operator-switched, riding ahead of the whitelists because the whitelists wait on the very ids it reveals, and echoing nothing but the asking chat's own id back into that chat.
- `Domain/Poll` owns the three poll tables and the ballot rules — nothing else. The `[poll]` part's render logic (attribute parsing, option-line splitting, the marker markup, the owner-scope guard) lives in `BuiltinShortcodes`: the poll domain is the store and the rules, the shortcode domain is the render. Its edges are one-way and registered here: `Domain/Shortcodes` calls `PollService::ensure()` at render time (the lazy instance, assembled by the composition root — the one render-time write, memoized per request), and `Domain/Discussion` calls `purgeForOwner()` inside its thread-delete transaction, with the post-delete companion on `before_delete_post` in `PollModule` itself; no poll path reads back into either domain. `PollRenderScope` is poll vocabulary — the owner context a body render carries so the part knows what it anchors — opened by the two body presenters and read only by the shortcode part; it stays in the poll domain because an Api placement would force the shortcode domain to import Api (the 0.119.2 forbidden direction). The domain constructs its wire DTO (`Api/Contract/PollResult`) directly on the projection convention's edge (the `ContentBlocks` precedent), but it never imports an `Api\*` class: the GMT→ISO date projection arrives as a closure injected from the composition root (`WireDates` there), and the purge-only companions construct the service without it (0.139.2 audit — the one direct `Api\Presenter\WireDates` import was the layering fix).
- `packages/` packages never depend back on core; integration is adapter-only.
- Astro and other front ends consume the versioned API contract; they never load this framework directly.
- **Outbound request targets are an administrator trust boundary.** The
  file-service adapters all exit through `Domain/FileServe/WireTransport`,
  which forwards whatever target the configured backend carries: there is
  no protocol whitelist, no private-address rejection and no host check at
  the transport. The OpenList base URL is a settings field
  (`fileserve_oplist_server_url`) whose description deliberately invites an
  internal host for containerised deployments; the GoFile host is fixed and
  the Telegram URLs are derived from the official domain. The settable field
  therefore *is* the boundary — an administrator can point the server's
  outbound request at any reachable address, the private network included.
  That is the design (a site whose file service is not on the public
  internet has to be able to say so), not an unguarded path; sites needing a
  tighter rule should restrict the settings capability rather than expect
  the transport to second-guess the administrator.

## Administrative UI

The UI uses WordPress admin markup and registered WordPress dependencies. Backbone owns dynamic field views. jQuery UI supplies sortable behavior. WordPress Media and Code Editor APIs replace private upload and CDN CodeMirror implementations. No Gutenberg or React package is required. Admin screens may depend on Settings schema, domain services and presenters: the file-serve metabox preview reuses `Api/Presenter/FilePresenter` so the admin preview and the public API shape cannot drift apart.

**One registration channel.** Every admin page — registry form pages and self-rendered screens alike — is created through the SettingsAdmin pipeline: domains declare `Settings/Page` entries on `aiya_core_register`, and SettingsAdmin performs all `add_menu*` calls and hands each page its assets by screen hook, so the menu inventory maps 1:1 onto the registry. A page is kind `form` (form-table render with the unified save/reset flow) or `callback` (the page class renders; its `admin_post`/AJAX endpoints stay in the page class). Capabilities are checked twice (shell gate plus an in-page `wp_die`). Dev Tools pages sit behind a two-factor gate decided once at registration — `WP_DEBUG` and `manage_options` — so a non-admin gets no menu, a core 403 on direct URLs and no hooked endpoints.

**The `Ui` kit.** `src/Admin/Ui.php` is a single class of stateless echo-style components for page chrome and lists — page head/foot, flash, notice, heading, collapsible and static cards, filter bar, list table, list navigation (top/bottom rails with an actions slot, opt-in jump-to-page and per-page controls; `Ui::PER_PAGE_DEFAULT` and `Ui::PER_PAGE_CHOICES` are the shared paging vocabulary), bulk table (select column, action bar with composed filters, confirm gate, a total override for SQL-paginated lists), modal and danger confirm modal, tabs, chart, copy text, button/input/select and the user picker. Components declare behavior through `data-aiya-*` attributes; the JS layer acts only on elements carrying them, and every automatic behavior is opt-in from the caller. `Ui.php` is the component inventory's source of truth.

**Behavior layer.** `assets/js/admin.js` is the kit's only behavior home: shared Backbone views (media fields, repeater, user-picker typeahead, tabs, bulk actions, modal wiring, copy, charts) dispatched from one root view. Page-domain flows — the pic-bed upload stream, Send Mail delivery, a dialog's fill-and-submit — stay inline in their page classes; the kit owns shells and generic interactions only.

**Pages assemble, domains compute.** Page classes hold transport plumbing (superglobal reads, nonces, redirects), never domain logic: the search-replace engine and cron management live in `Domain/DevTools`, avatar upload endpoints in `Modules/AvatarAjaxModule`. Destructive actions POST to `admin_post` endpoints with nonces, never GET links; the danger confirm modal (red button) is the confirmation surface for bulk and single-row deletions on kit pages, while other single-action screens keep inline `window.confirm()` guards.

**Settings tab sectioning.** `FieldRenderer::table()` groups a page's fields by their `heading` declarations into nav-tab panels when the page opts in and declares two or more headings — content before the first heading forms the General panel; fewer headings or a display-only caller render flat. Switching is client-side inside the single form (save/reset semantics unchanged); the active tab rides a hidden field and comes back through the save redirect's `#fragment`. `FieldRenderer` owns field-level rows, `Ui` owns page-level chrome — the two do not overlap.

**Assets.** `assets/css/admin.css` is organized in three sections (settings framework, shared components, page-specific) and styles kit `aiya-core-*` classes — list chrome carries its own classes rather than riding core `tablenav` markup. Third-party runtime libraries are vendored (`assets/vendor/chart.umd.min.js`); no CDN.
