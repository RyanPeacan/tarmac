# Changelog

What people who run Tarmac notice in each version. Versions follow [Semantic Versioning](https://semver.org).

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
