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
            $data['url'] = $this->maskUrl($data['url']);
        }

        if (\is_array($data['headers'] ?? null)) {
            foreach ($data['headers'] as $name => $value) {
                $isAddress = 'referer' === Strings::lower((string) $name);
                $data['headers'][$name] = $isAddress && \is_array($value)
                    ? \array_map(fn (mixed $line): mixed => \is_string($line) ? $this->maskUrl($line) : $line, $value)
                    : $this->masker->mask($value, (string) $name);
            }
        }

        return $data;
    }

    private function maskUrl(string $url): string
    {
        $parts = \explode('?', $url, 2);

        return isset($parts[1]) ? $parts[0] . '?' . $this->masker->maskQuery($parts[1]) : $url;
    }

    private function readBody(Request $request): mixed
    {
        $fields = \array_replace_recursive($request->request->all(), $this->describeFiles($request->files->all()));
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
            return \sprintf('[JSON too long to read, %d bytes]', $size);
        }

        try {
            return $this->masker->mask(\json_decode($content, true, flags: \JSON_THROW_ON_ERROR | \JSON_BIGINT_AS_STRING));
        } catch (\JsonException $exception) {
            // Not the text itself, there is no telling what in it is a secret.
            return \sprintf('[invalid JSON: %s, %d bytes]', $exception->getMessage(), $size);
        }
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
