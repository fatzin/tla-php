# Continuous integration

A scenario needs no database and no service, so it runs anywhere PHP does. `tla php` ends with a code other than 0 when a property is false.

## GitHub Actions

The action of this repository checks every file of `scenarios` that has an attribute of TLA-PHP. It shows what it finds beside the line in the pull
request, with the steps that lead to it, and in the summary of the job:

```yaml
name: Scenarios
on: [push, pull_request]
permissions:
  contents: read
jobs:
  scenarios:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'
          extensions: bcmath
          coverage: none
      - run: composer install --no-interaction --no-progress
      - uses: fatzin/tla-php@v0.1.0
```

| Input | Default | Meaning |
| --- | --- | --- |
| `paths` | `scenarios` | Files and directories, one per line |
| `arguments` | | Options for each `tla php`, such as `--crashes 1` |
| `working-directory` | `.` | Where the `composer.json` of the application is |
| `jobs` | `4` | How many files to check at the same time |
| `php-version` | | Sets up this version of PHP first, when no other step does |

It uses the TLA-PHP of the project, in `vendor/bin/tla`, and its own when there is none. It ends with the exit code of the first
file that failed.

Without the action:

```yaml
name: Scenarios
on: [push, pull_request]
jobs:
  scenarios:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'
          extensions: bcmath
          coverage: none
      - run: composer install --no-interaction --no-progress
      - run: vendor/bin/tla php scenarios
```

## PHPUnit

A test may check a scenario, a class or a file of functions, and fails with the report and its steps:

```php
use PHPUnit\Framework\TestCase;
use TlaPhp\PHPUnit\ChecksEveryOrder;

final class ScenariosTest extends TestCase
{
    use ChecksEveryOrder;

    public function testNobodyBuysWhatIsSoldOut(): void
    {
        self::assertHoldsInEveryOrder(__DIR__ . '/../scenarios/BuyScenario.php', '--crashes', '1');
    }
}
```

The options are those of `tla php`. The search may need more memory than a test usually has, so it raises the limit to 4 GB, or what `--memory` says, and puts it
back at the end.

For another test framework, or a bot, [call TLA-PHP from PHP](api.md).

## GitLab CI

```yaml
scenarios:
  image: php:8.4-cli
  before_script:
    - docker-php-ext-install bcmath
    - composer install --no-interaction --no-progress
  script:
    - vendor/bin/tla php scenarios
```

## Advice

- **A scenario for a bug you know** fails until the bug is fixed. Keep those in another directory, such as `scenarios/open`, and move them when they pass.
- **Several at the same time**: each file uses one core.

  ```bash
  find scenarios -name '*.php' -print0 | xargs -0 -n 1 -P 4 vendor/bin/tla php
  ```

- **Exit code 2** is a failure as well: the search was cut short, so the scenario says less than it seems to. Make it smaller.
- **The environment**: `.env` is read when it is there. Laravel needs its `APP_KEY`: `cp .env.example .env && php artisan key:generate` before `tla`. Where there is no `.env`, bind what the services need with `#[Bind('%env(NAME)%', 'value')]`, so that the result does not
  depend on the machine. Say `#[Scenario(database: 'postgres')]` when only `.env` names the database.
- **An update of TLA-PHP** may model more than before and find something new in code that did not change. Pin its version, and update it on purpose.
