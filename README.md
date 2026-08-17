# Basic Connectors

Common game-panel Connectors for [Gaming Hub Platform](https://github.com/GamingHubProject/GamingHub), installed as an extension via the Registry rather than bundled with Platform itself.

## What's here

- **Pelican** — fully implemented (`PelicanConnector` + `PelicanServerStatusNormalizer`), registered in `connector.json`, moved here from Platform's `app/Connectors/`.
- **Pterodactyl**, **AMP** — stub classes only (`PterodactylConnector`, `AmpConnector`). Both implement `App\Connectors\ConnectorContract` and throw a clear "not yet implemented" error from `fetch()` rather than returning fabricated data. Neither has been verified against a real panel, and **neither is currently wired into `connector.json`** — Platform's `PackageLoader` registers one connector class per package (the `"class"` key), so only Pelican is actually reachable through `ConnectorRegistry` today. Registering more than one connector type from a single package needs a small extension to `connector.json`'s schema (e.g. a `"connectors"` array) that hasn't been built yet.

## Structure

```
gaming-hub-extension.json   Package manifest (id, name, version, requires)
connector.json              Registers PelicanConnector + its normalizer with Platform
src/
  PelicanConnector.php
  PelicanServerStatusNormalizer.php
  PterodactylConnector.php  (stub)
  AmpConnector.php          (stub)
```

## Why this exists as a separate repository

Connectors are inherently Platform-coupled (they reference `App\Connectors\ConnectorContract`, `App\Models\ConnectorInstance`, etc. directly — Core never touches HTTP or connectors at all), but they don't need to be *bundled* with Platform. This package is installed and enabled like any other extension, through Browse Registry → Install, downloaded from a tagged GitHub release rather than shipped in Platform's own repo.
