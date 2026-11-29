<?php

namespace Src;

use Exception;
use Firebase\JWT\JWT as FirebaseJWT;
use Firebase\JWT\Key;
use InvalidArgumentException;

/**
 * Implements JWT backed by firebase/php-jwt with HMAC-SHA signing.
 *
 * @author Murat Baki Yücel
 */
class JWT
{
    public const ALLOWED_ALGORITHMS = ["HS256", "HS384", "HS512"];
    public const DEFAULT_ACTION_TTL = 3600;

    private string $alg;
    private string $typ;
    private $payload = null;

    public function __construct(string $alg = "HS256", string $typ = "JWT")
    {
        $this->setAlg($alg);
        $this->setTyp($typ);
    }

    /**
     * Parses and verifies a JWT string, throwing an Exception on any format or signature failure.
     *
     * @param string $string
     * @return self
     * @throws Exception
     */
    public static function createFromString(string $string): self
    {
        $parts = explode(".", $string);
        if (count($parts) !== 3) {
            throw new Exception("Invalid JWT.");
        }

        $header = FirebaseJWT::jsonDecode(FirebaseJWT::urlsafeB64Decode($parts[0]));
        if (!is_object($header) || empty($header->alg) || !is_string($header->alg)) {
            throw new Exception("Invalid JOSE Header.");
        }
        if (!in_array($header->alg, self::ALLOWED_ALGORITHMS, true)) {
            throw new Exception("Unsupported JWT algorithm.");
        }

        $typ = isset($header->typ) && is_string($header->typ) ? $header->typ : "JWT";
        $decodedPayload = FirebaseJWT::decode(
            $string,
            new Key(self::getSigningKey(), $header->alg)
        );

        $instance = new self($header->alg, $typ);
        $instance->payload = $decodedPayload;

        return $instance;
    }

    /**
     * Returns alg
     * @return string
     */
    public function getAlg(): string
    {
        return $this->alg;
    }

    /**
     * Returns typ
     * @return string
     */
    public function getTyp(): string
    {
        return $this->typ;
    }

    /**
     * Returns payload
     * @return mixed
     */
    public function getPayload()
    {
        return $this->payload;
    }

    /**
     * Sets alg
     * @param string $alg
     */
    public function setAlg(string $alg): void
    {
        if (!in_array($alg, self::ALLOWED_ALGORITHMS, true)) {
            throw new InvalidArgumentException("Unsupported JWT algorithm.");
        }
        $this->alg = $alg;
    }

    /**
     * Sets typ
     * @param string $typ
     */
    public function setTyp(string $typ): void
    {
        $this->typ = $typ;
    }

    /**
     * Sets $payload
     * @param mixed $payload
     */
    public function setPayload($payload): void
    {
        if (is_array($payload) || is_object($payload)) {
            $this->payload = $payload;
        } elseif (is_string($payload)) {
            $this->payload = FirebaseJWT::jsonDecode(FirebaseJWT::urlsafeB64Decode($payload));
        } else {
            throw new InvalidArgumentException("Invalid JWT payload.");
        }
    }

    /**
     * Returns signed JWT token string.
     * @return string
     */
    public function createToken(): string
    {
        $payload = $this->normalizePayload();
        $head = $this->typ !== "JWT" ? ["typ" => $this->typ] : null;

        return FirebaseJWT::encode($payload, self::getSigningKey(), $this->alg, null, $head);
    }

    /**
     * Validates a base64url-encoded signature against this instance's header and payload in constant time.
     *
     * @param string $signature
     * @return bool
     */
    public function validateSignature(string $signature): bool
    {
        if ($signature === "") {
            return false;
        }
        $signingInput = $this->getEncodedJoseHeader() . "." . $this->getEncodedPayload();
        $expectedSignature = FirebaseJWT::urlsafeB64Encode(
            FirebaseJWT::sign($signingInput, self::getSigningKey(), $this->alg)
        );

        return hash_equals($expectedSignature, $signature);
    }

    /**
     * Creates a short-lived JWT bound to the current authenticated user, session, and action.
     *
     * @param array $payload
     * @param string $action
     * @param int $ttlSeconds
     * @return self
     */
    public static function createActionToken(
        array $payload,
        string $action,
        int $ttlSeconds = self::DEFAULT_ACTION_TTL
    ): self {
        $userId = \CoreDB::currentUser()->ID->getValue();
        $sessionId = session_id();

        $jwt = new self();
        $jwt->setPayload(array_merge($payload, [
            "act" => $action,
            "uid" => $userId,
            "sid" => $sessionId !== "" ? hash("sha256", $sessionId) : "",
            "exp" => time() + max(1, $ttlSeconds)
        ]));

        return $jwt;
    }

    /**
     * Verifies a JWT string against an expected action and the current user/session binding.
     *
     * @param string $token
     * @param string $expectedAction
     * @return object
     * @throws Exception
     */
    public static function verifyActionToken(string $token, string $expectedAction): object
    {
        $jwt = self::createFromString($token);
        $payload = $jwt->getPayload();
        if (!is_object($payload)) {
            throw new Exception("Invalid JWT payload.");
        }

        if (!isset($payload->act) || !is_string($payload->act) || !hash_equals($expectedAction, $payload->act)) {
            throw new Exception("Invalid token action.");
        }

        $currentUserId = \CoreDB::currentUser()->ID->getValue();
        if (!isset($payload->uid) || (string) $payload->uid !== (string) $currentUserId) {
            throw new Exception("Token user mismatch.");
        }

        $sessionId = session_id();
        $expectedSidHash = $sessionId !== "" ? hash("sha256", $sessionId) : "";
        if (
            !isset($payload->sid) ||
            !is_string($payload->sid) ||
            $expectedSidHash === "" ||
            !hash_equals($expectedSidHash, $payload->sid)
        ) {
            throw new Exception("Token session mismatch.");
        }

        return $payload;
    }

    /**
     * Derives a 64-byte signing key from HASH_SALT for HMAC-SHA JWT signing.
     *
     * @return string
     * @throws Exception
     */
    private static function getSigningKey(): string
    {
        if (!defined("HASH_SALT") || !is_string(HASH_SALT) || HASH_SALT === "") {
            throw new Exception("HASH_SALT is not configured.");
        }

        return hash_hkdf("sha256", HASH_SALT, 64, "coredb-jwt");
    }

    /**
     * Normalizes payload into an associative array for firebase/php-jwt.
     *
     * @return array
     */
    private function normalizePayload(): array
    {
        if ($this->payload === null) {
            return [];
        }
        if (is_array($this->payload)) {
            return $this->payload;
        }
        if (is_object($this->payload)) {
            $encoded = json_encode($this->payload);
            $decoded = $encoded !== false ? json_decode($encoded, true) : null;
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        throw new InvalidArgumentException("Invalid JWT payload.");
    }

    /**
     * Returns encoded JOSE Header.
     * @return string
     */
    private function getEncodedJoseHeader(): string
    {
        return FirebaseJWT::urlsafeB64Encode(
            FirebaseJWT::jsonEncode(["typ" => $this->typ, "alg" => $this->alg])
        );
    }

    /**
     * Returns encoded Payload.
     * @return string
     */
    private function getEncodedPayload(): string
    {
        return FirebaseJWT::urlsafeB64Encode(
            FirebaseJWT::jsonEncode($this->normalizePayload())
        );
    }
}
