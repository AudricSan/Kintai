# Coffee fund, the example bundle

A small but complete [Kintai](https://github.com/AudricSan/Kintai) bundle: who put money in the coffee jar, and how much
each store has. It is the finished result of the tutorial
[Your first bundle](https://github.com/AudricSan/Kintai/wiki/Your-First-Bundle), and Kintai's own tests run it, so it always
matches the current code.

| To see | Open |
|---|---|
| Menu entry, permissions, service registration | `src/CoffeeFundBundle.php` |
| Protected web and API routes | `routes.php` |
| Store scope, form, audit log | `src/Controllers/Web/CoffeeFundController.php` |
| A paginated API endpoint | `src/Controllers/Api/ContributionController.php` |
| Table, model, repository | `database/migrations/`, `src/Models/`, `src/Repositories/` |
| A view without inline scripts or styles | `Views/index.php`, `public/css/` |
| Tests with the real Kintai classes | `tests/` |

From the root of Kintai:

```bash
php vendor/bin/phpunit -c examples/kintai-bundle-coffee-fund/phpunit.xml   # run its tests
php scripts/dev-bundle.php examples/kintai-bundle-coffee-fund --watch      # try it in your Kintai
```

To start your own bundle, don't copy this folder: run `php scripts/new-bundle.php my-feature --name="My feature"`.
