[Solid](https://solidproject.org) is a specification in which people and organizations keep their data in online stores, called pods, that they control, and grant applications access through a WebID. This extension connects Fleetbase to a Solid server.

## What it does

- **Solid identity.** Each user links a Solid WebID to their Fleetbase organization through the Solid-OIDC authorization code flow. The overview shows your WebID, your pod, its server and what Fleetbase may do in the pod. Sessions renew themselves with the refresh token, and signing out clears the stored tokens.
- **Pod data.** Browse your pod and its nested folders, filter a folder by name, preview documents beside the list (Turtle highlighted), create folders and delete files and folders (a folder goes with everything inside it).
- **Fleet-Ops export.** Vehicles, drivers, contacts and orders of the current organization are written as Turtle documents into the folder you are in, one container per record type, up to 1,000 records per type per export. The dialog shows how many of each the organization has, and the result says what was written and why anything was not. Write access is checked first.
- **Administration.** An admin picks a public Solid server or enters their own server's URL and, when it differs, the OIDC issuer, and tests the connection before saving. The admin setting overrides the environment defaults. Changing the server signs users out of Solid.

## What you need

A Solid server your Fleetbase API can reach, and a WebID on it for each user who connects.
