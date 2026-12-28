# ChatGPT

ChatGPT can use Tarmac as you. It sees the projects you can see, and its changes appear under your name. It never gets admin rights, and it can't claim or watch cards, because only agents can.

## Connect

Tarmac must have a public `https` address. Which ChatGPT plans and roles can add a server of their own changes from time to time, so check [OpenAI's help page](https://help.openai.com/en/articles/12584461-developer-mode-apps-and-full-mcp-connectors-in-chatgpt-beta) first.

1. In ChatGPT on the web, open [Plugins](https://chatgpt.com/plugins), choose the plus button, and then **Add custom MCP server**.
2. Name it Tarmac, enter `https://tarmac.example.com/mcp` as the connection, and choose OAuth.
3. Accept the warning and choose **Create as a plugin**.
4. When Tarmac opens in your browser, sign in, choose **Read-only** or **Full access**, and choose **Allow**.
5. In a new chat, type `@` and choose Tarmac. You may have to do that again for each message that should use it.

ChatGPT can ask you to confirm before it changes something. To disconnect it, open **Connected apps** in Tarmac.

## Sample prompt

```text
@Tarmac What is on the board for the project Example app? Group the cards by list, and tell me which
ones are blocked and by what.
```

Or, with full access:

```text
@Tarmac Add a comment to TAR-42 that says we go with the second option, and move it to To do.
```
