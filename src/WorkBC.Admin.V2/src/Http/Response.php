<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Http;

final class Response
{
    /** @param array<string,string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers = [],
        /** When set, the file is streamed and then deleted instead of sending $body. */
        public readonly ?string $filePath = null,
    ) {
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self(
            $status,
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: 'null',
            ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'],
        );
    }

    public static function text(string $body, int $status = 200): self
    {
        return new self($status, $body, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    public static function redirect(string $url): self
    {
        return new self(302, '', ['Location' => $url, 'Cache-Control' => 'no-store']);
    }

    public static function download(string $filePath, string $filename, string $contentType): self
    {
        $ascii = preg_replace('/[^A-Za-z0-9 ._-]/', '_', $filename) ?? 'download';

        return new self(200, '', [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'attachment; filename="' . $ascii . '"',
            'Cache-Control' => 'no-store',
        ], $filePath);
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: same-origin');

        if ($this->filePath !== null) {
            header('Content-Length: ' . (string) filesize($this->filePath));
            readfile($this->filePath);
            @unlink($this->filePath);

            return;
        }
        echo $this->body;
    }
}
