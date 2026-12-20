<?php

namespace Legaci\Auth;

use InvalidArgumentException;
use JsonException;

/**
 * Issues and verifies JSON Web Tokens signed with a shared secret (HS256,
 * HS384, or HS512), configured under config('auth.jwt'). Every token's
 * signature is checked on every request; nothing is cached. The "scope"
 * claim, space-separated as OAuth writes it, lists the scopes the token
 * grants; without one, it grants every scope.
 *
 * A token is valid when its header names exactly the configured algorithm,
 * its signature matches, it has an integer "exp" in the future, any "nbf"
 * has passed, and its "sub" is a non-empty string or an integer. The user ID
 * is "sub", as an integer when it's all digits.
 */
class Jwt implements TokenVerifier
{
    private const HASHES = ['HS256' => 'sha256', 'HS384' => 'sha384', 'HS512' => 'sha512'];

    public function __construct(
        #[\SensitiveParameter] protected string $secret,
        protected string $algorithm = 'HS256',
        protected int $ttl = 3600,
        protected int $leeway = 0,
    ) {
        if ($secret === '') {
            throw new InvalidArgumentException('Set a JWT secret in config/auth.php under [jwt.secret], usually from JWT_SECRET.');
        }

        if (! isset(self::HASHES[$algorithm])) {
            throw new InvalidArgumentException("Unsupported JWT algorithm [$algorithm]; use HS256, HS384, or HS512.");
        }
    }

    /**
     * Sign a token for a user, valid for the configured ttl.
     *
     * @param  array<string, mixed>  $claims  Extra claims, such as ['username' => 'ada']
     * @param  list<string>|null  $scopes  What the token may do, such as ['notes:read']; every scope when null
     */
    public function issue(int|string $userId, array $claims = [], ?int $ttl = null, ?array $scopes = null): string
    {
        $now = time();

        if ($scopes !== null && ! in_array('*', $scopes, true)) {
            $claims['scope'] = implode(' ', Identity::parseScopes($scopes));
        }

        $header = $this->encode(['alg' => $this->algorithm, 'typ' => 'JWT']);
        $payload = $this->encode(['sub' => (string) $userId, ...$claims, 'iat' => $now, 'exp' => $now + ($ttl ?? $this->ttl)]);

        return "$header.$payload.".$this->base64(hash_hmac(self::HASHES[$this->algorithm], "$header.$payload", $this->secret, true));
    }

    public function verify(string $token): ?Identity
    {
        $segments = explode('.', $token);

        if (count($segments) !== 3) {
            return null;
        }

        [$header, $payload, $signature] = $segments;

        // The algorithm comes from config, never from the token, so "none"
        // or a different algorithm can't be smuggled in.
        if (($this->decode($header)['alg'] ?? null) !== $this->algorithm) {
            return null;
        }

        $expected = hash_hmac(self::HASHES[$this->algorithm], "$header.$payload", $this->secret, true);
        $given = $this->unbase64($signature);

        if ($given === null || ! hash_equals($expected, $given)) {
            return null;
        }

        $claims = $this->decode($payload);
        $now = time();

        if ($claims === null || ! is_int($claims['exp'] ?? null) || $claims['exp'] + $this->leeway <= $now) {
            return null;
        }

        if (array_key_exists('nbf', $claims) && (! is_int($claims['nbf']) || $claims['nbf'] - $this->leeway > $now)) {
            return null;
        }

        $sub = $claims['sub'] ?? null;

        if (! (is_int($sub) || (is_string($sub) && $sub !== ''))) {
            throw AuthenticationException::claims();
        }

        $scope = $claims['scope'] ?? null;

        if ($scope !== null && ! is_string($scope)) {
            throw AuthenticationException::claims();
        }

        return new Identity(is_string($sub) && ctype_digit($sub) && strlen($sub) < 19 ? (int) $sub : $sub, $claims, Identity::parseScopes($scope));
    }

    private function encode(array $data): string
    {
        return $this->base64(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function decode(string $segment): ?array
    {
        $json = $this->unbase64($segment);

        try {
            $data = $json === null ? null : json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($data) && ! array_is_list($data) ? $data : null;
    }

    private function base64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function unbase64(string $segment): ?string
    {
        if ($segment === '' || preg_match('/[^A-Za-z0-9_-]/', $segment)) {
            return null;
        }

        $bytes = base64_decode(strtr($segment, '-_', '+/'), true);

        return $bytes === false ? null : $bytes;
    }
}
