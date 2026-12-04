[Solid](https://solidproject.org) is a specification in which people and organizations keep their data in online stores, called pods, that they control, and grant applications access through a WebID. This extension connects Fleetbase to a Solid server.

## What it does

- **Solid identity.** Each user links a Solid WebID to their Fleetbase organization through the Solid-OIDC authorization code flow. The console shows the connection status and profile, and signing out clears the stored tokens.
- **Pod data.** Browse the root of your pod and open folders, create folders and delete files and folders. Write access is checked first; when a location is not writable, you are shown the storage locations that are.
- **Fleet-Ops export.** Vehicles, drivers, contacts and orders of the current organization are written to the pod as Turtle documents, one container per record type, up to 100 records per type per import.
- **Administration.** An admin sets the Solid server host, port and TLS in the Fleetbase admin, which overrides the environment defaults.

## What you need

A Solid server your Fleetbase API can reach, and a WebID on it for each user who connects.
