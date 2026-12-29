<?php

declare(strict_types=1);

namespace WorkBC\TesterPortal;

final class Response
{
    /** @var list<array{name:string,value:string,maxAge:int}> */
    public array $cookies = [];

    /** @param array<string,string> $headers */
    public function __construct(public int $status, public string $body = '', public array $headers = [])
    {
    }

    public static function redirect(string $location): self
    {
        return new self(302, '', ['Location' => $location]);
    }

    /** @param array<string,mixed> $data */
    public static function json(int $status, array $data): self
    {
        return new self($status, json_encode($data, JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json']);
    }

    /** $maxAge 0 deletes the cookie. */
    public function withCookie(string $name, string $value, int $maxAge): self
    {
        $this->cookies[] = ['name' => $name, 'value' => $value, 'maxAge' => $maxAge];

        return $this;
    }

    public function send(bool $secureCookies): void
    {
        http_response_code($this->status);
        // Nothing here is cacheable: every page is per-user and CloudFront must never store one.
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }
        foreach ($this->cookies as $cookie) {
            setcookie($cookie['name'], $cookie['value'], [
                'expires' => $cookie['maxAge'] > 0 ? time() + $cookie['maxAge'] : 1,
                'path' => '/',
                'secure' => $secureCookies,
                'httponly' => true,
                // Lax still sends the cookie on the top-level redirect back from Keycloak.
                'samesite' => 'Lax',
            ]);
        }
        echo $this->body;
    }
}
