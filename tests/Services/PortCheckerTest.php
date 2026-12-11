<?php

namespace KodaInit\Tests\Services;

use KodaInit\Services\PortChecker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PortCheckerTest extends TestCase
{
    /** @var resource|null A socket keeping a port busy during the test. */
    private $server = null;

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            fclose($this->server);
        }

        parent::tearDown();
    }

    #[DataProvider('validPorts')]
    public function testParsesValidPorts(string $value, int $expected): void
    {
        $this->assertSame($expected, PortChecker::parse($value));
    }

    public static function validPorts(): iterable
    {
        yield 'plain'       => ['8888', 8888];
        yield 'surrounded'  => ['  9000 ', 9000];
        yield 'lowest'      => ['1', 1];
        yield 'highest'     => ['65535', 65535];
        yield 'leading 0'   => ['08080', 8080];
    }

    #[DataProvider('invalidPorts')]
    public function testRejectsInvalidPorts(string $value, string $message): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        PortChecker::parse($value);
    }

    public static function invalidPorts(): iterable
    {
        yield 'empty'      => ['', 'must be a number'];
        yield 'text'       => ['http', 'must be a number'];
        yield 'negative'   => ['-1', 'must be a number'];
        yield 'decimal'    => ['80.5', 'must be a number'];
        yield 'with host'  => ['127.0.0.1:80', 'must be a number'];
        yield 'zero'       => ['0', 'between 1 and 65535'];
        yield 'too high'   => ['65536', 'between 1 and 65535'];
    }

    public function testDetectsABusyPort(): void
    {
        $port = $this->occupyPort();

        $this->assertTrue((new PortChecker())->isInUse($port));
    }

    public function testDetectsAFreePort(): void
    {
        $port = $this->occupyPort();
        fclose($this->server);

        $this->assertFalse((new PortChecker())->isInUse($port));
    }

    public function testFindFreePortSkipsBusyAndExcludedPorts(): void
    {
        $busy = $this->occupyPort();

        $found = (new PortChecker())->findFreePort($busy, [$busy + 1]);

        $this->assertNotNull($found);
        $this->assertGreaterThan($busy + 1, $found);
    }

    public function testFindFreePortReturnsThePreferredPortWhenFree(): void
    {
        $port = $this->occupyPort();
        fclose($this->server);

        $this->assertSame($port, (new PortChecker())->findFreePort($port));
    }

    public function testAssertUsableRejectsAPortOfAnotherService(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('already used by another service of this project');

        (new PortChecker())->assertUsable(8888, [8888]);
    }

    public function testAssertUsableRejectsABusyPortAndSuggestsAnother(): void
    {
        $port = $this->occupyPort();

        try {
            (new PortChecker())->assertUsable($port);
            $this->fail('A busy port was accepted.');
        } catch (RuntimeException $e) {
            $this->assertMatchesRegularExpression(
                "/^Port {$port} is already in use on this machine\\. Try \\d+\\.$/",
                $e->getMessage()
            );
        }
    }

    /**
     * Listen on a random free port, as another program would, and return it.
     */
    private function occupyPort(): int
    {
        $this->server = stream_socket_server('tcp://0.0.0.0:0', $errorCode, $errorMessage);

        $this->assertNotFalse($this->server, "Could not open a test socket: {$errorMessage}");

        $address = stream_socket_get_name($this->server, false);

        return (int) substr($address, strrpos($address, ':') + 1);
    }
}
