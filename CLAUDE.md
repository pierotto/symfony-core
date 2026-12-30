# symfony-core

Public Symfony bundle with a clock and a generic repository. Behaviour is described in `README.md`: every change of it belongs there too.

## Rules

- The repository is public. Never mention the projects that use the package, their clients or their problems, in code, tests, commits, issues or PRs.
- `Domain` depends on neither Symfony nor Doctrine, `Infrastructure` depends on `Domain`. `symfony/string` is allowed only inside `Domain\Utils\Strings`, its types never leave that class. The interfaces in `Domain\Identity` may name `Uuid` and `Ulid` of `symfony/uid`, they are plain values.
- `Domain\Money` is the only place that may use `brick/math` and `brick/money`. None of their types or exceptions leaves it.
- `ImageDecoder` reads images and `ImageProcessor` writes them, nothing else calls Imagick. None of its types or exceptions leaves the package. Every workaround for ImageMagick has a test that fails without it.
- Names, extensions and MIME types of image formats are in `ImageFormat`, other types in the constants of `ImageType`. Compare them exactly, only `max_pixels` applies to every type that starts with `image/`.
- Files that are not PHP and are needed at run time belong to `resources/`, only `ImageResources` knows their paths.
- The package uses its own `Strings` and `Numbers` for text and numbers, native functions only for bytes and for what they do not cover. Invalid UTF-8 from a client must not leave as an `InvalidUtf8Exception`.
- Files go through `symfony/filesystem`. A native call stays only where the component would lose a guarantee, and the code says which.
- Only what at least two applications use the same way belongs here. A single application's operation goes into its own subclass. `UuidIdTrait` is an exception, it is what new entities should use.
- A new method on an interface breaks its other implementations, so it is a minor version with a note. A changed result of an existing method is a major one.
- Everything in `SystemClock` that depends on the current time goes through `now()`, a subclass may override it.
- Date arithmetic is held against Carbon in the tests, including both changes of summer time.

## Commands

CI runs the tests, PHPStan and the coding standard on every pull request, with the oldest and the newest supported Symfony. Run them locally before opening one; PHP runs in Docker only:

```bash
docker build -t symfony-core-php .
docker run --rm -v "$PWD":/app symfony-core-php composer update
docker run --rm -v "$PWD":/app symfony-core-php composer test
docker run --rm -v "$PWD":/app symfony-core-php composer phpstan
docker run --rm -v "$PWD":/app symfony-core-php composer cs-fix
```

Tests named `MariaDb*Test` are skipped without a MariaDB. Run them whenever the class they test changes:

```bash
docker network create symfony-core-test
docker run -d --rm --name symfony-core-mariadb --network symfony-core-test --tmpfs /var/lib/mysql -e MARIADB_ROOT_PASSWORD=test -e MARIADB_DATABASE=test mariadb:11.8
docker run --rm --network symfony-core-test -e TEST_MARIADB_HOST=symfony-core-mariadb -v "$PWD":/app symfony-core-php composer test -- --filter MariaDb
docker rm -f symfony-core-mariadb && docker network rm symfony-core-test
```
