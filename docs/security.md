# Security

What Tarmac protects, from whom, and what it can't prevent. The rules at the end each name the tests that check them.

## What it protects

- **The board:** cards, comments, attachments and project names, from anyone who wasn't given access to them.
- **Accounts and tokens:** passwords, two-factor secrets, agent tokens, admin tokens and the connections of chat apps.
- **Webhooks:** their addresses and signing secrets. Whoever has those can wake an agent.
- **Your agents:** from instructions that someone hides in a card, as far as a task board can.
- **Your server and network:** from being made to call other machines, or being filled up.

## From whom

| Who | What they could try | What stops them |
|---|---|---|
| A stranger | Guessing passwords, codes, tokens and invite links | No public registration, required two-factor login, limits on every guess, and secrets too long to guess |
| Someone with a stolen password | Guessing the two-factor code | Ten wrong codes in 15 minutes lock the code step, and it shows in the activity |
| Someone at an open browser | Making a token, or taking over the account | Sensitive changes ask for the password again |
| A member, or a token with project limits | Reaching other projects, or making the board unusable | One rule decides what anyone sees. Hidden and missing things get the same answer. Labels, attachments and everything a card shows at once have a maximum |
| An agent that was tricked by a card | Doing what its token allows, in a bad way | Read-only tokens, project limits, and a history of every change with the token it came through |
| A chat app | Using an admin's rights | An app acts as its person but never as an admin, and can't reach `/mcp/admin` |
| An agent with an admin token | Making itself more powerful, or reading cards through a webhook | It can't touch admins, roles, tokens or project limits, and can't make a webhook with card text send more |
| Someone who writes in a card | Running a script in a reader's browser, or following who reads it | HTML is shown as text, images from other sites don't load, and attachments can't run |
| Whoever receives a webhook | Reaching machines behind the server | Only public `https` addresses, checked again on every connection, and no redirects |

## What it can't prevent

- **Someone with access to the server.** They can read the database, `.env` and the stored files. `APP_KEY` unlocks the encrypted columns, so a backup never holds it.
- **An admin who means harm.** Admins see everything. The activity shows what they did.
- **An agent that believes a card.** Tarmac marks who wrote each text and tells agents to treat it as information, but the agent decides. Give each token only the projects it needs, and make it read-only when it only reads.
- **A token that leaks.** It works until it expires or you revoke it. **Tokens** shows when and from which IP address each one was last used. Admin tokens can be tied to IP addresses.
- **Agents that share a token.** Each of them can act as any agent that the token covers. Give them separate tokens when that matters.
- **What others do with card text.** A webhook that includes it, and a chat app, pass it on to another service.
- **What is in a file.** Tarmac checks the type of an attachment, not whether it is harmful. It has no virus scanner.
- **A busy board.** One finished blocker can send a webhook for every card that waited for it, and the limit on deliveries is per card. A receiver that answers slowly holds up the queue for up to 10 seconds each time.
- **A flood of cards.** Cards, comments and projects have no maximum, so a token that may change things can add many. Revoke it, and the activity shows what came through it.
- **Secrets in cards.** Everyone who can see a card can read them, and so can their agents.

## When something leaks

| What | Do this |
|---|---|
| Your password | Change it in your profile, or with **Forgot password?** on the sign-in page. Either way it also ends your other sessions, disconnects your chat apps and revokes your admin tokens |
| Your phone or recovery codes | Ask an admin to choose **Reset two-factor login** on the Users page. On the server: `php artisan tarmac:recover <email>` |
| An agent or admin token | Choose **Replace** or **Revoke** on the Tokens page. The old one stops at once |
| A webhook's secret | Change the webhook's address, or delete it and make a new one. Both give it a new secret |
| A backup, together with its password | Everything on the board was readable in it. Anyone with that backup and `APP_KEY` can also read two-factor and webhook secrets, so replace those as for `APP_KEY`. Set a new `TARMAC_BACKUP_PASSWORD` too. Older backups keep the old one |
| `APP_KEY` | Make a new one, then set up two-factor login and the webhooks again, because their secrets can't be read any more |

## The rules, and what checks them

`AccessTest` lists every route and every MCP tool. It tries the routes as each kind of visitor, and the tools with each kind of token. A route or tool that isn't listed fails it. The other tests are in `tests/Feature/` too.

### Sign-in

| Rule | Checked by |
|---|---|
| Accounts only come from an admin's invite, and the first admin from a command on the server | `InvitesTest`: "has no other way to make an account". `PagesTest`: "has no public registration". `CommandsTest`: "creates the first admin" |
| Two-factor login is required, also on the page that approves a chat app | `AccessTest`. `SignInTest`: "keeps people without two-factor login on its setup page". `ConnectedAppsTest`: "is closed to people without two-factor login" |
| Sign-in, codes, password resets, invites, app registration and wrong tokens are limited | `SignInTest`: "throttles wrong passwords by account, from any address", "stops accepting codes after ten wrong ones, from any address and in any order", "limits password reset requests". `InvitesTest`: "limits how often invite links can be tried". `ConnectedAppsTest`: "is rate limited". `McpEndpointTest`: "slows down repeated wrong tokens without locking out valid ones" |
| Making a token, changing a role, changing a webhook's address and resetting two-factor login ask for the password again. So does choosing a new one, and ten wrong ones in 15 minutes stop all of them | `UsersTest`: "asks for the password again before sensitive changes". `SignInTest`: "stops checking the current password on the profile page after ten wrong ones". `TokensTest` and `AdminTokensTest`: "asks for the password before creating, changing or replacing a token". `WebhookScreenTest`: "asks for the password and makes a new secret only when the address changes" |
| A new password ends everything that acts as the person | `SignInTest`: "ends everything else that acts as the person when the password changes" |
| A session that ended can't leave anything behind that still gives access | `AdminTokensTest`: "makes no token for an admin whose session ended meanwhile". `UsersTest`: "gives nobody access for an admin whose session ended meanwhile", "keeps no password, two-factor secret or recovery codes from a session that ended meanwhile". `ConnectedAppsTest`: "stops when the session ends while it waits" |

### Access

| Rule | Checked by |
|---|---|
| One rule decides what a person or token can see | `ProjectLimitsTest`. `GlobalSearchTest`. `ToolRulesTest`: "never shows or changes a card in a project the token can't see". `ConnectedAppsTest`: "sees exactly what its person sees" |
| The browser and MCP make changes through the same actions and policies | No test can show this in general. `ProjectLimitsTest`, `UsersTest`, `ListsTest` and `WebhooksTest` check that the actions themselves refuse, whoever calls them. Reviews check that nothing goes around them |
| Each address only takes its own credentials | `AccessTest`. `AdminServerTest`: "refuses every other way in, and refuses admin tokens on /mcp" |
| Read-only tokens don't see the tools that change things, and can't call them | `AccessTest`. `ToolRulesTest`: "lets a read-only token read, and hides and refuses changes" |

### Secrets

| Rule | Checked by |
|---|---|
| Tokens and invite links are stored as hashes and shown once. Webhook addresses and secrets, and two-factor secrets, are encrypted | `TokensTest`: "creates a token that lasts a year and shows it once". `AdminTokensTest`: "creates a token and shows it once". `InvitesTest`: "stores only a hash of the link". `AttachmentsTest`: "keeps only a hash of the address". `WebhooksTest`: "creates a webhook with a new secret, and keeps both out of the database and activity". `SignInTest`: "stores the two-factor secret encrypted and records changes to it" |
| No secret is in logs, the activity, MCP answers or deliveries | `SendingWebhooksTest`: "tries again without a connection, and keeps the address out of the record and the log". `AdminServerTest`: "has every call with its token and IP address, but never the arguments", "makes a new secret for a new address, and never shows either otherwise". `CardsTest`: "keeps passwords out of queued events". `InvitesTest`: "never falls back to writing emails to the log". A web server's own access log does hold invite links and one-time file addresses. Those work once, for 72 hours and 10 minutes |
| `invite_member` never returns the invite link | `AdminServerTest`: "emails an invite and never returns the link" |
| A link to Tarmac can't open a dialog that shows a secret | `UsersTest`: "never opens the invite link dialog from a link". `TokensTest`, `AdminTokensTest` and `WebhookScreenTest` have the same |

### Content

| Rule | Checked by |
|---|---|
| Markdown is shown without HTML, only web and email links work, and images from other sites don't load | `MarkdownTest`. `ThemeTest`: "loads nothing from other sites" |
| MCP answers say who wrote each text, and agents are told that it is information | `CardToolsTest`: "shows everything on the card and who wrote it", "names the writer of a text, not whoever touched it last". `McpEndpointTest`: "lets a valid token in and introduces the server" |
| Attachments are private, checked by content, and can't run in a browser | `AttachmentsTest`: "goes by the content, not the name", "shows images, and only downloads the rest as something a browser won't run", "says "not found" for a card the person can't see" |
| A project's icon is a small image, checked by content. Only someone who can see the project gets or changes it, and an address for a card and one for an icon don't work for each other | `ProjectIconsTest`: "refuses anything but a small image, and changes nothing", "is hidden from someone who can't see the project", "keeps addresses for cards and icons apart", "checks the token again once the file is stored" |
| Whatever a card or the board shows whole has a maximum, and so do attachments together | `CardDetailsTest`: "limits how much one card can hold", "limits how many cards one card can wait for, and how many can wait for it", "limits how many labels there are, but still uses those". `AttachmentsTest`: "refuses files that don't fit in the total, which counts cards in the trash" |

### Webhooks

| Rule | Checked by |
|---|---|
| They only go to public `https` addresses, checked when saving and when connecting, without redirects | `WebhooksTest`: "refuses an address that is not a plain https one", "refuses private and local addresses, unless the setting allows them". `SendingWebhooksTest`: "refuses a name that changed to a private address, and tries again when it is gone", "connects to the address it checked, without a proxy or redirects" |
| Only an admin on the website decides what card text a webhook sends | `WebhookScreenTest`: "includes card text only when an admin turns it on". `AdminServerTest`: "sends a webhook with card text nowhere else", "makes no webhook with card text send more through its lists", "wakes no waiting card through a webhook with card text by finishing a list" |

### Running it

| Rule | Checked by |
|---|---|
| Production uses HTTPS without debug pages. Every page has a content security policy, and can't be framed or indexed | `ProductionSafeguardsTest` |
| A backup is always encrypted, and never holds `.env`. Only one that Tarmac made with the same password, and that nobody changed, is restored, and only into an empty database | `BackupsTest`: "encrypts everything in a backup", "makes no backup without a long password or a disk", "keeps the database private while it makes a backup", "restores nothing from a file it can't trust", "restores nothing into a database that is not empty", "makes no backup of a SQLite database that it can't read" |
| A server that is set up unsafely is noticed | `DoctorTest`: "finds a problem and says how to fix it" |
| The repo holds no secrets or personal details | CI scans the whole history for secrets with gitleaks. No test can recognise a personal detail, so reviews check that |
| Dependencies have no known holes | CI runs `composer audit` and `npm audit` |
