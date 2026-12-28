# Claude Code

## Connect

1. In Tarmac, open **Agents** and add an agent for Claude Code, such as Builder.
2. Open **Tokens** and choose **New token**. Cover that agent, choose its access and projects, and copy the token. Tarmac shows it once.
3. Add Tarmac to Claude Code. The first command waits for you to paste the token, so it stays out of your shell history:

   ```sh
   read -rs TARMAC_TOKEN
   claude mcp add --transport http --scope user tarmac https://tarmac.example.com/mcp \
     --header "Authorization: Bearer $TARMAC_TOKEN"
   ```

   Claude Code keeps the token in its own settings file, so don't share that file. `--scope user` makes it available in all your projects. Leave it out to use Tarmac in the current one only.
4. Run `claude mcp list`. It should say that `tarmac` is connected.

To share the server with a team, put it in the project's `.mcp.json` and keep the token out of it. Each person then sets `TARMAC_TOKEN` in their own environment:

```json
{
  "mcpServers": {
    "tarmac": {
      "type": "http",
      "url": "https://tarmac.example.com/mcp",
      "headers": { "Authorization": "Bearer ${TARMAC_TOKEN}" }
    }
  }
}
```

### Connect as yourself

With a token, changes appear under the name of the agent. To make them under your own name, add the server without a header and sign in:

```sh
claude mcp add --transport http --scope user tarmac https://tarmac.example.com/mcp
claude mcp login tarmac
```

Someone who signs in this way can't claim or watch cards. Only agents can.

## Sample prompt

```text
Take the next card in the To do list of Tarmac for this project: call next_card with "claim".
If there is none, stop. Do what the card asks and run the tests. Then add a comment that says what
you did, and move the card to Review.
```

If the token covers several agents, start with "Act as the agent Builder in Tarmac."
