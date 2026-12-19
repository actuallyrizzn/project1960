<?php
declare(strict_types=1);

namespace Project1960\CourtListener;

/**
 * PACER credentials for CourtListener recap-fetch (CL-I6).
 *
 * PACER enforces 180-day password rotation. Secrets are never exposed via
 * __toString() or __debugInfo().
 */
final class PacerCredentials
{
    public function __construct(
        public readonly string $username,
        public readonly string $password,
        public readonly ?string $clientCode = null,
    ) {
    }

    /**
     * @param array<string, string|null> $env
     */
    public static function fromEnv(array $env = []): ?self
    {
        if ($env !== []) {
            $user = $env['PACER_USERNAME'] ?? null;
            $pass = $env['PACER_PASSWORD'] ?? null;
            $code = $env['PACER_CLIENT_CODE'] ?? null;
        } else {
            $u = getenv('PACER_USERNAME');
            $p = getenv('PACER_PASSWORD');
            $c = getenv('PACER_CLIENT_CODE');
            $user = $u !== false ? $u : null;
            $pass = $p !== false ? $p : null;
            $code = $c !== false ? $c : null;
        }

        $user = is_string($user) ? trim($user) : '';
        $pass = is_string($pass) ? trim($pass) : '';
        $code = is_string($code) ? trim($code) : '';

        if ($user === '' || $pass === '') {
            return null;
        }

        return new self($user, $pass, $code !== '' ? $code : null);
    }

    /**
     * @return array<string, string>
     */
    public function toPayload(): array
    {
        $out = [
            'pacer_username' => $this->username,
            'pacer_password' => $this->password,
        ];
        if ($this->clientCode !== null && $this->clientCode !== '') {
            $out['client_code'] = $this->clientCode;
        }

        return $out;
    }

    public static function isAuthErrorMessage(string $message, int $httpStatus = 0): bool
    {
        if ($httpStatus === 401 || $httpStatus === 403) {
            return true;
        }
        if ($message === '') {
            return false;
        }

        return (bool) preg_match(
            '/invalid\s+(pacer\s+)?(login|user|username|password|credentials)'
            . '|password\s+(has\s+)?expired'
            . '|pacer\s+password'
            . '|authentication\s+failed'
            . '|login\s+failed'
            . '|account\s+(is\s+)?locked'
            . '|bad\s+username\s+or\s+password/i',
            $message
        );
    }

    public function __toString(): string
    {
        return sprintf('PacerCredentials(username=%s, password=***)', $this->username);
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'username' => $this->username,
            'password' => '***',
            'hasClientCode' => $this->clientCode !== null && $this->clientCode !== '',
        ];
    }
}
