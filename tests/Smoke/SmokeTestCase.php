<?php

declare(strict_types=1);

namespace Tests\Smoke;

use PHPUnit\Framework\TestCase;

/**
 * Base of the smoke tests: HTTP calls against the osTicket of the smoke test
 * container (tests/Smoke/run.sh) and the API keys its setup created.
 *
 * The tests run inside that container, so requests come from 127.0.0.1, the
 * address the API keys are bound to.
 */
abstract class SmokeTestCase extends TestCase
{
    protected const BASE_URL = 'http://127.0.0.1/api';
    protected const OSTICKET_ROOT = '/var/www/html/';
    private const STATE_FILE = '/var/smoke/state.json';
    private const PLUGIN_SCRIPT = __DIR__ . '/osticket/plugin.php';

    /** @var array{keys: array{all: string, none: string}}|null */
    private static ?array $state = null;

    /**
     * API key with every permission of the plugin
     */
    protected static function keyWithAllPermissions(): string
    {
        return self::state()['keys']['all'];
    }

    /**
     * Valid API key without any permission
     */
    protected static function keyWithoutPermissions(): string
    {
        return self::state()['keys']['none'];
    }

    /**
     * @return array{keys: array{all: string, none: string}}
     */
    private static function state(): array
    {
        if (self::$state === null) {
            $json = @file_get_contents(self::STATE_FILE);
            if (!is_string($json)) {
                self::fail('Smoke test state missing; run tests/Smoke/run.sh');
            }
            self::$state = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        }

        return self::$state;
    }

    /**
     * Send a request to osTicket's API
     *
     * A body is sent with the content type of the URL extension (.json or
     * .xml) unless $headers names one.
     *
     * @param string $path Path below /api, e.g. /tickets/search.json
     * @param array<string, string> $headers Extra headers
     */
    protected static function request(
        string $method,
        string $path,
        ?string $key = null,
        ?string $body = null,
        array $headers = []
    ): Response {
        if ($body !== null && !isset($headers['Content-Type'])) {
            $extension = pathinfo((string)parse_url($path, PHP_URL_PATH), PATHINFO_EXTENSION);
            $type = ['json' => 'application/json', 'xml' => 'application/xml'][$extension] ?? null;
            if ($type !== null) {
                $headers['Content-Type'] = $type;
            }
        }

        $curl = curl_init(self::BASE_URL . $path);
        $sendHeaders = [];
        if ($key !== null) {
            $sendHeaders[] = 'X-API-Key: ' . $key;
        }
        foreach ($headers as $name => $value) {
            $sendHeaders[] = $name . ': ' . $value;
        }

        $responseHeaders = [];
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $sendHeaders,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }

        $content = curl_exec($curl);
        if (!is_string($content)) {
            self::fail(sprintf('%s %s failed: %s', $method, $path, curl_error($curl)));
        }

        return new Response(
            (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
            $responseHeaders,
            $content
        );
    }

    /**
     * Run an action of tests/Smoke/osticket/plugin.php
     */
    protected static function pluginAction(string ...$arguments): string
    {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(self::PLUGIN_SCRIPT)
            . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1';
        exec($command, $output, $status);
        $text = implode("\n", $output);
        if ($status !== 0) {
            self::fail('plugin.php ' . implode(' ', $arguments) . ' failed: ' . $text);
        }

        return $text;
    }

    /**
     * Create a ticket through the plugin's create route and return its number
     *
     * @param array<string, mixed> $fields Fields besides the defaults
     */
    protected static function createTicket(string $subject, array $fields = []): string
    {
        $response = self::request('POST', '/tickets.json', self::keyWithAllPermissions(), json_encode([
            'alert' => false,
            'autorespond' => false,
            'source' => 'API',
            'name' => 'Smoke Tester',
            'email' => 'smoke.tester@example.com',
            'subject' => $subject,
            'message' => 'Created by the smoke test.',
        ] + $fields, JSON_THROW_ON_ERROR));

        self::assertSame(201, $response->status, 'Ticket not created: ' . $response->body);
        $number = trim($response->body);
        self::assertNotSame('', $number);

        return $number;
    }

    /**
     * Assert the JSON error body {"error":true,"message":...}
     */
    protected static function assertJsonError(int $status, Response $response): void
    {
        self::assertSame($status, $response->status, $response->body);
        self::assertStringStartsWith('application/json', $response->contentType());
        $data = $response->json();
        self::assertTrue($data['error'] ?? null, $response->body);
        self::assertIsString($data['message'] ?? null);
        self::assertNotSame('', $data['message']);
    }

    /**
     * Assert the XML error body <response><error>true</error><message>...</message></response>
     */
    protected static function assertXmlError(int $status, Response $response): void
    {
        self::assertSame($status, $response->status, $response->body);
        self::assertStringStartsWith('application/xml', $response->contentType());
        $xml = $response->xml();
        self::assertSame('response', $xml->getName());
        self::assertSame('true', (string)$xml->error);
        self::assertNotSame('', (string)$xml->message);
    }

    /**
     * A subject no other ticket of the run has, so search finds exactly one
     */
    protected static function uniqueSubject(string $prefix): string
    {
        return $prefix . ' ' . bin2hex(random_bytes(6));
    }
}
