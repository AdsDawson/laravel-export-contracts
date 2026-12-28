# Contributing

Use a current PHP 8.2+ installation with BCMath, iconv, PDO SQLite, XML and Composer 2. Fork the project, create a topic branch and run the standalone tests.

```sh
composer install
composer validate --strict
composer test
php -d memory_limit=32M tests/large.php
```

## Exercise a real application

Start at the package root. Use PHP 8.3 or newer for Laravel 13. For Laravel 12, substitute `^12.0`.

```sh
package="$PWD"
app=$(mktemp -d)
composer create-project laravel/laravel "$app" '^13.0' --no-scripts
cd "$app"
cp .env.example .env
php artisan key:generate
composer config repositories.export-contracts path "$package"
composer require --dev 'dawsonyweb/laravel-export-contracts:*@dev'
cp "$package/tests/Feature/ExportDownloadTest.php" tests/Feature/
php artisan test tests/Feature/ExportDownloadTest.php
```

For Pest, copy `tests/Feature/ExportPestTest.php` to the same location in a Pest project with this package installed and run `vendor/bin/pest tests/Feature/ExportPestTest.php`.

## Propose a change

Describe the export rule and show the failure with a minimal fictional fixture. Add tests for both a passing case and a regression. Do not include production data, secrets, dependency trees or generated application files. Keep reported values redacted. Update the schema, guide and examples together when behavior changes. Use [private reporting](SECURITY.md) for security concerns.

Contributions are provided under the repository's MIT licence.
