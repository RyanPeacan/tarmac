# Tarmac

A self-hosted task board that people and AI agents share. See `README.md`.

## Commands

```bash
composer setup            # first run: dependencies, .env, key, database, assets
php artisan tarmac:install  # create the first admin, lists and signing keys
php artisan tarmac:doctor   # what is wrong with a server's setup
php artisan db:seed       # demo cards, local only
composer test             # Pest, on SQLite in memory
vendor/bin/pint           # format; CI runs it with --test
composer analyse          # Larastan, level 7
npm run build             # assets
```

To run the tests on MySQL 8, as CI also does, create an empty database for them, because the tests wipe it:

```bash
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=tarmac_test DB_USERNAME=root DB_PASSWORD= composer test
```

With Laravel Herd the site is at `http://tarmac.test`. Otherwise use `php artisan serve` and set `APP_URL` to match.

## Stack

- PHP 8.4, Laravel 13, Filament 5, Livewire 4, Tailwind 4. The Filament panel is the whole site, at `/`.
- MCP: `laravel/mcp` 1.x. Agent and admin tokens: Sanctum, on the separate `McpClient` and `AdminToken` models. Chat apps: Passport, on `User`. The two packages add the same methods, so they never share a model.
- Drag and drop: Livewire's built-in `wire:sort`. No board plugin.
- Database: MySQL 8 or SQLite. Every migration and query must work on both.
- Queue: database by default, Redis optional. Webhooks are sent from the queue.

## Conventions

- `declare(strict_types=1)` in every PHP file.
- Changes to data live in `app/Actions/<Area>/`. The browser and MCP use the same actions and policies.
- Anything that changes lists, cards, webhooks or a project's archiving runs in `BoardTransaction`, which lets one change through at a time.
- `User::projectAccess()` decides what someone can see. Queries use the `visibleTo()` scopes, and policies use the same rule.
- An `Agent` acts through a token, whose access is set with `actingWith()`. Without it, the agent sees nothing.
- A `ConnectedApp` is a chat app that acts as a person. Passport's tokens only work while it exists, and `User::actingVia()` takes away admin rights.
- MCP tools find out who is calling through `App\Mcp\Caller`. A tool that changes something extends `ChangeTool`, which hides it from read-only tokens and says which agent or person acts.
- MCP tools find what a caller names through `App\Mcp\Lookup`, and describe cards with `App\Mcp\CardAnswers` and projects with `App\Mcp\ProjectAnswers`. They leave out what the caller can't see.
- Every tool on `/mcp` has a case in `tests/Feature/ToolRulesTest.php`, which checks the rules they all follow.
- Every route and every tool is listed in `tests/Feature/AccessTest.php` with who may use it. A new one fails that test until you add it. `docs/security.md` lists the security rules with their tests, so keep it up to date.
- Lists that a card or the board shows whole have a maximum: `Card::MOST_PARTS` and `Label::MOST`. An action that adds to one throws `LimitReachedException`.
- An action that gives access which outlives the session, such as a token, an invite, a role, a webhook or a new password, first calls `User::lockWhileSignedIn()` in its transaction, with the other person when it changes one. Whatever ends a person's sessions also calls `disconnectApps()` and `revokeAdminTokens()` where it should end those too.
- A tool that creates or claims something takes a `request_id` and runs in `ChangeTool::once()`, so a repeated call isn't done twice. `sync_projects` doesn't need it, because syncing the same list again changes nothing.
- A card that lands goes through `AnnounceLandedCard`, which records its webhook deliveries in the same transaction. `SendWebhook` sends them. A new comment goes through `AnnounceComment` in the same way.
- `/mcp/admin` is a separate server, off unless `TARMAC_ADMIN_MCP` is on. An `AdminToken` acts as the admin who made it, and only works there. `User::isAdmin()` is false for it, so a policy that should let it in uses `User::canAdministrate()`.
- `SyncProjects` never renames, archives, restores or deletes a project, and leaves a link alone once a person has moved it. A project's repo decides which links it gets, so nobody with project limits can change it. The app it syncs from is only a code in `ProjectLink`.
- Admin tools extend `AdminTool` and use `AdminCaller`, `AdminLookup` and `AdminAnswers`. None of them can change an admin, a role, a token, project limits or whether a webhook includes card text. `AdminServer` records every call, without its arguments. Tests are in `tests/Feature/AdminServerTest.php`.
- Card text is never stored with a delivery. `WebhookDelivery::bodyToSend()` adds it for webhooks that include it.
- Every delivery is made by `RecordDeliveries`, which pauses a card that causes too many. `CountOutcome` pauses a webhook that keeps failing.
- The content of an attachment or a project's icon goes through `App\Attachments\FileStore`, which decides the type with `FileType::of()`, never from its name. `FileResponse` is the only way out, so a browser can't run it. Whatever deletes an attachment's row, or replaces or removes an icon, also dispatches `DeleteStoredFiles`. An icon keeps the `attachments/` path, so backups have it.
- Agents send and get files at a `FileAddress`, which works once and checks the caller's access again. Its row says whether it is for a card or a project's icon, never the request. People use the signed-in routes in `AppPanelProvider`.
- Backups are made with `tarmac:backup`. `App\Backups\Contents` signs a list of what is in each one, and `RestoreBackup` uses nothing that isn't on it, because ZIP doesn't protect file names. Anything else that is kept in files must be added to `config/backup.php`, `Contents` and `RestoreBackup`.
- A new setting that a server can get wrong gets a check in `DoctorCommand`, with a case in `tests/Feature/DoctorTest.php`. `docs/deploy.md` is the guide it points to.
- Never store, log or show a webhook's address or secret outside its own settings. Before connecting, check the address with `App\Webhooks\WebhookAddress` and connect to the IP addresses it returns.
- Show text from people and agents with `App\Support\Markdown`, never as raw HTML.
- Validate form and tool input. Check access through policies. Fixed values are enums in `app/Enums/`.
- Settings live in `config/tarmac.php` with sensible defaults, and `.env.example` explains each one.
- Say "card", never "task", in code and tool names.
- T3 Code and OpenBot are optional. Their details belong in `docs/integrations/`, not in the core code.
- `CHANGELOG.md` has the version of a release, and `#[Version]` on both MCP servers says the same. `tests/Feature/ReleaseTest.php` checks that, and the relative links in the root's and `docs/`'s Markdown files.
- Tracked files hold no personal, client or server details. Examples use `example.com`.
- The approved design is in `docs/design/`. The theme is `resources/css/app.css`, with every colour in `tokens.css` for light and dark. Run `npm run build` after changing it.
- Pages that show the board or a card refresh themselves every 10 seconds, with `resources/js/refresh.js`. A refresh must never replace text someone is typing.
- `SecurityHeaders` sets a content security policy on every page. Inline scripts need `nonce="{{ Vite::cspNonce() }}"`, and nothing loads from other sites.
