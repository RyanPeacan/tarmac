# From nothing to your first pull request

This guide sets up Tarmac on your own computer, connects the coding agent you already use, and installs the [Tarmac skill](https://github.com/RyanPeacan/tarmac-skills). Then the agent plans one small card, builds it and opens a pull request, which you merge.

It has steps for Claude Code, Codex and T3 Code, and says what [another tool](#another-tool) must be able to do. We haven't run all of them: see [what we tried](#what-we-tried).

You start each stage by hand here. When it works, [What next](#what-next) says how to go on, such as on a server.

## What you need

- What Tarmac needs: see [Try it on your computer](../README.md#try-it-on-your-computer).
- An authenticator app on your phone or computer, for two-factor login.
- A coding agent, signed in. Planning and building count towards your plan or API usage with its provider.
- A repo for the agents to work in, with a copy on your computer. `git push` must work in it. A small practice repo with only a README is fine.
- The tool that opens pull requests for your repo's host, signed in. That is [`gh`](https://cli.github.com) for GitHub, [`glab`](https://docs.gitlab.com/cli/) for GitLab, and [`az`](https://learn.microsoft.com/en-us/azure/devops/cli/) with its `azure-devops` extension for Azure DevOps. For GitHub, `gh auth status` should say that you are logged in.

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

## 5. Connect your agent

Follow the part for your tool. Don't paste the token into a chat, into the text of a command, or into a file in a repo.

When you have done that, start a new session in your repo and ask:

```text
Call whoami in Tarmac and tell me which agents and projects you can use.
```

You should see Planner, Builder and your project. If not, check that `php artisan serve` is still running.

### Claude Code

Run the two commands in step 3 of [Connect an agent](../README.md#connect-an-agent). The first one waits while you paste the token and shows nothing. Press Enter after it.

`claude mcp list` should show `tarmac` with `Connected`. [The Claude Code guide](integrations/claude-code.md) has the other ways to connect.

### Codex

Follow [the Codex guide](integrations/codex.md#connect) from step 3, with `http://localhost:8000` in place of `https://tarmac.example.com` everywhere. It keeps the token in a file that only you can read.

Start Codex from a new terminal afterwards. `/mcp` in Codex should show `tarmac`.

### T3 Code

T3 Code must run on the same computer as Tarmac. Follow [step 2 of the T3 Code guide](integrations/t3-code.md#2-add-tarmac-to-t3-code), with `http://localhost:8000/mcp` as the URL. Mark the header with the token as **Secret**.

A session is a thread here: start a new one in the project of your repo.

### Another tool

The tool must run on the same computer as Tarmac, and be able to:

- use an MCP server over HTTP with a bearer token
- read [Agent Skills](https://agentskills.io), which are folders with a `SKILL.md`
- run `git` and other commands in your repo
- start subagents or separate sessions, because the agent that builds a card doesn't review it

Its own documentation says how to add an MCP server. Use `http://localhost:8000/mcp` as the URL, and a header `Authorization` with the word `Bearer`, a space and the token as its value. Keep the token where the tool keeps secrets, or in an environment variable that it reads.

The chat apps [Claude](integrations/claude.md) and [ChatGPT](integrations/chatgpt.md) can read and change cards, but they can't plan or build with the skill. Only agents can claim cards, and a chat has no repo to work in.

## 6. Install the skill

1. Install it as [the skill's README](https://github.com/RyanPeacan/tarmac-skills#install) says. You can paste its prompt into any agent, or run the commands yourself. Claude Code gets a plugin, and Codex and other tools get a folder. In T3 Code, install it for the provider that runs your threads: the plugin for Claude, the folder for any other.
2. Start a new session in your repo and ask for the setup check:

   | Tool | What to type |
   |---|---|
   | Codex, also inside T3 Code | `$tarmac setup` |
   | Claude Code and every other tool | `Use the tarmac skill: setup` |

   The steps below use the second form. In Codex, type `$tarmac` in place of `Use the tarmac skill:` each time, such as `$tarmac plan TAR-1`.

Your tool may ask before it runs something, here and in the steps below. Read what it wants to do before you allow it. Codex, for example, asks before `git commit` and `git push`.

You should see a table with a check on each line, for the board, the token, the lists, the project, pushing and pull requests. Fix what it reports and run it again. A practice repo without CI has no checks to find, which is fine.

## 7. Plan a card

1. On the board, choose **New card**. Put it in **To do**, choose your project, and ask for something small and harmless. For example, with the title `Add a "Getting help" section to the README` and this description:

   > Add the heading "Getting help" at the end of README.md, with one sentence under it: "Open an issue if something doesn't work." Change nothing else.

2. Note the key on the card, such as `TAR-1`.
3. Start a new session in your repo and ask, with the key of your card:

   ```text
   Use the tarmac skill: plan TAR-1
   ```

You should see the card move to **In Progress**. It now has a file `spec.md`, a checklist, and a comment that starts with "Plan: spec ready". Read the spec: moving a card to In Progress is the go for building it.

## 8. Build it

Start another new session in your repo and ask:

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

## What we tried

| Tool | Run | Only follows documentation |
|---|---|---|
| Claude Code | Steps 1 to 8 with a local Git server, until the branch was pushed | Opening the pull request, merging and `sweep` |
| Codex | Adding Tarmac without signing in to Codex: it connected, called `whoami` and found the skill | Everything that needs a signed-in Codex: `setup`, planning and building |
| T3 Code | Nothing | All of it |
| Another tool | Nothing | All of it |

## What next

- Let cards start work by themselves, with one of [the skill's guides](https://github.com/RyanPeacan/tarmac-skills#use-it).
- Move Tarmac to a server with [the deployment guide](deploy.md).
- Change the lists, agents or reviewers the skill uses in [its settings](https://github.com/RyanPeacan/tarmac-skills#settings).
