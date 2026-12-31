# Connect a chat

Give the chat one address: `https://your-site.example/mcp/content`. Most chats find everything else themselves. The setup of
the site is in the [Quick start](../README.md#quick-start).

## Where to paste the address

According to the vendors' help pages in December 2026:

| Chat | Path | Who can |
|---|---|---|
| [Claude](https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp) | **Customize → Connectors → Add → Add custom connector**. Team and Enterprise: an owner adds it under **Organization settings → Connectors → Add → Custom → Web**, then members click **Connect** | Every plan; Free is limited to one |
| [ChatGPT](https://help.openai.com/en/articles/12584461-connecting-custom-mcp-servers-in-chatgpt) | **Plugins → + → Add custom MCP server**: name, address under **Connection**, **OAuth**, then **Create as a plugin**. Developer mode is no longer needed | Business, Enterprise and Edu; the page does not list other plans |
| [Gemini app](https://support.google.com/gemini/answer/17209137) | **Settings → Connected Apps → Add a custom app** | Personal accounts, 18 or over, in the US, in English |
| [Gemini Enterprise](https://docs.cloud.google.com/gemini-enterprise/client/enterprise/admin/custom-mcp-server) | **Library → Connectors → Add MCP Server** with a client ID and secret; turn on PKCE support if the form has it | An administrator |
| [Perplexity](https://www.perplexity.ai/help-center/en/articles/13915507-adding-custom-remote-connectors) | **Plugins → Add custom → Add MCP connector → Remote**; authentication **OAuth**, transport **Streamable HTTP** | Pro, Max and Enterprise |
| [Grok](https://docs.grok.com/grok/connectors) | **grok.com/connectors → New Connector → Custom**. Business: an administrator adds it in console.x.ai first | Every plan |
| [Mistral](https://docs.mistral.ai/vibe/work/web/connectors/mcp-connectors) | **Connectors → Add Connector → Custom MCP Connector** | An administrator; on Free and Pro, the account owner |
| [Copilot Studio](https://learn.microsoft.com/en-us/microsoft-copilot-studio/mcp-add-existing-server-to-agent) | **Tools → Add a tool → New tool → Model Context Protocol**; **OAuth 2.0 → Dynamic discovery** | The maker of an agent |
| [Microsoft 365 Copilot](https://learn.microsoft.com/en-us/microsoft-365/copilot/connectors/set-up-custom-federated-connectors) | Register the client ID and secret in the Teams Developer Portal, then admin center → **Copilot → Connectors → Gallery → Create a new connector** | An administrator |
| [VS Code](https://code.visualstudio.com/docs/agent-customization/mcp-servers) | **MCP: Add Server → HTTP** | On Business and Enterprise an administrator first allows MCP servers |

## Chats that ask for a client ID and secret

Gemini Enterprise and Microsoft 365 Copilot ask for a client ID and a secret; some others accept them. Create them on **Tools → MCP tokens**: pick the application, copy the client ID and the secret (shown once) into the chat. If the application only has callbacks with a variable segment, paste the callback that the chat shows.

See [Manual clients](applications.md#manual-clients) for what such a client may do.

## How each application connects

| Application | How it connects | Where the callback comes from |
|---|---|---|
| ChatGPT | Client ID metadata document or dynamic registration | OpenAI; the document was checked |
| Claude | Client ID metadata document or dynamic registration | Anthropic; the document of claude.ai was checked |
| GitHub Copilot (VS Code) | Client ID metadata document or dynamic registration | VS Code documentation; the document was checked |
| Grok | Client ID metadata document or dynamic registration | The document of grok.com; the xAI help does not name it |
| Perplexity | Dynamic registration, or a manual client | Perplexity Help Center |
| Google Gemini | Dynamic registration (Gemini app), or a manual client (Gemini Enterprise) | Google documentation |
| Microsoft Copilot (Copilot Studio) | Dynamic registration, or a manual client | Microsoft Learn |
| Microsoft 365 Copilot | Manual client | Microsoft Learn |
| Mistral Le Chat | Dynamic registration, or a manual client | Third-party reports; Mistral does not document it |

The ways to connect are explained in [Applications and clients](applications.md).

## Chats that are not built in

DeepSeek and Meta AI are not built in: no way was found to connect an own MCP server to them through OAuth. An administrator can add an application with its callback on the **OAuth access** page.

## Staying connected

Every approval gives a refresh token, whether or not the chat asked for `offline_access`. The authorization server metadata lists `offline_access`, because ChatGPT and Claude look for it there. A refresh token works once and is replaced by a new one. Google asks servers [not to rotate refresh tokens](https://developers.google.com/connected-apps/mcp/oauth) for the Gemini app, so whether the Gemini app stays connected has to be tried.

## Permissions of eMCP

The approval page offers every permission of the resource that the manager has: `mcp:read` and `mcp:call` are ticked, the others are only marked when the chat asked for them. The token gets what was ticked. Whether write tools exist at all is decided by the site-wide switches on the **MCP settings** page of eMCP (`enable_write_tools` and the others), not by the OAuth settings. A call without `mcp:write` answers 403, and its `WWW-Authenticate` header names the granted permissions plus the missing one.
