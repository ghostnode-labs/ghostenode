# GhostNode MCP server (Obsidian vault)

Remote [Model Context Protocol](https://modelcontextprotocol.io/specification) server that lets AI clients (Claude connectors,
Claude Desktop/Code, other MCP clients) search, read and carefully write the owner's Obsidian vault.

- **Transport:** Streamable HTTP, one endpoint `POST /mcp` (JSON-RPC 2.0; JSON or SSE response), `DELETE /mcp` ends a session,
  `GET /mcp` → 405 (no server-initiated stream). Protocol versions `2025-11-25`, `2025-06-18`, `2025-03-26` (negotiated in `initialize`),
  `Mcp-Session-Id` bound to the token. Own implementation after the official spec – no SDK, Node.js built-ins + the `git` program only.
- **Auth:** `Authorization: Bearer gnmcp_…`. Tokens are issued only by superusers (website: Zentrale → „🧠 MCP-Zugänge“, server:
  `ghostnode mcp token neu NAME [--nur-lesen]`), stored as SHA-256 only, scopes `read` / `read+write`, revocable, last-used.
  OAuth is not built in (planned later); clients use the token mode.
- **Storage:** a git clone of the private vault repo in `/var/lib/ghostnode-mcp/vault` (deploy key with write access). Reads pull at
  most every 30 s, writes always pull first; every write is one commit (author „GhostNode MCP“, message = tool + client name) and a push.
  A rejected push is rebased once and retried; otherwise the local commit is dropped and the client gets a clear error. Never `--force`.
- **Tools:** `memory_search`, `memory_read`, `memory_list`, `memory_history` (read) · `memory_create`, `memory_update` (needs the
  previous `sha` → no lost updates), `memory_append`, `memory_link`, `memory_move_to_trash` (write; nothing is hard-deleted, `.trash/`).
- **Limits:** only `.md` (images read-only), no `..`, no hidden folders (`.obsidian`, `.git`, `.trash`), no symlinks, 512 KB per note,
  protected folders (default `00-Core`, `MCPVAULT_PROTECTED`), writes 20/min + 200/h per token, 120 requests/min per token,
  failed logins 20/min per address, body ≤ 1 MB. Every write (and token issue/revoke) is logged to `audit.log` (0600, no content, no tokens).
- **Admin API** `/admin/{tokens,tokens/revoke,status,audit,sync}`: only on 127.0.0.1 (never through nginx), key in
  `/etc/ghostnode/mcp-web.env` (0640 root:web user), the service stores only its SHA-256.

Design input: the owner's „GhostNode Shared Memory“ notes (tool names, write rules, security model).
Setup: `server/ROOTSERVER.md` → „MCP-Server für den Obsidian-Vault“. Tests: `npm test` (local bare repo, no network).
