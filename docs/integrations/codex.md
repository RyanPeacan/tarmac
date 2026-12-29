# Codex

## Connect

1. In Tarmac, open **Agents** and add an agent for Codex, such as Builder.
2. Open **Tokens** and choose **New token**. Cover that agent, choose its access and projects, and copy the token. Tarmac shows it once.
3. Codex reads the token from the environment. Keep it in a file that only you can read. In bash or zsh, first run this by itself. It waits for you to paste the token and press Enter, and shows nothing, so the token stays out of your shell history:

   ```sh
   read -rs TARMAC_TOKEN
   ```

   Then write the file:

   ```sh
   touch ~/.tarmac-env && chmod 600 ~/.tarmac-env
   printf "export TARMAC_URL='%s'\nexport TARMAC_TOKEN='%s'\n" "https://tarmac.example.com" "$TARMAC_TOKEN" > ~/.tarmac-env
   unset TARMAC_TOKEN
   ```

   Add this line to your shell's profile. That is `~/.zshrc` for zsh, and `~/.bashrc` for bash, or `~/.bash_profile` on a Mac:

   ```sh
   . "$HOME/.tarmac-env"
   ```

   Every program you start from a terminal can now read the token. To change it later, run the first two blocks again.
4. Add Tarmac to Codex. This command holds only the name of the variable, not the token:

   ```sh
   codex mcp add tarmac --url https://tarmac.example.com/mcp --bearer-token-env-var TARMAC_TOKEN
   ```

   It writes this to `~/.codex/config.toml`. If your version of Codex doesn't know the option, add it there yourself:

   ```toml
   [mcp_servers.tarmac]
   url = "https://tarmac.example.com/mcp"
   bearer_token_env_var = "TARMAC_TOKEN"
   ```

5. Open a new terminal, start `codex` and ask:

   ```text
   Call whoami in Tarmac and tell me which agents and projects you can use.
   ```

   It should name your agent. If Tarmac's tools are missing, type `/mcp` to see which servers are active, and check that you started Codex from a new terminal. `codex mcp list` shows only what is configured, even when the token is missing or wrong.

[Codex's documentation](https://learn.chatgpt.com/docs/extend/mcp?surface=cli) has the other settings for MCP servers.

## Sample prompt

```text
Take the next card in the To do list of Tarmac for this project: call next_card with "claim".
If there is none, stop. Do what the card asks and run the tests. Then add a comment that says what
you did, and move the card to Review.
```

If the token covers several agents, start with "Act as the agent Builder in Tarmac."
