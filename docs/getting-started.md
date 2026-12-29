# From nothing to your first pull request

This guide sets up Tarmac on your own computer, connects [Claude Code](https://claude.com/product/claude-code), and installs the [Tarmac skill](https://github.com/RyanPeacan/tarmac-skills). Then an agent plans one small card, builds it and opens a pull request, which you merge.

You start each stage by hand here. When it works, [What next](#what-next) says how to go on, such as on a server.

## What you need

- What Tarmac needs: see [Try it on your computer](../README.md#try-it-on-your-computer).
- An authenticator app on your phone or computer, for two-factor login.
- Claude Code, signed in. Planning and building count towards your Claude usage.
- A repo for the agents to work in, with a copy on your computer. `git push` must work in it. A small practice repo with only a README is fine.
- The tool that opens pull requests for your repo's host, signed in. For GitHub that is [`gh`](https://cli.github.com): `gh auth status` should say that you are logged in.

The agent works on your computer, with your access. Before you use a board with other people, read [what the skill does without asking](https://github.com/RyanPeacan/tarmac-skills#what-the-agents-do-without-asking) and [what Tarmac can't prevent](security.md#what-it-cant-prevent).

## 1. Install Tarmac

Follow [Try it on your computer](../README.md#try-it-on-your-computer), with two differences:

- When `tarmac:install` asks which lists to start with, choose **Coding**. The skill expects those names.
- Skip `php artisan db:seed`, so the board holds only your own card.

Leave `php artisan serve` running, and use another terminal for the commands below.

You should see an empty board at <http://localhost:8000> with six lists: Backlog, To do, Needs Attention, In Progress, PR and Done.

## 2. Add the two agents

Open **Agents** and choose **New agent** twice. Name one `Planner` and the other `Builder`, exactly like that, because the skill looks for those names.

You should see both on the Agents page.

## 3. Add a project for your repo

1. In your repo, run `git remote get-url origin` to see its address.
2. In Tarmac, open **Projects** and choose **New project**. Give it a name, and put the address in **Repository**.

You should see the project with the address of your repo, such as `github.com/example/practice`. The skill uses it to match the repo you are in to its project.

## 4. Make a token

Open **Tokens** and choose **New token**. Give it a name, cover both Planner and Builder, and leave the access on **Full access**. Enter your Tarmac password at the bottom, and choose **Create token**.

You should see the token once, under **Copy this token now**. Copy it and go straight on to the next step. If you lose it, choose **Replace** in the token's menu to get a new one.

## 5. Connect Claude Code

Give the token to Claude Code with the two commands in step 3 of [Connect an agent](../README.md#connect-an-agent). The first one waits while you paste the token and shows nothing. Press Enter after it. Don't paste the token into a chat or into the command itself.

Run `claude mcp list`. You should see `tarmac` with `Connected`. If not, check that `php artisan serve` is still running. [The Claude Code guide](integrations/claude-code.md) has the other ways to connect.

## 6. Install the skill

1. Install it for Claude Code, as [the skill's README](https://github.com/RyanPeacan/tarmac-skills#install) says.
2. Go to your repo's folder, start a new `claude` session and ask:

   ```text
   Use the tarmac skill: setup
   ```

   Claude Code asks before it uses a tool, here and in the steps below. Read what it wants to do before you allow it.

You should see a table with a check on each line, for the board, the token, the lists, the project, pushing and pull requests. Fix what it reports and run it again. A practice repo without CI has no checks to find, which is fine.

## 7. Plan a card

1. On the board, choose **New card**. Put it in **To do**, choose your project, and ask for something small and harmless. For example, with the title `Add a "Getting help" section to the README` and this description:

   > Add the heading "Getting help" at the end of README.md, with one sentence under it: "Open an issue if something doesn't work." Change nothing else.

2. Note the key on the card, such as `TAR-1`.
3. In your repo, start a new `claude` session and ask, with the key of your card:

   ```text
   Use the tarmac skill: plan TAR-1
   ```

You should see the card move to **In Progress**. It now has a file `spec.md`, a checklist, and a comment that starts with "Plan: spec ready". Read the spec: moving a card to In Progress is the go for building it.

## 8. Build it

Start another new `claude` session in your repo and ask:

```text
Use the tarmac skill: build TAR-1
```

The agent makes a branch, builds the spec, has other agents review it, pushes the branch and opens a pull request. The board shows that Builder is working on the card.

You should see the card move to **PR**, with a link to the pull request and the reviews as files.

## 9. Merge it

Read the pull request and merge it yourself. The skill never merges.

Then start a new session in your repo and ask:

```text
Use the tarmac skill: sweep
```

You should see the card move to **Done**.

## When a card lands in Needs Attention

An agent needs you. Its last comment says why, with questions or what went wrong. Answer in a comment, or fix the problem, and move the card to the list that the comment names. Then start that stage again: `plan` for To do, `build` for In Progress.

## What next

- Let cards start work by themselves, with one of [the skill's guides](https://github.com/RyanPeacan/tarmac-skills#use-it).
- Move Tarmac to a server with [the deployment guide](deploy.md).
- Change the lists, agents or reviewers the skill uses in [its settings](https://github.com/RyanPeacan/tarmac-skills#settings).
