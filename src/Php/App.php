<?php

declare(strict_types=1);

namespace TlaPhp\Php;

/**
 * The application as those who use it meet it: a scenario sends it requests, and routes, middleware, listeners,
 * security, controllers and the database layer do what they do in production. A method of a scenario gets it as
 * a parameter. `tla php` gives these methods their meaning; called for real, they only throw.
 */
final class App
{
    /** @return list<array{method: string, path: string, name: string, code: string}> what the application answers to, as its router says */
    public static function routes(): array
    {
        throw self::outside();
    }

    /** The same, for a user that is logged in: what the user provider finds it by (an email, for example), or the user itself. */
    public function as(string|int|object $user): self
    {
        throw self::outside();
    }

    /**
     * The same, with these headers in every request.
     *
     * @param array<string, string> $headers
     */
    public function with(array $headers): self
    {
        throw self::outside();
    }

    /** @param array<string, string> $headers */
    public function get(string $uri, array $headers = []): Answer
    {
        throw self::outside();
    }

    /**
     * @param array<mixed>|string|null $body an array is sent as JSON
     * @param array<string, string> $headers
     */
    public function post(string $uri, array|string|null $body = null, array $headers = []): Answer
    {
        throw self::outside();
    }

    /**
     * @param array<mixed>|string|null $body an array is sent as JSON
     * @param array<string, string> $headers
     */
    public function put(string $uri, array|string|null $body = null, array $headers = []): Answer
    {
        throw self::outside();
    }

    /**
     * @param array<mixed>|string|null $body an array is sent as JSON
     * @param array<string, string> $headers
     */
    public function patch(string $uri, array|string|null $body = null, array $headers = []): Answer
    {
        throw self::outside();
    }

    /**
     * @param array<mixed>|string|null $body an array is sent as JSON
     * @param array<string, string> $headers
     */
    public function delete(string $uri, array|string|null $body = null, array $headers = []): Answer
    {
        throw self::outside();
    }

    /**
     * Sends fields as a form of a page does.
     *
     * @param array<string, mixed> $fields
     * @param array<string, string> $headers
     */
    public function submit(string $uri, array $fields, string $method = 'POST', array $headers = []): Answer
    {
        throw self::outside();
    }

    /**
     * @param array<mixed>|string|null $body an array is sent as JSON
     * @param array<string, string> $headers
     */
    public function request(string $method, string $uri, array|string|null $body = null, array $headers = []): Answer
    {
        throw self::outside();
    }

    /**
     * Runs a command of the application's console, as a process of its own. It throws what the command throws.
     *
     * @param array<int|string, mixed> $arguments by their position, and options by their name: ['ana', '--force' => true]
     */
    public function command(string $name, array $arguments = []): Output
    {
        throw self::outside();
    }

    /**
     * What other servers answer to this process. Call it in boot() of the scenario to have it in every process.
     *
     * @param \Closure(string, string, array<string, mixed>): (array<mixed>|string|Answer) $answers gets the method, the
     *     address and the options of each request; an array is answered as JSON
     */
    public function http(\Closure $answers): self
    {
        throw self::outside();
    }

    /** A service of the application, as its container makes it for this process. */
    public function service(string $id): object
    {
        throw self::outside();
    }

    /** @return list<int> the status of every answer so far, of all processes */
    public static function answers(): array
    {
        throw self::outside();
    }

    private static function outside(): \LogicException
    {
        return new \LogicException('An App is for scenarios, which `tla php` runs');
    }
}
