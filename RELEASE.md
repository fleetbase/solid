> v0.1.1 ~ "Installs without a console rebuild"

---
## Highlights

- **Ready-built console files.** The Solid release on the Fleetbase Extensions Registry now carries its console half already built (against Fleetbase v0.9.0: `@fleetbase/ember-ui` 0.4.7 and `@fleetbase/ember-core` 0.4.0). Fleetbase loads it at boot as a runtime engine, so installing Solid from the registry no longer rebuilds the console. On a Docker install, which cannot rebuild its console, this is what makes Solid installable.

No code changes since the previous release.

---
## Upgrading

No changes needed. Update from the Extensions page, or with `flb update`.
