# Symfony core

Building blocks that layered Symfony applications otherwise copy from one another:

- a clock with date arithmetic that tests can freeze
- the seconds of a `Retry-After` header
- the key of a client for a limit by IP address
- a generic Doctrine repository that only reads
- a transaction that locks, saves and cleans up after a failure
- work that waits for the commit of a transaction
- a cache of public pages that shows no old data after an edit
- the identifier of an entity as an integer, a UUID or a ULID
- the time of creation and of the last edit filled in by itself
- functions for working with text and numbers
- a text from the user in `LIKE`, without its wildcards
- exact decimal numbers and money
- a timeout for SMTP servers that do not respond
- skipping scheduled tasks missed by a long time
- a batch in which one bad record does not stop the others
- the body of a request in Sentry, without secrets
- accepting, checking and storing uploaded files
- processing uploaded images and making their variants

## Installation

Requires PHP 8.5 and Symfony 8.1.

```bash
composer require pierotto/symfony-core
```

Without Symfony Flex, add `Pierotto\SymfonyCore\SymfonyCoreBundle` to `config/bundles.php`. It must be the first bundle when you set the [timezone](#timezone).

`Domain` holds what the domain of an application may use, it knows neither Symfony nor Doctrine. The only exceptions are `symfony/string`, used inside [`Strings`](#strings), and the types of `symfony/uid` in the interfaces of an [identifier](#identifier). `Infrastructure` holds the implementations to extend.

## Timezone

```yaml
# config/packages/symfony_core.yaml
symfony_core:
    timezone: Europe/Prague # or '%env(APP_TIMEZONE)%'
```

The bundle makes it PHP's default timezone when the kernel boots, so the clock, Doctrine and plain PHP all use it. An environment variable is read at that moment, one build of an application can run in several timezones.

With the option set, the bundle must be the first one in `config/bundles.php`. Symfony Flex adds it further down, so move the line:

```php
// config/bundles.php
return [
    Pierotto\SymfonyCore\SymfonyCoreBundle::class => ['all' => true],
    Symfony\Bundle\FrameworkBundle\FrameworkBundle::class => ['all' => true],
    // …
];
```

Bundles boot in this order and `FrameworkBundle` already creates loggers. Monolog would keep the server's timezone in them. In any other order the container build fails with an `InvalidConfigurationException`.

- Without the option PHP keeps the timezone it has and the order of bundles does not matter.
- A value that is not a timezone identifier, an empty one included, stops the boot with an `InvalidConfigurationException`.
- Code that runs before the kernel boots, or without it, still has the timezone from `php.ini`.
- Calls of `date_default_timezone_set()` in `public/index.php` and `bin/console` can be deleted.
- Doctrine stores a `datetime` without its timezone. Another timezone than the one the data was written in shifts the existing values.

## SMTP timeout

A mail server that accepts the connection and stays silent blocks the sender for PHP's `default_socket_timeout`, 60 seconds by default. With `symfony/mailer` installed, set a shorter limit for all SMTP transports:

```yaml
# config/packages/symfony_core.yaml
symfony_core:
    smtp_timeout: 5 # seconds, or '%env(float:SMTP_TIMEOUT)%'
```

It covers `smtp` and `smtps`, every transport in `framework.mailer`, every server inside `failover` and `roundrobin`, and SMTP transports of third-party bridges such as Gmail. Transports that send over an HTTP API are left alone.

- A `timeout` in the DSN wins: `smtp://localhost:25?timeout=20`. Symfony 8.1 ignores it on its own, with this option set it works there too.
- The limit applies to each wait, for the connection and for every response, not to sending as a whole. With `failover` each silent server takes its own.
- Without the option nothing changes.
- A value that is not a positive number stops the boot with an `InvalidConfigurationException`, an environment variable included. It is read when the kernel boots. A text that `float:` or `int:` cannot convert fails there too, with Symfony's own exception.
- Without `symfony/mailer`, or with `framework.mailer` disabled, the container build fails with an `InvalidConfigurationException`. The transport `null://null` is fine. For an environment with the mailer disabled, unset the option:

```yaml
when@test:
    symfony_core:
        smtp_timeout: ~
```

## Missed scheduled tasks

After an outage a stateful schedule of `symfony/scheduler` runs everything it missed, however late. A morning reminder would go out in the evening and then again the next morning. Set how late a task may start:

```yaml
# config/packages/symfony_core.yaml
symfony_core:
    scheduler_max_delay: 3600 # seconds, or '%env(int:SCHEDULER_MAX_DELAY)%'
```

A later run is skipped with a warning in the log and the task waits for its next one. A task that gives the same result at any time, such as monthly invoices, can be done late:

```php
use Pierotto\SymfonyCore\Domain\Scheduler\CatchUpMissedRun;

#[AsCommand('app:invoice:generate')]
#[AsCronTask('0 6 1 * *')]
#[CatchUpMissedRun]
final class GenerateInvoicesCommand
```

- The attribute belongs on the class of the command, of the service with the task, or of the message. A command is recognized by the name or alias in `#[AsCommand]` or in its `console.command` tag, not by one set in `configure()`. In a `RunCommandMessage` of your own write global options such as `--env test` after that name.
- The delay is measured when a worker takes the task from the schedule. A run that waits for another long task in the same worker counts as late too.
- The time a task then spends in another transport, or in the failure one, does not count.
- The warning has the name of the command, without its arguments, the service with its method, or the class of the message.
- Every missed run has its own warning. With `processOnlyLastMissedRun(true)` on the schedule only the last one is considered.
- Without the option nothing changes and the attribute does nothing.
- A value that is not a positive whole number stops the boot with an `InvalidConfigurationException`, an environment variable included.
- With the option set and the scheduler not installed or not enabled, the container build fails with an `InvalidConfigurationException`. For such an environment set it to `~`.

## Batch

A scheduled task often goes through records that do not depend on each other. One that fails must not stop the rest:

```php
use Pierotto\SymfonyCore\Domain\Batch\BatchInterface;

$result = $this->batch->run(
    $this->orderRepository->findExpiredIds($this->clock->now()),
    function (int $id): int {
        $order = $this->orderRepository->findOne($id);

        return $this->transaction->run(function () use ($order): int {
            if (!$order->isExpired($this->clock->now())) {
                return 0; // paid since the list was read
            }

            $order->cancel();

            return 1;
        }, $order);
    },
    'Order {id} could not be cancelled.',
);

return 0 === $result->failed ? Command::SUCCESS : Command::FAILURE;
```

- **The list only says what to look at.** Give it ids, `int`, `string`, `Ulid` or `Uuid`, load the record inside the work and check there that it still needs it.
- **A failure** is logged as an error with the given message and with `id` and `exception` in the context, and counted in `$result->failed`. The entity manager works again for the next record, also after a failed `flush()`. After that, and after any failure inside `TransactionInterface`, it is a new one with the filters of the configuration. When the work depends on a filter switched at run time, switch it inside the work.
- **A transaction the work did not end** is rolled back and the record counts as failed, even without an exception.
- **After every record** all entities are detached, those loaded before the batch too. What a skipped or a failed record changed and did not save is lost.
- **`$result->done`** adds up what the work returns: 0 for a skipped record, more when one record stands for several things. Work that returns nothing counts as 1.
- **Every record saves on its own.** Do not wrap the batch in a transaction. Inside the work `flush()`, [`TransactionInterface`](#transaction) or both can be used.
- A generator can end the batch by returning, for example when its time is up. An exception it throws is not caught and the result is lost.

Some failures make the rest pointless, such as an exhausted quota of another service. Name their exceptions, subclasses count too:

```php
$result = $this->batch->run($ids, $work, 'Page {id} could not be measured.', QuotaExceededException::class);

if (null !== $result->stoppedBy) {
    // the exception, the records after it were not touched
}
```

The record that stopped the batch counts neither as done nor as failed. The stop is logged as a warning.

Nothing is repeated and nothing is locked. It uses the default entity manager and works also in `Application`, the interface knows nothing about Doctrine.

## Request data in Sentry

An error often depends on what the user sent. The SDK of Sentry can attach the body of the request, but it hides a field by any part of its name, so `residence` disappears because of `sid` and `author` because of `auth`. A body that is too long it leaves out whole. This service attaches it instead:

```yaml
# config/packages/sentry.yaml
sentry:
    options:
        max_request_body_size: none # the service below adds the body
        before_send: Pierotto\SymfonyCore\Infrastructure\Sentry\SentryRequestData

# config/packages/symfony_core.yaml, only when the usual fields are not enough
symfony_core:
    sentry:
        hidden_fields: [ticket, '=code']
        hidden_digits: [account number]
```

| What | In Sentry |
|---|---|
| a password, a token, a secret, a key of an API, a one-time code named `otp` or `pin` | `[hidden]`, an empty one stays empty |
| a birth number, a personal and a card number | `######/####`, letters stay, so a wrong value can be told |
| a user, a password and secret parameters in a value that is a URL | `https://[hidden]@host/a?token=[hidden]&page=2` |
| a text over 1000 characters, such as a photo in base64 | its start and its length |
| a text over 12 kB in JSON over 500 kB | only its size in the JSON, `[text, 600000 bytes]` |
| a list over 100 items | the first 100 and the number of the rest |
| data over 100 kB in total | shortened more, Sentry would refuse the whole event |
| an uploaded file | its name and type |
| JSON that is broken or over 500 kB even without its long texts, JSON sent as a form, another type of body | the reason and the size |
| a name of a field over 100 characters | its size |
| everything else, names, e-mails and addresses included | as it came |

- Names are compared by whole words: `password` covers `newPassword` and `user[password_again]`, `pin` does not cover `shipping`. Add the names your application uses. `=code` is only a field with that whole name, not a `countryCode`. A name that ends with `id` is a record, not a secret.
- The address of the request, its query string and the headers are masked by the same names. A secret in the path is not, neither is one in a message of an exception or in a breadcrumb. A filter of your own that hides those has to stay.
- Of HTTP Basic the user stays readable, the password and the whole of HTTP Digest do not.
- JSON sent as a form is told by the start of the body, or by a name that starts with `{` or contains `"`. JSON in a value of a usual field, and another text sent as a form, such as XML, are not looked for and a secret in them stays readable.
- A URL is a value that starts with a scheme and `//`, or with a slash, an encoded one too. Its parameters and its fragment are masked, and so is a URL inside them. A URL in the middle of a text is not looked for. Parameters over 50 kB are hidden whole. A password that is not encoded may be missed, whole or a part of it, where it reads as another part of a URL: `user:12/34@host` as a port and a path, `user:a@b?c=d@host` as a parameter.
- In JSON over 500 kB a mistake inside a text, such as an upload cut off in the middle, is reported as too long too.
- Personal data goes to Sentry. Say so in the records of processing, and give access only to those who need it.
- An application with a `before_send` of its own injects the service and calls `$this->sentryRequestData->addTo($event)`.

## Uploads

Accepts a file, checks it and stores it in a local directory. Needs `symfony/mime`. Every kind of file has its own profile:

```yaml
# config/packages/symfony_core.yaml
symfony_core:
    uploads:
        avatar:
            max_size: 5M
            mime_types: [image/jpeg, image/png, image/webp, image/heic]
            max_pixels: 40000000 # optional
            directory: '%kernel.project_dir%/public/media'
            path: 'avatar/{shard}/{hash}'
```

A profile is a service, `#[Target]` picks it by its name:

```php
public function __construct(
    #[Target('avatar')] private UploadInterface $avatarUpload,
) {
}

$file = $this->avatarUpload->accept(UploadSource::base64($content, 'Me.png'));
// … write a database row, nothing is stored yet
$stored = $this->avatarUpload->store($file);
$stored->path; // avatar/3f/3f9c….png
$stored->pathWithoutExtension; // avatar/3f/3f9c…

$this->avatarUpload->delete($stored->path);
```

`UploadInterface`, `UploadSource`, `AcceptedFile` and `StoredFile` are in `Pierotto\SymfonyCore\Domain\Upload`. Both files also have `extension`, `mimeType`, `size` and `originalName`.

| Option | Value | Environment variable |
|---|---|---|
| `max_size` | bytes, or a number with `K`, `M` or `G` | yes |
| `mime_types` | exact types, no wildcards | no |
| `max_pixels` | width times height, images only, null does not check it | yes |
| `directory` | absolute path, set together with `path` | yes |
| `path` | [template](#path) without an extension, set together with `directory` | no |

- `5M` is 5 × 1024 × 1024 bytes, as in `upload_max_filesize` of `php.ini`. In the `File` constraint of Symfony the same text means 5,000,000.
- An invalid option fails the container build with an `InvalidConfigurationException`, one from an environment variable stops the boot.

### Accepting

| Source | Input |
|---|---|
| `UploadSource::base64($content, $originalName)` | base64, alone or in a `data:` URL |
| `UploadSource::path($path, $originalName)` | an existing local file, which is only read and must stay until it is stored |
| `UploadedFileSource::from($uploadedFile)` | Symfony's `UploadedFile`, from `Pierotto\SymfonyCore\Infrastructure\Upload` |

- The type is detected from the content. The original name and the type sent by the client decide nothing. The extension follows from the detected type: `jpg` for `image/jpeg`.
- The size of base64 is calculated before decoding, a file exactly at the limit passes. Decoding works in chunks and writes to a temporary file.
- The temporary file is deleted with the last reference to the `AcceptedFile`, after an exception or a fatal error too. So an `AcceptedFile` cannot be serialized into a queue.
- Store an accepted file with the profile that accepted it.

`symfony/mime` detects types with `fileinfo`. List the types it returns, not the ones you expect:

- A CSV is `text/csv` or `text/plain`, depending on its separators, columns and rows. Allow both. The extension of the second one is `txt`.
- An office document whose archive has an unusual order of files is `application/zip`. Allowing that type allows any archive.
- An SVG may contain scripts. Do not allow it for files from strangers that are served from your domain.

`max_pixels` reads the dimensions from the header, the image is not decoded. HEIC and AVIF have their own reader, because `getimagesize()` fails for photos composed of more than 16 tiles. For them the largest image in the file counts. An image without readable dimensions is refused, for example an SVG without a size in pixels. Frames of an animation are not counted.

#### Without storing

Leave out both `directory` and `path` when the application only checks the file and keeps its content elsewhere, for example encrypted in a database:

```yaml
symfony_core:
    uploads:
        contract:
            max_size: 10M
            mime_types: [application/pdf]
```

```php
$file = $this->contractUpload->accept(UploadSource::base64($content, 'Contract.pdf'));
$content = file_get_contents($file->path); // while $file exists
```

- `accept()` checks the same as in any other profile.
- `store()` and `delete()` throw an `UploadStorageMissingException` with the name of the profile.
- Only one of the two options, or an `image` section without them, fails the container build. A null does not count as left out, it is an invalid value.

### Path

| Placeholder | Value |
|---|---|
| `{hash}` | 32 random hexadecimal characters |
| `{hash:12}` | the first 12 of them, any number from 1 to 32 |
| `{shard}` | the first 2 of them |
| `{slug}` | slug of the original name without its extension, at most 100 characters, `file` when nothing is left |
| any other, such as `{ownerId}` | passed to `store()` |

```php
// path: '{ownerId}/{recordId}'
$upload->store($file, ['ownerId' => 5, 'recordId' => 12]); // 5/12.pdf
```

- Own values may contain only ASCII letters, digits, `-` and `_`, at most 100 characters. Anything else, a missing value and an unknown one throw an `InvalidUploadPathException`. Nothing is replaced silently, two owners could end up with one path.
- An existing file is never overwritten, not even by two concurrent writers. With `{hash}` or `{shard}` in the template another hash is tried, otherwise `store()` throws a `FileAlreadyExistsException`.
- There is no numbering such as `photo-2`: numbers of deleted files would be used again and cached under the old content. Use `{slug}-{hash:12}`.

### Storage

- New directories are writable by the group regardless of `umask`, so the web server and a console user of the same group can both manage them. Existing directories keep their permissions. Files follow `umask`.
- `delete()` takes the path with the extension. A missing file is not an error. Emptied directories stay.
- A path outside the directory throws an `InvalidUploadPathException`. That includes a symlink in it that leads elsewhere. The directory itself may be a symlink. Deleting a symlink leaves its target.

### Images

With an `image` section, `store()` saves a processed original and `ImageVariantsInterface` makes smaller variants of it. Needs the PHP extension `imagick`:

```yaml
symfony_core:
    uploads:
        avatar:
            # … the options above, max_pixels is required
            image:
                max_width: 4000
                formats: [original, webp, avif]
                variants:
                    list: { width: 500, scales: [1, 2] }
                    detail: { width: 1600, height: 1200 }
```

```php
public function __construct(
    #[Target('avatar')] private UploadInterface $avatarUpload,
    #[Target('avatar')] private ImageVariantsInterface $avatarVariants,
) {
}

$stored = $this->avatarUpload->store($file);
// Now or later in a queue, the path is all it needs.
$this->avatarVariants->make($stored->path);

$image = $this->avatarVariants->find($stored->path);
$image->width; // of the original, also height
foreach ($image->variants as $variant) {
    $variant->path; // avatar/3f/3f9c…_list@2x.webp
    $variant->width; // 1000, also height, name, scale and format
    $variant->format->mimeType(); // image/webp
}

$this->avatarUpload->delete($stored->path); // the variants too
```

| Option | Value | Default |
|---|---|---|
| `format` | `jpeg`, `png`, `webp` or `avif`, converts every original | null, keeps the format |
| `max_width`, `max_height` | larger originals are shrunk | null |
| `keep_original` | stores the original untouched, **with its metadata such as the GPS position** | false |
| `quality` | 1 to 100 for `jpeg`, `webp` and `avif` | 85, 80 and 60 |
| `variant_path` | [template](#variants) without an extension | `{path}_{variant}{scale}` |
| `formats` | formats of the variants, `original` is the one of the original | `[original]` |
| `skip_full_size` | does not make a variant with the dimensions of the original | false |
| `variants` | by name: `width`, `height`, `scales`, `formats` instead of those above | none |

None of them can use an environment variable.

#### Original

- It is turned according to EXIF, or to the rotation inside HEIC and AVIF, and loses all metadata: EXIF with the position, XMP, IPTC and comments. `StoredFile` describes the processed file, so its size, type and extension may differ from the accepted one.
- HEIC becomes JPEG. Transparent areas become white in JPEG.
- Colours are converted to sRGB and saved without a profile, also from Display P3, Adobe RGB and CMYK. The depth is 8 bits. A PNG with a palette becomes a full-colour one, which may be larger.
- Only the first frame of an animation is kept.
- An image that cannot be decoded throws an `UnreadableImageException` from `store()`. The end of a JPEG may be missing, ImageMagick fills it with grey.
- Files of other types, such as a PDF, are stored as they are and have no variants. GIF, SVG, TIFF, BMP and other images that are not processed must have a profile of their own.

#### Variants

| Placeholder | Value |
|---|---|
| `{path}` | path of the original without its extension |
| `{folder}` | folder of the original, only when `path` ends with a fixed name such as `{hash}/original` |
| `{variant}` | name of the variant |
| `{scale}` | empty for the scale 1, `@2x` for 2, up to `@4x` |

- `width` and `height` are a box the image fits into, nothing is cropped. Without both the variant has the full size.
- Nothing is enlarged. A smaller original gives a variant of its own dimensions, or none with `skip_full_size`. A scale over 1 is made only when the original is large enough for it.
- `make()` makes only the missing files, `make($path, overwrite: true)` all of them. Use the second one after a change of the quality or dimensions.
- `make()` may be repeated, interrupted and run twice at once. Each file appears complete or not at all.
- When a variant fails, the others are still made. Then an `ImageVariantsException` with the `$failures` is thrown, so a queue tries again and only the failed ones remain.
- An original deleted or replaced before the end throws a `StoredFileNotFoundException` and leaves no new files. In a queue this one and an `UnreadableImageException` are not worth another attempt, unless your application replaces files under the same path.
- `find()` returns only existing files and reads their headers each time. It is null when the original is missing or is not an image.

Two images never share a variant, so `store()` refuses some paths:

- A name that could be a variant of another image, such as `photo_thumb` next to `photo`, throws an `InvalidUploadPathException`. Choose a separator the names cannot contain: `{slug}` never has `_`, and `{slug}-{hash:12}` is safe with any.
- Images that differ only in the extension, and a path where some variants are left, throw a `FileAlreadyExistsException`. Delete the previous image first.

`delete()` removes the variants of the configured names in all formats and scales, also those no longer configured. Files made under another name or `variant_path` stay, because they could belong to another original. Delete them before you change the configuration. The same applies to originals stored before you added this section: check that none is named like a variant of another one.

#### Server

- The container build checks the configuration. The extension and the codecs of ImageMagick are tried when they are used first, `accept()` included, because the container may be built on another machine. A missing one throws an `ImageProcessingException` that names it. ImageMagick may list HEIC and still not decode it: on Debian and Ubuntu it needs `libheif-plugin-libde265`, and `libheif-plugin-aomenc` to write AVIF.
- Use ImageMagick 7. Version 6.9.12, which Ubuntu 24.04 has, works too but ignores the `quality` of WebP.
- Only the decoder of the detected type runs, whatever the content claims to be. `max_pixels` is checked in the header and again after decoding.
- While it reads an image, ImageMagick is limited to its dimensions, for HEIC and AVIF with a margin for their tiles. That limit belongs to the whole process, so it is returned right after. A thread-safe PHP, where other threads would see it, keeps the limits of the server. Set the limits of memory in its `policy.xml`.

### Exceptions

All extend `Pierotto\SymfonyCore\Domain\Exception\UploadException`. Those the sender can fix also extend `RejectedFileException`:

| Exception | Reason |
|---|---|
| `FileTooLargeException` | over `max_size` or a limit of PHP, `$maxBytes` is null for the limit of a form |
| `EmptyFileException` | empty or not sent |
| `IncompleteUploadException` | only a part arrived |
| `InvalidBase64Exception` | not base64 |
| `UnsupportedFileTypeException` | the detected `$mimeType` is not allowed |
| `UnreadableImageException` | dimensions cannot be read, or the image cannot be decoded, then with a `$reason` for the log |
| `TooManyPixelsException` | over `max_pixels`, has `$width`, `$height` and `$maxPixels` |

The others:

| Exception | Reason |
|---|---|
| `FileAlreadyExistsException` | the path is taken |
| `InvalidUploadPathException` | the path is not allowed |
| `FileStorageException` | a file or a directory cannot be read or written |
| `ImageProcessingException` | the server cannot process the image |
| `ImageVariantsException` | some variants failed, `$failures` has an exception for each path |
| `StoredFileNotFoundException` | `make()` did not find the original |

`UploadStorageMissingException` is a `\LogicException` and does not extend `UploadException`: the application called `store()` or `delete()` on a profile [without storing](#without-storing).

## Clock

Inject `Pierotto\SymfonyCore\Domain\Clock\ClockInterface`. It extends the PSR-20 clock and always returns a plain `\DateTimeImmutable`:

```php
$expiresAt = $this->clock->addDays($this->clock->now(), 14);
```

- `now()` is in PHP's default timezone. Calculations keep the timezone of their input.
- Seconds, minutes and hours are elapsed time. Days, months and years move the date and keep the time of day.
- Months overflow as in PHP: 31 January plus one month is 3 March.

Conversions keep the moment and change only the timezone:

```php
$this->clock->toUtc($dateTime);
$this->clock->toDefaultTimezone($dateTime);
$this->clock->toTimezone($dateTime, 'America/New_York');
```

`parseUtc()` reads text that another system stores in UTC and returns it in the default timezone. An offset in the text wins over UTC:

```php
$this->clock->parseUtc('2027-07-01 12:00:00'); // 14:00 in Europe/Prague
```

`parseDate()` reads a date from outside. It accepts only an existing date written as `YYYY-MM-DD` and returns its midnight in the default timezone. Anything else throws an `\InvalidArgumentException`:

```php
$this->clock->parseDate('2027-02-28'); // 2027-02-28 00:00
$this->clock->parseDate('2027-02-30'); // \InvalidArgumentException
```

`createFromFormat()` checks only the format. A date that does not exist moves on as in PHP, 30 February becomes 2 March.

Tests freeze it with Symfony's `ClockSensitiveTrait`:

```php
self::mockTime('2027-03-01 08:00');
```

An application that needs more operations extends both the interface and the class:

```php
interface ClockInterface extends \Pierotto\SymfonyCore\Domain\Clock\ClockInterface
{
    public function nextWorkday(\DateTimeImmutable $dateTime): \DateTimeImmutable;
}

#[AsAlias(ClockInterface::class)]
class AppClock extends \Pierotto\SymfonyCore\Infrastructure\Clock\SystemClock implements ClockInterface
{
    // …
}
```

## Identifier

| Interface for the domain | Trait for the entity | Column |
|---|---|---|
| `HasIntIdInterface` | `IntIdTrait` | `INT AUTO_INCREMENT` |
| `HasUuidInterface` | `UuidIdTrait` | `BINARY(16)`, or the native type of the database |
| `HasUlidInterface` | `UlidIdTrait` | the same |

The interfaces are in `Pierotto\SymfonyCore\Domain\Identity`, the traits in `Pierotto\SymfonyCore\Infrastructure\Orm\Mapping`. The last two need `symfony/uid` and `symfony/doctrine-bridge`.

- `hasId()` tells whether there is an identifier. `getId()` before that is an error, it never returns null.
- Doctrine takes an integer away once a removed entity is flushed. Read it before, for example for a log.
- An integer comes with `flush()`, a UUID and a ULID already with `persist()`.
- `getObjectId()` is the identifier as a text, or null. Without serialization groups the serializer of Symfony shows it as `objectId`.
- `HasIdInterface` is common to all of them, for code that takes any entity.

Take a UUID for a new entity whose identifier leaves the application, in a URL or an API. Symfony makes version 7, which is ordered by time like a ULID, and it is a standard that databases and other languages know. Keep the kind an existing table has: another one would change every address. Neither is a secret, both tell when the record was created.

The traits have no `setId()`. An identifier set in the constructor would be replaced without a word on `persist()`, and an event created before that would carry one that does not exist. Write such an entity yourself and implement the interface.

## Timestamps

An entity that implements an interface from `Pierotto\SymfonyCore\Domain\Timestamp` gets its times when Doctrine saves it. They come from the [clock](#clock), so tests can freeze them. The traits add the columns and the methods:

```php
use Pierotto\SymfonyCore\Infrastructure\Orm\Mapping\CreatedAtTrait;
use Pierotto\SymfonyCore\Infrastructure\Orm\Mapping\IntIdTrait;
use Pierotto\SymfonyCore\Infrastructure\Orm\Mapping\UpdatedAtTrait;

#[ORM\Entity]
class Article implements ArticleInterface // extends HasIntIdInterface, CreatedAtInterface, UpdatedAtInterface
{
    use CreatedAtTrait;
    use IntIdTrait;
    use UpdatedAtTrait;

    #[NotAnEdit]
    #[ORM\Column(type: Types::INTEGER)]
    private int $views = 0;
}
```

Both columns are nullable, for rows older than the column. `RequiredCreatedAtTrait` is `CreatedAtTrait` with a column that is not. When a column of yours has another name, write the property and the methods into the entity instead of the trait, the interface is what counts.

The interfaces declare the getters as `?\DateTimeImmutable`. Leave the null out in your own getter when the entity always has the value.

| Implements | On `persist()` | On an edit |
|---|---|---|
| `CreatedAtInterface` | `createdAt` | nothing |
| `UpdatedAtInterface` | `updatedAt` | `updatedAt` |
| both | `createdAt`, `updatedAt` stays null until the first edit | `updatedAt` |

- A value set before `persist()` is overwritten. To keep one, for example in an import, set it after. `updatedAt` then lasts until the next edit.
- `#[NotAnEdit]` marks a property whose change is not an edit. When nothing else changed, `updatedAt` stays. On an embedded object it covers all its columns, inside its class a single one.
- A change of a many-to-many collection is an edit of the entity that owns it. An item removed and added again is not. After `clear()`, or with a new collection in the property, Doctrine writes all the rows again, so that is an edit even with the same items.
- Items of a one-to-many collection are records of their own, adding or replacing them does not touch the parent.
- When an `onFlush` listener of yours changes only a many-to-many collection, it must run before the one of the package, otherwise `updatedAt` stays. The order does not matter for fields.
- DQL and SQL updates bypass Doctrine's events, so they set nothing.
- An entity without these interfaces gets no times. The package listens to `preUpdate` though, so Doctrine computes the changes of every updated entity once more before it saves them. A field that an `onFlush` listener changed without `recomputeSingleEntityChangeSet()` is then saved, without a `preUpdate` listener it would not be.

## Retry-After

`Pierotto\SymfonyCore\Domain\RateLimit\RetryAfter` counts the seconds for the header from the moment a limiter of `symfony/rate-limiter` returned:

```php
$limit = $this->loginLimiter->create(ClientKey::fromIp($request->getClientIp()))->consume();
if (!$limit->isAccepted()) {
    throw new TooManyRequestsHttpException(RetryAfter::seconds($limit->getRetryAfter()));
}
```

- A part of a second counts as a whole one, so a client that waits is not refused again. A window of an hour may therefore give 3601.
- A compound limiter does not promise that: a refused attempt also takes from those of its limiters that accepted it, so the client may be refused again.
- A moment that has passed gives 0, never a negative number.
- It takes only the moment, so the package does not need `symfony/rate-limiter`.

It reads the real time, not the [clock](#clock). The limiters of Symfony call `microtime()` and cannot be given a clock, so with a clock frozen in a test the difference would be days or years. For the same reason use it only for a moment from a limiter, not for one computed by the clock.

## Client of a rate limit

`Pierotto\SymfonyCore\Domain\RateLimit\ClientKey` says who a limit by IP address counts as one client. Use it for every such limit:

```php
$limit = $this->contactLimiter->create(ClientKey::fromIp($request->getClientIp()))->consume();
```

A client with IPv6 usually has a whole /64 network. With the full address as the key it takes another one for each attempt and the limit never stops it.

| Address | Key |
|---|---|
| `203.0.113.7` | `203.0.113.7` |
| `2001:db8:1:2:3:4:5:6` | `2001:db8:1:2::/64` |
| `::ffff:203.0.113.7`, IPv4 written as IPv6 | `203.0.113.7` |
| null, an empty text and anything that is not an address | `unknown` |

- It takes a text, so code that does not know the request can use it too. The address must come without a port and brackets, as `Request::getClientIp()` returns it.
- Behind a proxy set `framework.trusted_proxies`, otherwise every visitor has the address of the proxy.
- Clients without an address share one limit.
- A key made of more parts takes it as one of them: `ClientKey::fromIp($ip) . '|' . $email`.
- `login_throttling` of a current Symfony counts networks on its own.
- It is a key for a limiter, not an anonymized address. An IPv4 address stays whole.

## Strings

`Pierotto\SymfonyCore\Domain\Utils\Strings` wraps `symfony/string`, so an application does not use the component directly. Plain types go in and out:

```php
Strings::trimToNull("  \n");                     // null
Strings::truncate('Příliš žluťoučký kůň', 10);   // 'Příliš…'
Strings::slug('Příliš žluťoučký kůň');           // 'prilis-zlutoucky-kun'
Strings::slug('Müller & Söhne', 'de');           // 'mueller-soehne'
```

| Method | Result | Non-breaking space |
|---|---|---|
| `isBlank(?string $text): bool` | true for null, an empty text and whitespace only | is whitespace |
| `trimToNull(?string $text): ?string` | trimmed text, null when nothing is left | trimmed |
| `length(string $text): int` | number of characters | counts as one |
| `cut(string $text, int $limit): string` | the first `$limit` characters | kept |
| `lower(string $text): string`, `upper(string $text): string` | changed case, diacritics included | kept |
| `trimLower(string $text): string` | trimmed and lowercase | trimmed |
| `collapseWhitespace(string $text): string` | trimmed, any run of whitespace is one ordinary space | becomes an ordinary space |
| `removeWhitespace(string $text): string` | no whitespace at all | removed |
| `truncate(string $text, int $limit): string` | whole words and `…`, at most `$limit` characters in total | does not separate words |
| `ascii(string $text): string` | text without diacritics, `?` for a character with no equivalent | becomes an ordinary space |
| `slug(string $text, ?string $locale = null): string` | lowercase ASCII letters and digits joined by `-` | becomes `-` |

- Every method throws an `InvalidUtf8Exception`, an `\InvalidArgumentException`, for invalid UTF-8.
- A character is a Unicode code point, as in `mb_strlen()` and in a `VARCHAR(n)` column of a UTF-8 database. An emoji composed of several code points counts as several and `cut()` can split it.
- Whitespace is all Unicode whitespace, the narrow non-breaking space included, plus the NUL byte and the byte order mark. Native `trim()` leaves a non-breaking space in place.
- `truncate()` returns a text that fits unchanged. From a longer one it first trims the whitespace around it. When the first word does not fit, it is cut inside. A limit of 1 leaves only `…`.
- `cut()` and `truncate()` return an empty text for a zero or negative limit.
- `ascii()` and `slug()` without a locale give the same result on any server, with and without the `intl` extension. The price is that they do not transliterate other scripts such as Cyrillic.
- `slug()` with a locale gives the same result as `AsciiSlugger` of `symfony/string` in lowercase. `Müller & Söhne` is `muller-sohne` without a locale, `muller-and-sohne` in `en` and `mueller-soehne` in `de`, variants such as `de_AT` included. An empty locale is the same as none.
- With a locale other scripts are transliterated too, but the result depends on the `intl` extension: `Кафе Пушкин` in `en` is `kafe-puskin` with it, without it the result is up to `iconv` of the server. Do not add or remove the extension under stored slugs. The German rules for umlauts do not need it.
- Adding a locale to a call or changing it changes the slugs, so keep it the same for stored ones.
- `slug()` returns an empty text when nothing is left, for example for an emoji alone. Check it before using the slug in a URL.

For bytes, such as a size limit or binary data, use native `strlen()` and `substr()`.

## Search with LIKE

In `LIKE` a `%` means anything and a `_` any character. Put into a pattern as it came, `jan_novak` also finds `janXnovak` and `%` alone finds everything. `Pierotto\SymfonyCore\Infrastructure\Orm\LikePattern` makes a pattern in which the text means only itself:

```php
$queryBuilder
    ->andWhere('c.name LIKE :name')
    ->setParameter('name', LikePattern::contains($search));
```

| Call | Pattern for `50%` |
|---|---|
| `contains($text)` | `%50\%%` |
| `startsWith($text)` | `50\%%` |
| `endsWith($text)` | `%50\%` |

- The result is a value of a parameter. Do not put it into the text of a query.
- An empty text matches every row that is not null. Leave the condition out when there is nothing to search for.
- Upper and lower case and accents are up to the collation of the column. Where it tells the case apart, use `LOWER(c.name) LIKE :name` with `LikePattern::contains(Strings::lower($search))`.
- The text is not trimmed or split into words.
- MariaDB, MySQL and PostgreSQL escape with a backslash on their own. SQLite, and MariaDB and MySQL with `NO_BACKSLASH_ESCAPES`, have no escape character. There name another one, in the query and in the call. That works in every one of them:

```php
$queryBuilder
    ->andWhere("c.name LIKE :name ESCAPE '!'")
    ->setParameter('name', LikePattern::contains($search, '!'));
```

## Numbers

`Pierotto\SymfonyCore\Domain\Utils\Numbers` covers small operations on `int` and `float`. For amounts and exact decimals use [`Money` and `Decimal`](#money).

```php
Numbers::clamp(120, 0, 100);         // 100
Numbers::percent(7, 100);            // 7.0
Numbers::intOrNull('12.7');          // null
Numbers::fixed(50.5, 7);             // '50.5000000'
```

| Method | Result | `NaN` and infinity |
|---|---|---|
| `clamp(int\|float $value, int\|float $min, int\|float $max): int\|float` | the value, or the bound it exceeds | `NaN` stays, infinity becomes the bound |
| `ratio(int\|float $part, int\|float $whole): ?float` | `$part / $whole`, null when `$whole` is zero | as in PHP's division |
| `percent(int\|float $part, int\|float $whole): ?float` | `$part * 100 / $whole`, null when `$whole` is zero | as in PHP's division |
| `intOrNull(mixed $value): ?int` | a whole number, null for anything else | null |
| `floatOrNull(mixed $value): ?float` | a number, null for anything else | null |
| `fixed(float $number, int $decimals): string` | exactly `$decimals` places after a dot | `NotFiniteNumberException` |

- `clamp()` returns an `int` for three `int` arguments, otherwise a `float`. A `$min` greater than `$max` or a `NaN` bound throws an `InvalidRangeException`. PHP 8.6 has a native `clamp()`: it throws a `\ValueError` instead and returns the bound in its own type.
- `ratio()` and `percent()` do not round. A negative divisor is valid.
- `fixed()` rounds half away from zero. It has no thousands separator and no negative zero, `-0.001` with two places is `0.00`. A negative number of places throws an `InvalidScaleException`.
- `InvalidRangeException` and `NotFiniteNumberException` are `\InvalidArgumentException`s.

`intOrNull()` never drops a digit. For rounding, use `floatOrNull()` and round the result:

| Value | `intOrNull()` | `floatOrNull()` |
|---|---|---|
| `12.7`, `'12.7'` | null | `12.7` |
| `7.0`, `'7.0'` | `7` | `7.0` |
| `'+7'`, `'007'`, `" 7\n"` | `7` | `7.0` |
| `'1e3'` | null | `1000.0` |
| `'9223372036854775808'`, over `PHP_INT_MAX` | null | the nearest float |
| `'1e400'`, over the range of a float | null | null |
| `''`, `'1 000'`, `'12,5'`, `'12 px'`, a non-breaking space around | null | null |
| null, a boolean, an array, an object | null | null |

## Money

`Pierotto\SymfonyCore\Domain\Money\Decimal` is an exact decimal number, `Pierotto\SymfonyCore\Domain\Money\Money` an amount in an ISO 4217 currency. Both are immutable. They are built on `brick/math` and `brick/money`, but none of their types or exceptions gets out.

Nothing is rounded silently. Rounding takes PHP's `\RoundingMode`, and where it is optional, leaving it out throws a `RoundingRequiredException` once a digit would be lost.

```php
$net = Decimal::of('100')->divide('1.21', 4, \RoundingMode::HalfAwayFromZero);
$net->toString(4); // 82.6446
$net->toString(2); // RoundingRequiredException
$net->toString(2, \RoundingMode::HalfAwayFromZero); // 82.64
```

- `of()` and the operands take an `int`, a `Decimal` or a text such as `-12.50`. An exponent, a fraction, a space or a decimal comma throws an `InvalidDecimalException`.
- `fromFloat()` keeps 15 significant digits, so `0.1 + 0.2` is `0.3`. Digits before the decimal point always stay. `NaN` and infinity throw an `InvalidDecimalException`.
- `add()`, `subtract()` and `multiply()` are exact, only `divide()` and `round()` round. Multiply first and divide last to round once.
- `toString()` returns exactly the given number of places. `toInt()` refuses decimals without a rounding mode. `toFloat()` is as precise as a float.
- Values are compared, not their notation: `1.0` equals `1.00`. Use `isEqualTo()`, PHP's `==` may take two long numbers for equal.
- `Decimal::min()` and `Decimal::max()` return one of two, `Decimal::max($value, Decimal::zero())` cuts off negative values.

`Money` always has as many decimal places as its currency, two for CZK, none for JPY and three for KWD:

```php
$price = Money::of('1234.50', 'CZK');
$price->amount; // Decimal
$price->currency; // CZK
$price->toMinor(); // 123450
Money::ofMinor(123450, 'CZK'); // the same amount

Money::of('10.005', 'CZK'); // RoundingRequiredException
Money::of('10.005', 'CZK', \RoundingMode::HalfAwayFromZero); // 10.01

$price->multiply('0.15', \RoundingMode::HalfAwayFromZero); // 15 %
$price->divide(3, \RoundingMode::HalfAwayFromZero);
```

- Calculate a result with several steps on `$price->amount` and create the `Money` at the end. `Money` rounds after every step.
- Adding, subtracting and comparing different currencies throws a `CurrencyMismatchException`, a code outside ISO 4217 an `UnknownCurrencyException`.

`convertTo()` multiplies by a given rate and rounds once, to the places of the target currency or to a multiple of a step:

```php
$eur = Money::of('10.01', 'EUR');
$eur->convertTo('CZK', '25.125', \RoundingMode::HalfAwayFromZero); // 251.50
$eur->convertTo('CZK', '25.125', \RoundingMode::AwayFromZero, step: 1); // 252.00
```

A rate or a step that is not positive, a step finer than the currency and a rate other than 1 to the same currency throw an `InvalidConversionException`.

`format()` needs the PHP extension `intl`, without it or with an unknown locale it throws a `MoneyFormattingException`. Nothing else needs the extension, only [`Strings::slug()`](#strings) with a locale transliterates other scripts differently without it.

```php
$price->format('cs_CZ'); // 1 234,50 Kč
Money::of(1234, 'CZK')->format('cs_CZ', hideZeroDecimals: true); // 1 234 Kč
```

The spaces are the non-breaking ones of the locale. Large amounts keep all their digits, one whose whole part does not fit into an `int` throws a `NumberOutOfRangeException`.

All these exceptions extend `Pierotto\SymfonyCore\Domain\Exception\MoneyException`.

## Transaction

```php
use Pierotto\SymfonyCore\Domain\Transaction\TransactionInterface;

$paid = $this->transaction->run(function () use ($order): bool {
    if ($order->isPaid()) {
        return false;
    }

    $order->markPaid($this->clock->now());

    return true;
}, $order);

if ($paid) {
    $this->messageBus->dispatch(new OrderPaid($order->getId()));
}
```

`run()` calls the work inside one transaction, flushes, commits and returns its result. There is nothing to open or close by hand.

- **Locks.** The entities after the work are locked for writing in the order they are given and read again, before the work starts. Decide inside the work, a value read earlier may be out of date. Changes made to them before `run()` and not saved are lost, and an entity that is not saved yet cannot be locked. Only the given entities are read again: when you lock a parent to count its children, count them with a query. Always lock in the same order, otherwise two requests can block each other.
- **`readonly` in a locked entity.** Reading again writes into the existing object, `EntityManager::refresh()` does the same. A `readonly` property whose value differs ends with `LogicException: Attempting to change readonly property`:
  - A column that changes must not be `readonly`, use `private(set)`. The same goes for the properties of an `#[Embedded]` object, and its class must not be a `readonly class`: Doctrine does not replace the object, it rewrites its properties. It fails only when somebody changed the row meanwhile, so ordinary tests do not find it.
  - A column whose value is an object, such as `DateTimeImmutable`, `BigDecimal` or `Uuid`, must not be `readonly` even if it never changes, not even as the identifier. Doctrine compares with `!==` and the value read again is a new instance, so it fails every time.
  - A text, a number, a boolean, an enum or a relation to one entity that never changes may stay `readonly`.
- **A deleted row.** An `EntityNotFoundException` is thrown and the work does not start.
- **A failure.** Nothing is saved, the exception goes on, and all entities are detached: load them again before you continue. The entity manager and the connection work again, also after a failed `flush()` and after a deadlock, so a worker can go on with its next message. `isOpen()` therefore does not tell that something failed, catch the exception instead.
- **A run inside a run** belongs to the outer one and is saved with it. When the inner one fails, the outer one cannot be saved anymore: it ends with `EntityManagerClosed` even if it catches the failure. Write nothing after such a failure, not even with a query: after a deadlock there is no transaction to take it back.
- **Inside a transaction opened by other means**, `beginTransaction()` or `wrapInTransaction()`, a failure leaves the entity manager closed and whoever opened the transaction has to clean up. Convert the outer and the inner place together.
- **Nothing is repeated** after a deadlock, the `DeadlockException` is thrown on. In a message handler let the exception go, the retry of Messenger loads everything again.
- **Other systems.** Do not call them inside, the lock would wait for them and a rollback does not take the call back. Send a message to a broker after `run()`. A Messenger transport in the same database is the exception: dispatched inside, the message is saved together with the data.

In a transaction that has already read from the database, MariaDB refuses to lock a row somebody changed since. That is why the locks come first.

It uses the default entity manager. A single `flush()` is already a transaction of its own and does not need this.

## Work after the commit

A message sent inside a transaction is faster than its commit: the worker reads the old state, and after a rollback it works with a change that never happened. The same goes for a deleted file or a call to another service. Code that knows where the transaction ends does such work after it. A listener, or a class called from several places, does not know that:

```php
use Pierotto\SymfonyCore\Domain\Transaction\AfterCommitInterface;

$this->afterCommit->run(fn () => $this->messageBus->dispatch(new OrderPaid($id)));
```

Turn it on for every connection it is used with. Without that nothing changes for the connection and `run()` throws a `LogicException`:

```yaml
# config/packages/doctrine.yaml
doctrine:
    dbal:
        wrapper_class: Pierotto\SymfonyCore\Infrastructure\Orm\Transaction\AfterCommitConnection
        # with several connections: connections.<name>.wrapper_class
```

- **In a transaction** the work waits for the commit of the outermost one, then it is done in the order it was added. It does not matter who opened the transaction: `TransactionInterface`, `wrapInTransaction()`, `beginTransaction()` or a `flush()`.
- **Outside a transaction** it is done at once.
- **A rollback** and a closed connection discard it. A rollback of an inner transaction discards only what was added in that one.
- **A failed commit** of the outermost transaction forgets it: the work is neither done nor discarded. When the connection is lost in the middle of a commit, nobody knows whether the change is saved.
- **A failure** of the work is logged as an error and the rest goes on, outside a transaction too. The caller never learns about it, the change is already saved.
- **Every connection has its own work.** `run()` waits for the connection of the default entity manager, the second argument names another one: `$this->afterCommit->run($task, 'reporting')`.
- **It is only in memory.** When the process dies right after the commit, the work is lost. Save what must not get lost in the same transaction. A Messenger transport in the same database does that when the message is dispatched inside the transaction, so do not move such a dispatch here.

Work that has something to clean up after a rollback implements `AfterCommitTaskInterface`:

```php
final readonly class ReplaceFile implements AfterCommitTaskInterface
{
    // …

    public function run(): void
    {
        $this->upload->delete($this->oldPath);
    }

    public function discard(): void
    {
        $this->upload->delete($this->newPath);
    }
}
```

- The work must not save with the entity manager. When that fails, all entities are detached, but the failure is only logged and the caller does not learn that its next `flush()` saves nothing. Send a message to a queue, one handled synchronously has the same problem. A query on the DBAL connection is fine, also in `$connection->transactional()`: the first transaction is already over. `TransactionInterface` and `wrapInTransaction()` use the entity manager.
- Without an outer transaction, work added by `postPersist`, `preUpdate`, `postUpdate` or `postRemove` waits for the commit of the `flush()`. `prePersist`, `preRemove`, `preFlush` and `onFlush` come before its transaction starts, so work added there is done at once, before anything is saved. Collect it there, add it in `postFlush` and empty the list in `onClear` too, which Doctrine also calls after a failed `flush()`. Otherwise a worker adds it with its next message.
- With `auto_commit: false` a new transaction starts right after a commit, so the work already runs inside it. Such a connection is not supported.
- Only the methods of the DBAL connection are watched, not `COMMIT` or `SAVEPOINT` written as SQL. In MariaDB a change of the schema commits on its own too.
- A connection can have one wrapper, so it cannot be combined with `PrimaryReadReplicaConnection`.

**In tests** that run inside a transaction:

- `dama/doctrine-test-bundle` needs nothing. Its transaction is under the connection, so the commits of the application still run the work.
- With `beginTransaction()` in `setUp()` nothing is ever committed and the work is never done. Use the bundle above, or give the tested class an `AfterCommitInterface` that runs the work at once.

## Cache of public pages

A public page can take its data from a cache that has to be dropped after an edit. Deleting the entries is not enough: a request that read before the edit stores its old data after it, and nobody deletes that anymore. Here every key contains a random generation. An edit retires it, and a request keeps the one it started with, so what it stores late is never read again.

```yaml
# config/packages/symfony_core.yaml
symfony_core:
    public_page_cache: true # or with options:
    # public_page_cache:
    #     pool: cache.app
    #     lifetime: 86400 # seconds
```

It needs `symfony/cache` and is off by default, no service or listener is registered then.

```php
use Pierotto\SymfonyCore\Domain\Cache\InvalidatesPublicCacheInterface;
use Pierotto\SymfonyCore\Infrastructure\Cache\PublicPageCache;

interface ProductInterface extends InvalidatesPublicCacheInterface
{
}

final readonly class ProductPageProvider
{
    public function __construct(private PublicPageCache $publicPageCache, private ProductPageFetcher $productPageFetcher)
    {
    }

    public function get(string $slug): ProductPage
    {
        return $this->publicPageCache->get('product.' . $slug, fn (): ProductPage => $this->productPageFetcher->fetch($slug));
    }
}
```

- **An entry** may contain anything, also a part of the URL. When the function throws, nothing is stored. Store plain data, not entities, and do not read it in a request that changed an entity and did not save it.
- **An edit.** A `flush()` that adds, changes or deletes an entity with `InvalidatesPublicCacheInterface`, or changes only its collection, drops the whole cache. A query written in DQL or SQL does not, call `PublicCacheInvalidatorInterface::invalidate()` after it.
- **A request** gets its generation before the router, which may already load the entity of the page. A listener that loads content needs a priority below 160. A command or a message handler that fills the cache calls `holdGeneration()` first, before it loads any entity.
- **After its own edit** a process works with a generation nobody else sees, because its entities may be older than an edit made elsewhere. It ends with the next request or message. A command that edits the content therefore cannot fill the cache for visitors.
- **The pool** must be shared by all processes and servers. APCu, an array or a chain that contains them would keep the old generation in the others. The generation is read in every request, also in one that does not use the cache, so set a short timeout of the connection.
- **Old entries** are not deleted by an edit, they only expire. A pool in files deletes them only with `cache:pool:prune`, run it regularly.
- **After a deploy** the cache may hold objects of a class that has changed meanwhile. When the shape of the stored data changes, change the name of the entry too, such as `product.v2.`. After a migration that changed the content drop the cache, `cache.app` is the configured pool:

```bash
bin/console cache:pool:delete cache.app public_page_cache.generation
```

### In a transaction

A `flush()` inside a transaction is not a commit yet. The cache dropped at that moment is filled again with the old data, so hold it until the whole transaction is over:

```php
use Pierotto\SymfonyCore\Domain\Cache\PublicCacheInvalidatorInterface;

$this->publicCacheInvalidator->holdWhile(fn () => $this->transaction->run($work, $product));
```

- `holdWhile()` goes around the transaction, not inside it. It returns the result of the work and drops the cache only when the work changed public content.
- The middleware `doctrine_transaction` of Messenger commits only after the handler, where a hold cannot help: use a transaction in the handler instead.
- A `flush()` called in a Doctrine event such as `postPersist` runs inside the transaction of the outer `flush()`, so that one needs a hold too.
- A hold inside a hold leaves the cache to the outermost one.
- Do not read through the cache inside the work. It still returns the data from before the edit, and what it stores is visible to others before the commit.
- When the work fails, its exception goes on, even if the cache could not be dropped either.

### When the cache cannot be dropped

`PublicCacheNotDroppedException` is thrown by `holdWhile()`, or by a `flush()` without a transaction. The change is saved, do not repeat it. The pages may show the old data for up to `$exception->lifetime` seconds. The usual cause is a cache server that does not respond, or a command run by a user who may not write to the directory of the cache. Saving the same content again changes nothing and drops nothing, delete the generation with the command above.

- When a `flush()` throws it, all entities are detached: load them again before you continue.
- In a message handler catch it, otherwise Messenger repeats the work that is already saved.
- Put `holdWhile()` around a whole [batch](#batch). Otherwise every record drops the cache, and a saved one counts as failed when that is not possible. The pages stay old until the batch ends, or until they expire when the process dies in the middle. A failed drop at the end replaces the result of the batch, so keep the result in a variable set inside the hold.

It is always logged as an error, also when failed work replaces it with its own exception. In a transaction without `holdWhile()` the exception comes out of the inner `flush()` and rolls the transaction back, its message is not true then.

## Repository

```php
/** @extends GenericRepositoryInterface<OrderInterface> */
interface OrderRepositoryInterface extends GenericRepositoryInterface
{
    public function create(): OrderInterface;
}

/** @extends AbstractGenericRepository<OrderInterface> */
#[AsAlias(OrderRepositoryInterface::class)]
class OrderRepository extends AbstractGenericRepository implements OrderRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Order::class);
    }

    public function create(): OrderInterface
    {
        return new Order();
    }
}
```

- `findOneOrNull(int|string $id)` returns null for an unknown identifier and for a malformed UUID or ULID.
- `findOne(int|string $id)` throws `EntityNotFoundException` for the same. Its message names neither the class nor the identifier.
- `findByIds(array $ids)` returns the rows that exist, each once. Unknown and malformed identifiers are skipped, an empty list makes no query. An entity with a composite key is not supported, a list that is not empty throws a `MappingException` of Doctrine.
- All three let Doctrine's `ConversionException` through when the row exists but a column holds a value its type cannot read.
- `findAll()`

The result of `findByIds()` has no order and its keys mean nothing, not even when they look like a list. Repositories that already have their own `findByIds(array $ids): array` keep it, whether it returns a list or a map by identifier. When callers need a more precise type, declare it in the interface of the repository:

```php
/**
 * @param list<int> $ids
 *
 * @return list<OrderInterface>
 */
public function findByIds(array $ids): array;
```

Pass an `int` when the key is an integer. MySQL and SQLite read the text `12abc` as 12, so validate such input before it gets here.

There is no `save()` or `remove()`: persistence belongs to the use case and its entity manager.

### Not found

An `EntityNotFoundException` that reaches the kernel is a 404 logged as `info`, not a 500 logged as `critical`. The bundle sets it in `framework.exceptions`, for subclasses too. What the application sets there wins, each value on its own:

```yaml
# config/packages/framework.yaml
framework:
    exceptions:
        Pierotto\SymfonyCore\Domain\Exception\EntityNotFoundException:
            log_level: notice # the status stays 404
```

- An entry for a subclass wins over the bundle, an entry for a parent such as `\RuntimeException` does not.
- Symfony replaces the exception with a `NotFoundHttpException` when it logs it. A `kernel.exception` listener with a priority below 0 finds the original in `getPrevious()`.
- A tool that collects exceptions with its own listener instead of reading the log ignores the level. Exclude the exception in its configuration.

API Platform needs nothing more. It takes the status from the replaced exception, so `api_platform.exception_to_status` no longer matches `EntityNotFoundException`: delete that entry, and set any other status than 404 in `framework.exceptions`.
