# Changelog

What people who run Tarmac notice in each version. Versions follow [Semantic Versioning](https://semver.org). Before 1.0.0, a new minor version (0.2.0) can hold breaking changes, and a patch (0.1.1) holds only fixes.

## Unreleased

## 0.1.0 - 2026-12-30

The first public release.

- One board with your own lists, shared by every project, in light and dark and on phones. `tarmac:install` asks which lists it starts with: the general ones, or a set for agents that plan, build and open pull requests
- Cards with comments, checklists, labels, links, attachments, blockers and a full history. Links open in a new tab
- Pull requests on GitHub and Bitbucket, with their own place on a card and an icon on the board: green when open, purple when merged and red when closed. People set the state when they edit the link, and agents with `update_pull_request`
- An MCP server for agents, with claims so two don't work on a card at the same time, and tokens that can be read-only, limited to projects and set to expire
- A colour for each agent, shown on the cards it is working on and on its comments
- Sign-in for Claude and ChatGPT, which then act as you
- Signed webhooks when a card lands in a list or gets a comment, with retries and limits that stop loops
- Watching a card, so an agent is woken when someone answers
- Search in the top bar for admins and members. It finds cards, projects, agents and webhooks, but only what the person can see
- Project sync, with links to the same project in other apps
- A small icon for a project, in place of its coloured dot. People upload one in **Edit project**, and agents with `start_project_icon_upload`. `update_project` can remove it, and `list_projects` says which projects have one
- A second MCP server to manage members, lists and webhooks, off by default
- Invites, required two-factor login, and project limits for people and tokens
- A deployment guide, `tarmac:doctor` to check a server, and encrypted backups
- Demo cards for trying Tarmac on your computer, with `php artisan db:seed`. They show project icons, two agents at work and pull requests
