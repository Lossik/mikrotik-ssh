<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Ssh\Tests\Live;

use Lossik\Mikrotik\Ssh\HostKeyException;
use Lossik\Mikrotik\Ssh\SshOptions;
use Lossik\Mikrotik\Ssh\SshTransport;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Medium;

/**
 * SshOptions::$fingerprints against the router: the signature of its host key has to verify on every release (RSA or
 * Ed25519, as the router has it), and the fingerprint a release prints itself has to be accepted as it stands.
 */
#[Group('live')]
#[Medium]
final class HostKeyLiveTest extends LiveTestCase
{
    private const FOREIGN = 'SHA256:ungWv48Bz+pBQUDeXa4iI7ADYaOWF3qctBD/YfIAFa0';

    public function testKeyOfTheRouterIsRefusedAgainstAForeignPinAndAcceptedWhenPinned(): void
    {
        // the router has answered a login: Env would otherwise retry the refused pin as a router that is still booting
        $this->transport();

        $pinned = $this->withPin($this->keyTheRouterSends());

        self::assertTrue($pinned->isOpen());
    }

    public function testFingerprintTheRouterPrintsIsAccepted(): void
    {
        $this->transport();
        $printed = $this->router()->rows('/ip/ssh/print')[0]['host-key-fingerprint'] ?? null;
        if ($printed === null) {
            self::markTestSkipped('This RouterOS does not print the fingerprint of its host key');
        }

        $pinned = $this->withPin($printed);

        self::assertTrue($pinned->isOpen());
    }

    private function withPin(string $fingerprint): SshTransport
    {
        $options = new SshOptions(port: $this->env->sshPort, responseTimeout: 8.0, fingerprint: $fingerprint);

        return $this->transport($this->env->user, $this->env->password, $options);
    }

    private function keyTheRouterSends(): string
    {
        try {
            $this->withPin(self::FOREIGN);
        } catch (HostKeyException $e) {
            return $e->fingerprint;
        }
        self::fail('Connected to the router although another key is pinned');
    }
}
