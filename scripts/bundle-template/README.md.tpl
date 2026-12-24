# {{Label}}

A bundle for [Kintai](https://github.com/AudricSan/Kintai) (`{{slug}}`).

## Development

You need a [Kintai](https://github.com/AudricSan/Kintai) clone with `composer install` done and an installed instance. This
bundle has no dependencies of its own. From this folder, replacing `../Kintai` with the path of your clone:

```bash
php ../Kintai/vendor/bin/phpunit                     # run the tests
php ../Kintai/scripts/dev-bundle.php . --watch       # install it in your Kintai and follow your changes
```

If the tests can't find Kintai, set the `KINTAI_PATH` environment variable to its folder.

## Rules

- PHP classes: only `kintai\Contract\…` and this bundle's own.
- Routes: `AuthMiddleware` and `PermissionMiddleware` on every group, and a `permission:` on every route.
- Translations: keys start with `{{prefix}}_`, in English, French and Japanese.
- Views: no `onclick=`, no `style="…"`, no `<script>` without a nonce. The browser blocks them silently.

`tests/ContractTest.php` checks the first three, the CI checks the views. Full guide:
[Creating a Bundle](https://github.com/AudricSan/Kintai/wiki/Creating-a-Bundle).

## Releasing

1. Change the version in `bundle.json` and in `src/{{Studly}}Bundle.php`.
2. Rename `## [Unreleased]` to `## [X.Y.Z]` in `CHANGELOG.md`.
3. Merge into `main`: the `Release` workflow creates the `vX.Y.Z` tag and its GitHub Release.
