> v0.1.3 ~ "Sign-in that works, and a new console"

---
## Highlights

- **Signing in to Solid works end to end.** Against the Community Solid Server v7, every request after sign-in was refused, sessions did not renew, and the sign-in redirect could land on the wrong address. All of that is fixed (see Fixes), and the whole flow, from sign-in to export, delete and sign-out, was tested against a live Solid server.
- **Overview.** Signed out, it explains what connecting does and shows the server you will sign in at. Signed in, it shows your WebID and pod (with copy buttons), the server, when you signed in, and what Fleetbase may do in your pod, read from the access your Solid server reports.
- **Pod data.** One screen for the whole pod: breadcrumbs, a name filter, item count and size, a Kind column ("Driver record", "Folder", "Markdown"...), bulk delete, and a document preview beside the list with Turtle highlighted, **Copy link**, **Open on Solid server** and **Delete**. A previewed document has its own URL.
- **Export dialog.** Shows how many vehicles, drivers, contacts and orders the organization has, turns off kinds that have none, and previews the folders it will write. Afterwards it shows what was written per kind and why anything was not, and links to the folder.
- **Solid Server Config.** Presets for solidcommunity.net, solidweb.org and Inrupt PodSpaces, or one **Server URL** field for your own server, with a warning for `http://`. **Test connection** checks, before you save, that the server is reachable and supports Solid-OIDC discovery, dynamic client registration, DPoP and refresh tokens. The panel shows how many users are signed in.

---
## Fixes

- **Every request after sign-in failed with 401.** The DPoP proof's key had no `alg`, which the Solid server requires. The proof now carries it.
- **Sessions ended after an hour.** The authorization request now asks for consent when it requests `offline_access`, so the server issues a refresh token and sessions renew themselves.
- **Sign-in redirects used the wrong address.** The redirect and callback URLs are built from `APP_URL`, so they keep the API's port and are not sent to the console's address.
- **Signing in again re-registered Fleetbase every time.** The client registration is reused while its redirect URI and issuer still match, and redone when the server changes.
- **Sign-in errors are explicit.** An unreachable server, an expired sign-in link or a refused request each say what happened and what to fix, on the Overview, instead of a generic failure.
- **Changing the Solid server now signs users out of Solid.** Their tokens belonged to the old server and were sent to the new one.
- **Exported Turtle declares the `fleetbase:` prefix**, so other Solid apps can read it.
- **A full pod or an oversized upload** (413, 507) reports that, instead of a generic error.
- **The pod list crashed after closing a preview**, and **an export with nothing to write** reported success. Both fixed.
- **Removed:** debug logging of request bodies and tokens, unused ACL and vehicle sync services, and the old account and folder screens, replaced by the screens above.

---
## Upgrading

No migration. Update from the Extensions page, or with `flb update`. A Fleetbase that ships Solid in its image (`api/extensions`, or `.github/stacks/<stack>/extensions`) requires this version there, updates the lock and deploys.

`APP_URL` must be the address the browser reaches the Fleetbase API at, with its port: Solid sends users back there after sign-in.

Users signed in before this release were never given a refresh token, so their Solid session has expired: they select **Sign in with Solid** on the Overview once more.
