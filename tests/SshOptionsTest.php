<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Ssh\Tests;

use Lossik\Mikrotik\Ssh\SshOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SshOptionsTest extends TestCase
{
    /** SHA-256 of the empty string, as `ssh-keygen -l` writes a fingerprint and as hex digits. */
    private const BASE64 = 'SHA256:47DEQpj8HBSa+/TImW+5JCeuQeRkm5NMpJWZG3hSuFU';

    private const HEX = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    /** SHA-256 of 'abc'. */
    private const OTHER = 'SHA256:ungWv48Bz+pBQUDeXa4iI7ADYaOWF3qctBD/YfIAFa0';

    /**
     * @return iterable<string, array{string|list<string>|null, list<string>|null}>
     */
    public static function acceptedFingerprints(): iterable
    {
        yield 'none: the host key is not verified' => [null, null];
        yield 'as ssh-keygen prints it' => [self::BASE64, [self::BASE64]];
        yield 'base64 with its padding' => [self::BASE64 . '=', [self::BASE64]];
        yield 'hex' => [self::HEX, [self::BASE64]];
        yield 'hex in upper case' => [strtoupper(self::HEX), [self::BASE64]];
        yield 'several, for a key that is being replaced' => [[self::OTHER, self::HEX], [self::OTHER, self::BASE64]];
    }

    /**
     * @param string|list<string>|null $given
     * @param list<string>|null $expected
     */
    #[DataProvider('acceptedFingerprints')]
    public function testFingerprintIsKeptInTheFormSshKeygenPrints(string|array|null $given, ?array $expected): void
    {
        self::assertSame($expected, (new SshOptions(fingerprint: $given))->fingerprints);
    }

    /**
     * A pin that can never match, or none at all, must not look like "no verification asked for".
     *
     * @return iterable<string, array{mixed}>
     */
    public static function refusedFingerprints(): iterable
    {
        yield 'an empty list' => [[]];
        yield 'an empty string' => [''];
        yield 'an MD5 fingerprint' => ['MD5:d4:1d:8c:d9:8f:00:b2:04:e9:80:09:98:ec:f8:42:7e'];
        yield 'base64 without the SHA256: prefix' => [substr(self::BASE64, 7)];
        yield 'one character short' => [substr(self::BASE64, 0, -1)];
        yield 'hex one digit short' => [substr(self::HEX, 1)];
        yield 'a line end' => [self::HEX . "\n"];
        yield 'one of the list is not a fingerprint' => [[self::BASE64, null]];
    }

    #[DataProvider('refusedFingerprints')]
    public function testAnythingElseIsRefusedWhenTheOptionsAreBuilt(mixed $given): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SshOptions(fingerprint: $given); // @phpstan-ignore argument.type
    }
}
