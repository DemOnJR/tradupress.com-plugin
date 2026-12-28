# Contributing to Tradu

## Report a bug or suggest an idea

Open an [issue](https://github.com/DemOnJR/tradupress.com-plugin/issues/new/choose). Do not post customer details, site tokens or passwords. For a security problem, follow [SECURITY.md](SECURITY.md) instead.

## Send a pull request

1. Create a branch from `main` and keep it to one fix or feature.
2. Say what changed and how you checked it.

Rules of the code, in `tradupress/`:

- PHP 7.4 syntax, WordPress coding standards, the `tradu` text domain.
- Escape every output; check a nonce and a capability on every request that changes something.
- No request to another server unless the site owner switched the feature on. Describe it in `readme.txt` under "External services".
- No build step: plain JavaScript and CSS.

By contributing, you agree that your work is licensed under the GPL, version 2 or later.

| Folder | What |
|---|---|
| `tradupress/` | the plugin (`readme.txt` is its WordPress.org page) |
| `bin/` | builds and releases it |
| `wporg-assets/` | icon, banners and screenshots of the WordPress.org page |

## Release a version (maintainers)

1. In one pull request, set the new version in `tradupress/tradu.php` (`Version` and `TRADUPRESS_VERSION`) and in `tradupress/readme.txt` (`Stable tag`), and add a `= X.Y.Z =` entry to its changelog.
2. Merge it, then tag that commit: `git tag vX.Y.Z && git push origin vX.Y.Z`.
3. The Release workflow checks that the versions agree and publishes a GitHub release with the zip and the changelog entry.
4. It then waits for a maintainer's approval (Actions → the run → Review deployments) and sends the same zip to WordPress.org.

`python3 -I bin/release-info.py X.Y.Z` runs the version check, and `python3 -I bin/build-zip.py` builds the zip in `dist/`.
