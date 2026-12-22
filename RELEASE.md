> v0.2.0 ~ "Solid as one Pod window"

# v0.2.0 — Solid as one Pod window

---
## New

### One Pod window
- **Solid is one Pod window.** Signed out, it says how to connect; signed in, it is your pod.
- The pod is a console table in a window, with the folder path in its header and **Delete** on the selection bar. A file opens in a sheet (Turtle previews keep their monospace font), and so does **Export records**.
- **Solid account sheet:** who you are, your pod, your Solid server and what Fleetbase may do there, opened from a chip beside the pod's actions.
- The dock offers **Pod**, **Solid account** and **Export records**, shows only the one that is open, and each closes the others' sheets. Old Pod data links and saved tabs land on the pod.

### System admin
- **System admin › Solid › Solid server** is settings rows with a connection test, saved from the settings bar.

### Permissions
- **A Solid permission schema** with two policies: *SolidUser* (use Solid and browse the pod) and *SolidExporter* (also export). Exporting records needs **`solid export pod`** plus the Fleet-Ops permission to list each kind of record, and the export dialog counts only the records the signed-in user may export — every kind for an administrator, none when permissions cannot be read. An export that asks for a kind the user may not export is refused, saying which permission an administrator can give.

---
## Fixed

- The pod header wraps on a phone, sheet bodies are padded, and the connect page no longer cuts off its top.
- Signing out leaves no sheet open in the URL.

---
## Upgrading

- **Create the new permissions**: run `php artisan fleetbase:create-permissions`, then give users who export records the *SolidExporter* policy or the `solid export pod` permission (administrators have it already).
- Requires **Fleetbase console v0.10.0** or later: `@fleetbase/ember-core` and `@fleetbase/ember-ui` **^0.5.0**, **fleetbase/core-api ^2.1.0**, and **fleetbase/fleetops-api ^0.7.0 or ^0.8.0** (Fleet-Ops v0.8.0 is the matching release).
- The import-resources modal and the separate Pod data page are gone; their links open the pod.
- No migrations and no configuration changes.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
---
