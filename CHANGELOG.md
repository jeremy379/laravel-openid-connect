# Changelog

## Unreleased (next major)

* Stop automatically issuing hard-coded example identity claims. Applications must configure a valid identity entity or repository.
* Default the issuer to `OPENID_ISSUER` or `APP_URL`; existing published configs retain their configured issuer mode.
* Anchor fixed-issuer discovery endpoints to trusted origins, preserve explicit route domains and ports, and support a configurable discovery route for issuers with paths.
* Ignore `X-Forwarded-Prefix` for fixed-issuer endpoints; `OPENID_DISCOVERY_ENDPOINT_BASE_URL` may carry a base path and, when set, is the authoritative public base URL of the endpoints, and an empty value is treated as unset.
* Fixed issuers must be absolute HTTP(S) URLs without credentials, query or fragment; other values now make discovery fail.
* Keep HTTP development and request-based issuer modes available. See the [upgrade checklist](README.md#upgrading-from-33) before adopting these changes.

## 1.0.0 (2021/../..)
* Initial version
