<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Sentry;

use Pierotto\SymfonyCore\Domain\Utils\Strings;
use Sentry\Event;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * For `sentry.options.before_send`: adds the body of the request to the event, without secrets.
 */
final readonly class SentryRequestData
{
    /**
     * Decoding many small values takes fifty times the memory of the body, and PHP may be out of it already.
     */
    private const int MAX_BYTES = 500_000;

    /**
     * The masker shows a text of 1000 characters whole and JSON may write a character as `\ud83d\ude00`.
     */
    private const int MAX_TEXT_BYTES = 12_000;

    /**
     * What ends a text in JSON, starts an escape or must not be in a text at all.
     */
    private const string TEXT_STOPS = "\"\\\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F";

    /**
     * Half of a surrogate pair is an error.
     */
    private const string UNICODE_ESCAPE = '~\G\\\\u(?:d[89ab][\da-f]{2}\\\\ud[c-f][\da-f]{2}|(?!d[89a-f])[\da-f]{4})~i';

    /**
     * The start of a decoded body, a sign of UTF-8 may be there first.
     */
    private const string JSON = '~^(?:\xEF\xBB\xBF)?[\s+]*+[\[{"]~';

    /**
     * PHP turns a space inside a name into an underscore.
     */
    private const string JSON_NAME = '~^[\s_]*+\{|"~';

    public function __construct(
        private RequestStack $requestStack,
        private RequestDataMasker $masker,
    ) {
    }

    public function __invoke(Event $event): Event
    {
        return $this->addTo($event);
    }

    /**
     * The SDK throws the whole event away when this fails.
     */
    public function addTo(Event $event): Event
    {
        try {
            $data = $this->maskAddress($event->getRequest());
            $request = $this->requestStack->getMainRequest();
            $body = null === $request ? null : $this->readBody($request);
            if (null !== $body) {
                $data['data'] = $body;
            }

            $event->setRequest($data);
        } catch (\Throwable $exception) {
            // The address may hold a secret too, so nothing of the request is kept.
            $event->setRequest(['data' => \sprintf('[not readable: %s]', $exception::class)]);
        }

        return $event;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function maskAddress(array $data): array
    {
        if (\is_string($data['query_string'] ?? null)) {
            $data['query_string'] = $this->masker->maskQuery($data['query_string']);
        }

        if (\is_string($data['url'] ?? null)) {
            $data['url'] = $this->masker->maskUrl($data['url']);
        }

        if (\is_array($data['headers'] ?? null)) {
            foreach ($data['headers'] as $name => $value) {
                $isAddress = 'referer' === Strings::lower((string) $name);
                $data['headers'][$name] = $isAddress && \is_array($value)
                    ? \array_map(fn (mixed $line): mixed => \is_string($line) ? $this->masker->maskUrl($line) : $line, $value)
                    : $this->masker->mask($value, (string) $name);
            }
        }

        return $data;
    }

    private function readBody(Request $request): mixed
    {
        $fields = \array_replace_recursive($request->request->all(), $this->describeFiles($request->files->all()));
        if ($this->isJsonSentAsForm($request, $fields)) {
            // PHP does not keep the content of a multipart form.
            $size = \strlen($request->getContent());

            return \sprintf('[JSON sent as a form, %d bytes]', 0 === $size ? (int) $request->headers->get('Content-Length') : $size);
        }

        if ([] !== $fields) {
            return $this->masker->mask($fields);
        }

        $content = $request->getContent();
        if ('' === $content) {
            return null;
        }

        $type = (string) $request->headers->get('Content-Type');
        $size = \strlen($content);
        if (1 !== \preg_match('~^application/(?:[\w.-]+\+)?json\b~i', $type)) {
            return \sprintf('[%s, %d bytes]', '' === $type ? 'no Content-Type' : $type, $size);
        }

        if ($size > self::MAX_BYTES) {
            $content = $this->describeLongTexts($content);
            if (null === $content) {
                return \sprintf('[JSON too long to read, %d bytes]', $size);
            }
        }

        try {
            return $this->masker->mask(\json_decode($content, true, flags: \JSON_THROW_ON_ERROR | \JSON_BIGINT_AS_STRING));
        } catch (\JsonException $exception) {
            // Not the text itself, there is no telling what in it is a secret.
            return \sprintf('[invalid JSON: %s, %d bytes]', $exception->getMessage(), $size);
        }
    }

    /**
     * Never copies a long text, not even to measure it: a photo would take its size in memory once more.
     *
     * @return string|null null when the rest is still too long, or a mistake inside a text would be lost
     */
    private function describeLongTexts(string $json): ?string
    {
        if (!\mb_check_encoding($json, 'UTF-8')) {
            return null;
        }

        $short = '';
        $copied = 0;
        $position = 0;
        while (false !== $start = \strpos($json, '"', $position)) {
            if (\strlen($short) + $start - $copied > self::MAX_BYTES) {
                return null;
            }

            $end = $this->findEndOfText($json, $start + 1);
            if (null === $end) {
                return null;
            }

            $position = $end + 1;
            $length = $end - $start - 1;
            // A name stays, it tells whether the value is a secret.
            if ($length > self::MAX_TEXT_BYTES && ':' !== ($json[$position + \strspn($json, " \t\r\n", $position)] ?? '')) {
                $short .= \substr($json, $copied, $start - $copied) . \sprintf('"[text, %d bytes]"', $length);
                $copied = $position;
            }
        }

        return \strlen($short) + \strlen($json) - $copied > self::MAX_BYTES ? null : $short . \substr($json, $copied);
    }

    /**
     * @return int|null null for a text that is not closed or that JSON does not allow
     */
    private function findEndOfText(string $json, int $position): ?int
    {
        while (true) {
            $position += \strcspn($json, self::TEXT_STOPS, $position);
            if ('"' === ($json[$position] ?? '')) {
                return $position;
            }

            if ('\\' !== ($json[$position] ?? '')) {
                return null;
            }

            if (1 === \strspn($json, '"\\/bfnrt', $position + 1, 1)) {
                $position += 2;
            } elseif (1 === \preg_match(self::UNICODE_ESCAPE, $json, $matches, offset: $position)) {
                $position += \strlen($matches[0]);
            } else {
                return null;
            }
        }
    }

    /**
     * PHP drops a field whose name starts with a bracket, so a list shows only in the content. A multipart form
     * shows only in the names.
     *
     * @param array<mixed> $fields
     */
    private function isJsonSentAsForm(Request $request, array $fields): bool
    {
        // An application may put the names of another body among the fields, and those can be anything.
        if (1 !== \preg_match('~^\s*+(?:application/x-www-form-urlencoded|multipart/form-data)~i', (string) $request->headers->get('Content-Type'))) {
            return false;
        }

        if (\array_any(\array_keys($fields), static fn (int|string $name): bool => 1 === \preg_match(self::JSON_NAME, (string) $name))) {
            return true;
        }

        // Only the start, a large form would take the memory twice.
        $start = (string) \stream_get_contents($request->getContent(true), 1000);

        return 1 === \preg_match(self::JSON, \rawurldecode($start));
    }

    /**
     * @param array<mixed> $files
     *
     * @return array<mixed>
     */
    private function describeFiles(array $files): array
    {
        return \array_map(fn (mixed $file): mixed => match (true) {
            \is_array($file) => $this->describeFiles($file),
            $file instanceof UploadedFile => \sprintf('[file %s, %s, error %d]', $file->getClientOriginalName(), $file->getClientMimeType(), $file->getError()),
            default => null,
        }, $files);
    }
}
