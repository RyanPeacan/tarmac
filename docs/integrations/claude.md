# Claude

Claude on the web, on the desktop and on your phone can use Tarmac as you. It sees the projects you can see, and its changes appear under your name. It never gets admin rights, and it can't claim or watch cards, because only agents can.

## Connect

Tarmac must have a public `https` address.

1. In Claude, open the [connectors page](https://claude.ai/customize/connectors) and choose **Add custom connector**. On a Team or Enterprise plan, an owner adds it for everyone under **Organization settings → Connectors**, and each person then chooses **Connect**.
2. Enter `https://tarmac.example.com/mcp` and sign in with OAuth.
3. Tarmac opens in your browser. Sign in, choose **Read-only** or **Full access**, and choose **Allow**.
4. In a chat, choose **+**, then **Connectors**, and turn Tarmac on.

To disconnect it, open **Connected apps** in Tarmac.

## Sample prompt

```text
Look at my Tarmac board. Which cards in Review have been waiting for an answer from me? List their
keys, with one line about each.
```

Or, with full access:

```text
Make a Tarmac card for each problem we just discussed. Put them in the Backlog list of the project
Example app, with a clear title and what "done" means. Show me the list before you make them.
```
