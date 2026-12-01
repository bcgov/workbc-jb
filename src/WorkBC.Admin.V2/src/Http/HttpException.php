<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Http;

/** Thrown anywhere in a request to return a JSON error with a specific status code. */
final class HttpException extends \RuntimeException
{
    /** @param array<string,string> $fieldErrors */
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly array $fieldErrors = [],
    ) {
        parent::__construct($message);
    }

    /** @param array<string,string> $fieldErrors */
    public static function validation(array $fieldErrors): self
    {
        return new self(422, (string) (reset($fieldErrors) ?: 'Validation failed'), $fieldErrors);
    }

    public static function notFound(string $message = 'Not found'): self
    {
        return new self(404, $message);
    }
}
