# PayPal Checkout for OXID

PayPal checkout integration for OXID eShop 6.1 and above.

## Documentation

* Official [German PayPal Checkout for OXID 6.1 to 6.2 documentation](https://docs.oxid-esales.com/modules/paypal-checkout/de/1.3/)
* Official [German PayPal Checkout for OXID 6.3 to 6.5 documentation](https://docs.oxid-esales.com/modules/paypal-checkout/de/2.6/)
* Official [German PayPal Checkout for OXID from 7.0 documentation](https://docs.oxid-esales.com/modules/paypal-checkout/de/3.5/)
* Official [English PayPal Checkout for OXID 6.1 to 6.2 documentation](https://docs.oxid-esales.com/modules/paypal-checkout/en/1.3/)
* Official [English PayPal Checkout for OXID 6.3 to 6.5 documentation](https://docs.oxid-esales.com/modules/paypal-checkout/en/2.6/)
* Official [English PayPal Checkout for OXID from 7.0 documentation](https://docs.oxid-esales.com/modules/paypal-checkout/en/3.5/)

Technical documentation in this repository: [docs/README.md](docs/README.md) - architecture, payment flows, order states, webhook system, UML diagrams and troubleshooting.


## Branch Compatibility

* b-7.0.x module branch is compatible with OXID eShop compilation 7.0, 7.1, 7.2, 7.3, 7.4
* b-6.3.x module branch is compatible with OXID eShop compilation 6.3, 6.4, 6.5
* b-6.1.x module branch is compatible with OXID eShop compilation 6.1, 6.2

## Install for OXID

* see Official documentation

## Install for O3-Shop

The module requires `o3-shop/paypal-client` in the version named in `LATEST_CLIENT_TAG`
(`^1.0`). Both packages are on Packagist, so no extra `repositories` entry is needed:

```
composer require o3-shop/paypal-checkout
```

Release order: tag the client version from `LATEST_CLIENT_TAG` first, then release the
module whose `composer.json` requires it. A module tag that requires an untagged client
version cannot be installed.

## Upgrading from the module id `osc_paypal`

Up to v1.7.0 the module was installed to `source/modules/osc/paypal` under the module id
`osc_paypal`. From the next release it is installed to `source/modules/o3-shop/paypal` under
the id `o3_paypal`.

`composer update` moves an existing installation by itself. The composer plugin installs the
module into the new directory, and the shop's post-update migration run executes the module
migration `Version20261206120000`. It does this in every shop that still has `osc_paypal`:

* copies all `osc_paypal` settings (credentials, sandbox mode, button and banner settings) to
  `o3_paypal`; the `osc_paypal` values win over anything already stored under `o3_paypal`;
* activates `o3_paypal` where `osc_paypal` is active (an inactive module stays inactive),
  then deactivates `osc_paypal`;
* removes the `osc_paypal` entries from `var/configuration/shops/<id>.yaml`, `oxconfig` and
  `oxtplblocks`;
* removes `source/modules/osc/paypal` (and `source/modules/osc/` if it is empty) and the
  module's old cache directory `<sCompileDir>/osc_paypal/`. A git checkout in the old
  directory is kept, and a directory that can't be removed is reported; remove those by hand.

Each step is printed in the output of `composer update` or `oe-eshop-db_migrate`, and written
to the shop log when its log level is `info`. When the move runs from a module activation (see
below), only the shop log records it.

**Until the move has run, PayPal Checkout does not work:** the old module entry stays active
but runs the new code (with the old templates), which reads its settings under `o3_paypal`. The move runs
automatically only on `composer update` in a project whose root `composer.json` runs
`OxidEsales\EshopCommunity\Core\MigrationsRunner::run` on `post-update-cmd` (O3-Shop
projects since v1.6.2), with a reachable database. Deployments that run `composer install`
from a lock file, build without a database, or have no such hook must run the migrations
right after deploying:

```
vendor/bin/oe-eshop-db_migrate migrations:migrate
```

Activating `o3_paypal` in the admin or with `oe:module:activate o3_paypal` runs the move too.
Run the migrations before `oe:module:apply-configuration`: until the move has run, that
command leaves `osc_paypal` active and `o3_paypal` inactive, as before the update.

If a run stops half way, the migration is not marked as done, and `o3_paypal` is activated
before `osc_paypal` is deactivated, so one of them stays active. Running the command above
again finishes the move, keeping the activation state, and also removes an old directory that
is still there. Every run copies the `osc_paypal` values again: settings changed under
`o3_paypal` between a stopped run and the rerun are overwritten.

The settings are read with the overrides from `var/configuration/environment/` applied, and
written to `var/configuration/shops/<id>.yaml` under `o3_paypal`, as any configuration save in
the shop does. The move logs a warning naming each overridden setting. Rename override keys
from `osc_paypal` to `o3_paypal` by hand, and check that no environment-only credentials ended
up in a versioned file.

If you deploy `var/configuration` from another machine, run the move on every target before
its yaml is replaced: the migration finds `osc_paypal` in the yaml only, so a target whose
deployed yaml no longer has it keeps `osc_paypal` active in its database. To repair such a
target, put its old `osc_paypal` entry back into `var/configuration/shops/<id>.yaml`, delete
the row `20261206120000` from `oxmigrations_oscpaypal` and run the migrations again.

Kept on purpose, so that existing orders, stored data and the webhooks registered at PayPal
keep working: the setting names (`oscPayPal...`), the tables `oscpaypal_order` and
`oscpaypal_trackingcarrier`, the `oxuser` columns `OSCPAYPAL...`, the migration table
`oxmigrations_oscpaypal`, the payment ids `oscpaypal_*`, the controller keys (including the
webhook URL `cl=oscpaypalwebhook`), the template names `modules/osc/paypal/*.tpl`, the
admin templates, the admin tab and the `OSC_PAYPAL_*` language keys.

## Limitations

* no limitations

## Merging Strategy

* The b-6.3.x branch is compatible with OXID6.3 to 6.5 and will not be merged automatically into the b-7.0.x branch
* if something changes in the b-6.3.x main branch, it must be ported to the b-7.0.x branch

## Running tests

Warning: Running tests will reset the shop.

#### Requirements
* Ensure test_config.yml is configured:
    ```
    partial_module_paths: o3-shop/paypal
    ```
    ```
    activate_all_modules: true
    run_tests_for_shop: false
    run_tests_for_modules: true
    ```

#### Run

Running phpunit tests:
```
vendor/bin/runtests
```

Running phpunit tests with coverage reports (report is generated in ``.../paypal/Tests/reports/`` directory):
```
XDEBUG_MODE=coverage vendor/bin/runtests-coverage
```

## CodeStyle commands ##
The following Composer commands are available for checking and maintaining code quality:
### PHP Mess Detector (PHPMD)
- `composer md` - Run PHPMD checks on locally modified files
- `composer md:commit` - Run PHPMD checks on files changed in the last commit

### PHPStan
- `composer stan` - Run static analysis checks on locally modified files
- `composer stan:commit` - Run static analysis checks on files changed in the last commit

### PHP CodeSniffer (PHPCS)
- `composer cs` - Run coding standards checks on locally modified files
- `composer cs:commit` - Run coding standards checks on files changed in the last commit

### Combined Checks
- `composer style` - Run all code quality checks (PHPMD, PHPStan, and PHPCS) on locally modified files
- `composer style:commit` - Run all code quality checks on files changed in the last commit

Each command has two variants:
- Default version checks files that have local modifications but haven't been committed
- `:commit` suffix version checks only the files that were changed in the most recent commit

These commands help maintain consistent code quality by checking:
- Code style and formatting (PHPCS)
- Potential problems and complexity issues (PHPMD)
- Type safety and potential bugs (PHPStan)
