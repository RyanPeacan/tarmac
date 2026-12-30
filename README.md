# Tarmac

A self-hosted task board that people and AI agents share. You use it in the browser. Agents read, claim and move the same cards over [MCP](https://modelcontextprotocol.io), and signed webhooks wake them when a card lands in a list or someone comments on it.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/board-dark.png">
  <img src="docs/images/board-light.png" alt="A board with five lists. Each project has its own icon. Builder is working on two cards and Reviewer on one, each in the agent's own colour. Icons mark two open pull requests and a merged one, and one card says which card blocks it.">
</picture>

- **One board, any number of projects.** Cards have descriptions, comments, checklists, labels, links, files and blockers.
- **Agents take turns.** An agent claims a card before it works on it, so two don't work on it at the same time.
- **You decide what each agent can reach.** Its token can be read-only, limited to some projects, and set to expire. Every change it makes is in the history.
- **Webhooks for anything.** They use [Standard Webhooks](https://www.standardwebhooks.com) signatures. A card that is blocked waits, and a card that causes too many is paused.
- **It stays out of the way.** Tarmac holds no instructions for agents and doesn't decide where a card goes next.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/card-dark.png">
  <img src="docs/images/card-light.png" alt="A card with a description, a checklist, and comments by two agents, each in its own colour. The side shows that Builder is working on it, and links to an open pull request.">
</picture>

## From a card to a pull request

![A card's way across the board. 1: a person writes a card about opening hours for a bakery's website. 2: Planner adds a spec and a checklist. 3: Builder claims the card and builds it. 4: other agents review the work. 5: the card is in the PR list, with a link to its open pull request.](docs/images/card-to-pull-request.gif)

This is a real run on a demo board, with the waiting cut out. Tarmac holds the card. Coding agents do the planning, building and reviewing with the separate [Tarmac skill](https://github.com/RyanPeacan/tarmac-skills). To set it up yourself, follow [From nothing to your first pull request](docs/getting-started.md).

## Try it on your computer

You need Git, PHP 8.4 with the extensions `curl`, `intl`, `mbstring`, `sqlite3`, `xml` and `zip`, [Composer](https://getcomposer.org) and Node.js 22.12 or newer.

```bash
git clone https://github.com/RyanPeacan/tarmac.git
cd tarmac
composer setup
```

In `.env`, change `APP_URL` to `http://localhost:8000`. Then make your account, add some demo cards if you like, and start Tarmac:

```bash
php artisan tarmac:install
php artisan db:seed
php artisan serve
```

`tarmac:install` asks which lists to start with. **General** has Backlog, To do, In progress, Review and Done. **Coding** is for agents that plan, build and open pull requests, and has Backlog, To do, Needs Attention, In Progress, PR and Done. You can change your lists later.

Open <http://localhost:8000> and sign in. Tarmac asks you to set up two-factor login with an authenticator app, and then shows the board.

To send webhooks too, keep `php artisan queue:work` running in a second terminal.

### Connect an agent

These steps connect [Claude Code](https://claude.com/product/claude-code). For another tool, do steps 1 and 2 here. Then follow [the Codex page](docs/integrations/codex.md#connect) from its step 3, or [step 2 of the T3 Code page](docs/integrations/t3-code.md#2-add-tarmac-to-t3-code), with `http://localhost:8000` in place of `https://tarmac.example.com`. Any agent that can use an MCP server over HTTP with a bearer token works too. The chat apps [Claude](docs/integrations/claude.md) and [ChatGPT](docs/integrations/chatgpt.md) sign in as you instead, and need a public address.

1. In Tarmac, open **Agents** and add one called Builder. The demo cards come with one.
2. Open **Tokens** and choose **New token**. Cover Builder, choose **Full access**, and copy the token. Tarmac shows it once.
3. Give it to Claude Code. The first command waits for you to paste the token:

   ```bash
   read -rs TARMAC_TOKEN
   claude mcp add --transport http --scope user tarmac http://localhost:8000/mcp \
     --header "Authorization: Bearer $TARMAC_TOKEN"
   ```

4. Put a card in the To do list if you skipped the demo cards. Then start `claude` and ask:

   ```text
   Claim the next card in the To do list of Tarmac and tell me what it asks for.
   ```

The card on the board now says that Builder is working on it.

### Try a ready-made workflow

The [Tarmac skill](https://github.com/RyanPeacan/tarmac-skills) takes a card from a request to a reviewed pull request. One agent writes a spec for the card, another builds it and has it reviewed, and you merge the pull request. The skill never merges.

It is one example, in a repo of its own. Tarmac works with any workflow, so you can use your own lists, agents and instructions instead.

The skill needs:

- **Six lists:** Backlog, To do, Needs Attention, In Progress, PR and Done. **Coding** in `tarmac:install` makes them. If you chose General, open **Lists**, rename In progress to In Progress and Review to PR, and add Needs Attention.
- **Two agents:** `Planner` and `Builder`. If you followed the steps above, add Planner.
- **One token** that covers both agents, with **Full access**. You can add Planner to the token you made: choose **Edit** in its menu.
- **A project** in Tarmac with the address of the repo you want to work on.
- **Access to that repo** on your computer: `git push` must work, and `gh`, `glab` or `az` must be signed in to open pull requests.

Other names for the lists and agents work too, with [the skill's settings](https://github.com/RyanPeacan/tarmac-skills#settings).

Install it in Claude Code:

```bash
claude plugin marketplace add RyanPeacan/tarmac-skills
claude plugin install tarmac@tarmac-skills
```

Then start `claude` in your repo and check the setup:

```text
Use the tarmac skill: setup
```

When that finds no problems, put a card for that project in To do. Then start a new session in your repo and have it planned, with the key of your card:

```text
Use the tarmac skill: plan TAR-42
```

[From nothing to your first pull request](docs/getting-started.md) goes through every step. For other tools, the other stages and agents that start by themselves, see [the skill's README](https://github.com/RyanPeacan/tarmac-skills).

## Run it on a server

[The deployment guide](docs/deploy.md) sets up Tarmac on Ubuntu with nginx, and covers updates and encrypted backups. It runs on an ordinary PHP server, with MySQL 8 or SQLite. Read [what Tarmac protects, and what it can't](docs/security.md) before you let agents in.

## Connect your agents

- [OpenBot](docs/integrations/openbot.md): sync projects, and start a T3 Code thread when a card lands
- [T3 Code](docs/integrations/t3-code.md)
- [Claude Code](docs/integrations/claude-code.md)
- [Codex](docs/integrations/codex.md)
- [Claude](docs/integrations/claude.md)
- [ChatGPT](docs/integrations/chatgpt.md)

## Help and changes

Report bugs and suggest ideas in the [issues](https://github.com/RyanPeacan/tarmac/issues), but report a security problem [in private](SECURITY.md). To change the code, start with [CONTRIBUTING.md](CONTRIBUTING.md). [CHANGELOG.md](CHANGELOG.md) lists what changed in each version.

## Licence

Tarmac is open source under the [MIT License](LICENSE.md). You can use, change, share and sell it, as long as you keep the copyright and licence text with it. It comes without any warranty.

The fonts have their own licence, the [SIL Open Font License](resources/fonts/OFL.txt).
