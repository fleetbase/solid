> v0.1.2 ~ "A much smaller console download"

---
## Highlights

- **The console files no longer carry a copy of the console's translations.** The Solid release on the Fleetbase Extensions Registry is now built against Fleetbase v0.9.4 (`@fleetbase/ember-ui` 0.4.7 and `@fleetbase/ember-core` 0.4.3). Until v0.9.4 every extension's ready-built console files held the console's own translations in every language: 7.7 MB (about 2.3 MB compressed) that the console never read, but the browser downloaded the first time Solid was opened. That copy is gone, so the first visit loads far less.

No code changes since v0.1.1.

---
## Upgrading

No changes needed. Update from the Extensions page, or with `flb update`. A Fleetbase that ships Solid in its image (`api/extensions`, or `.github/stacks/<stack>/extensions`) requires this version there, updates the lock and deploys.
