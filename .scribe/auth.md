# Authenticating requests

To authenticate requests, include an **`Authorization`** header with the value **`"Bearer {YOUR_AUTH_KEY}"`**.

All authenticated endpoints are marked with a `requires authentication` badge in the documentation below.

Get a token from <code>POST /auth/register</code> or <code>POST /auth/login</code>. The token that comes back is already bound to the account's default child; <code>POST /students/{id}/token</code> mints one bound to a different child.
