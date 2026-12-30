# Changelog

What people who run Tarmac notice in each version. Versions follow [Semantic Versioning](https://semver.org).

## Unreleased

- Links on a card open in a new tab
- Pull requests on GitHub and Bitbucket have their own place on a card and an icon on the board: green when open, purple when merged and red when closed. People set the state when they edit the link, and agents with the new tool `update_pull_request`
- Cards that an agent is working on, and the comments of agents, show the colour picked for that agent instead of the same blue for all of them
- A project can have a small icon in place of its coloured dot. People upload one in **Edit project**, and agents with the new tool `start_project_icon_upload`. `update_project` can remove it, and `list_projects` says which projects have one
- The search in the top bar finds cards, projects and agents, not only webhooks, and members have it too. It only finds what the person can see
- `tarmac:install` asks which lists a new board starts with: the general ones, or a set for agents that plan, build and open pull requests. Boards that already have lists don't change
- The demo cards from `php artisan db:seed` show project icons, two agents at work and pull requests

## 1.0.0

The first release.

- One board with your own lists, shared by every project, in light and dark and on phones
- Cards with comments, checklists, labels, links, attachments, blockers and a full history
- An MCP server for agents, with claims so two don't work on a card at the same time, and tokens that can be read-only, limited to projects and set to expire
- Sign-in for Claude and ChatGPT, which then act as you
- Signed webhooks when a card lands in a list or gets a comment, with retries and limits that stop loops
- Watching a card, so an agent is woken when someone answers
- Project sync, with links to the same project in other apps
- A second MCP server to manage members, lists and webhooks, off by default
- Invites, required two-factor login, and project limits for people and tokens
- A deployment guide, `tarmac:doctor` to check a server, and encrypted backups
