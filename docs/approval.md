# Approval and connections

The approval page shows every permission that the signed-in manager can grant for the resource. The default ones are ticked; permissions that the app asked for are only marked as requested. The token gets exactly what the manager ticked, and its `scope` says so.

- The page names the application from the allowlist and the host of the callback. The name that a client gives itself is shown separately as unverified.
- After signing in to the manager, the browser returns to the approval page. Only the query of a checked request is kept in the session, for 10 minutes, so the return address is always the site's own approval page.
- Each approval is a separate connection of one manager. Other managers, and other chats of the same manager, keep their own permissions and tokens.
- Credentials are removed 30 days after they expire.

Managers see and end their own connections under **Connected apps** in **Tools → MCP tokens** of eMCP. Other packages can do the
same through the [PHP API](integration.md#connections).
