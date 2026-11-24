<?php

namespace Src\Lib;

use CoreDB\Kernel\ConfigurationManager;
use Src\Entity\Logins;
use Src\Entity\ResetPassword;
use Src\Entity\Translation;
use Src\Entity\User;

/**
 * Coordinates the 3-step OTP-based password reset flow:
 * 1. Request OTP (rate-limited, non-enumerating, cryptographically random 6-digit OTP, 10-minute TTL)
 * 2. Verify OTP (rate-limited, constant-time hash comparison, issues 256-bit CSPRNG reset token, 15-minute TTL)
 * 3. Reset password using the issued token (single-use, constant-time hash comparison, expiration enforced)
 */
class PasswordResetService
{
    public const OTP_LENGTH = 6;
    public const OTP_TTL_SECONDS = 600;
    public const TOKEN_TTL_SECONDS = 900;

    public const RATE_LIMIT_PER_MINUTE = 5;
    public const RATE_LIMIT_PER_HOUR = 10;
    public const DEFAULT_COOLDOWN_SECONDS = 60;

    public const SCOPE_OTP_REQUEST = "password_reset_request";
    public const SCOPE_OTP_VERIFY = "password_reset_verify";

    private RateLimiter $rateLimiter;

    public function __construct(?RateLimiter $rateLimiter = null)
    {
        $this->rateLimiter = $rateLimiter ?? new RateLimiter();
    }

    public static function generateOtp(): string
    {
        $max = (10 ** self::OTP_LENGTH) - 1;
        return str_pad((string) random_int(0, $max), self::OTP_LENGTH, "0", STR_PAD_LEFT);
    }

    public static function generateResetToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function hashSecret(int|string $userId, string $secret): string
    {
        $salt = defined("HASH_SALT") ? (string) HASH_SALT : "";
        return hash_hmac("sha256", $userId . "|" . $secret, $salt);
    }

    public static function getCooldownSeconds(): int
    {
        if (defined("PASSWORD_RESET_COOLDOWN_SECONDS")) {
            return max(0, (int) PASSWORD_RESET_COOLDOWN_SECONDS);
        }
        return self::DEFAULT_COOLDOWN_SECONDS;
    }

    /**
     * Checks rate limit and per-email cooldown for OTP request (per IP and per normalized email).
     */
    public function checkRequestRateLimit(
        string $email,
        ?string $ip = null,
        ?int $now = null,
        ?int $cooldownSeconds = null
    ): bool {
        $ip = $ip ?? User::getUserIp();
        $normalizedEmail = mb_strtolower(trim($email));
        $cooldown = $cooldownSeconds ?? self::getCooldownSeconds();

        $emailAllowed = $this->rateLimiter->attempt(
            self::SCOPE_OTP_REQUEST . ":email",
            $normalizedEmail,
            self::RATE_LIMIT_PER_MINUTE,
            self::RATE_LIMIT_PER_HOUR,
            $now,
            $cooldown
        );
        if (!$emailAllowed) {
            return false;
        }

        return $this->rateLimiter->attempt(
            self::SCOPE_OTP_REQUEST . ":ip",
            $ip,
            self::RATE_LIMIT_PER_MINUTE,
            self::RATE_LIMIT_PER_HOUR,
            $now
        );
    }

    /**
     * Checks rate limit for OTP verification (per IP and per normalized email).
     */
    public function checkVerifyRateLimit(string $email, ?string $ip = null, ?int $now = null): bool
    {
        $ip = $ip ?? User::getUserIp();
        $normalizedEmail = mb_strtolower(trim($email));

        $ipAllowed = $this->rateLimiter->attempt(
            self::SCOPE_OTP_VERIFY . ":ip",
            $ip,
            self::RATE_LIMIT_PER_MINUTE,
            self::RATE_LIMIT_PER_HOUR,
            $now
        );
        if (!$ipAllowed) {
            return false;
        }

        return $this->rateLimiter->attempt(
            self::SCOPE_OTP_VERIFY . ":email",
            $normalizedEmail,
            self::RATE_LIMIT_PER_MINUTE,
            self::RATE_LIMIT_PER_HOUR,
            $now
        );
    }

    /**
     * Step 1: Generates and emails an OTP if the email belongs to an active account.
     * Always completes silently for unknown/non-active accounts to prevent user enumeration.
     * Returns false only if rate limit is exceeded.
     */
    public function requestOtp(string $email, ?string $ip = null): bool
    {
        $normalizedEmail = mb_strtolower(trim($email));
        if (!$this->checkRequestRateLimit($normalizedEmail, $ip)) {
            return false;
        }

        if (!filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL)) {
            return true;
        }

        $userClass = ConfigurationManager::getInstance()->getEntityInfo("users")["class"];
        /** @var User|null $user */
        $user = $userClass::getUserByEmail($normalizedEmail);
        if (!$user || $user->status->getValue() === User::STATUS_BANNED) {
            return true;
        }

        $otp = self::generateOtp();
        $userId = $user->ID->getValue();

        $resetPassword = ResetPassword::get(["user" => $userId]) ?: new ResetPassword();
        $resetPassword->user->setValue($userId);
        $resetPassword->otp_hash->setValue(self::hashSecret($userId, $otp));
        $resetPassword->otp_expires_at->setValue(date("Y-m-d H:i:s", time() + self::OTP_TTL_SECONDS));
        $resetPassword->key->setValue(null);
        $resetPassword->expires_at->setValue(null);
        $resetPassword->save();

        $message = Translation::getEmailTranslation("password_reset", [$otp]);
        \CoreDB::HTMLMail(
            $user->email,
            Translation::getTranslation("reset_password"),
            $message,
            $user->getFullName()
        );

        return true;
    }

    /**
     * Step 2: Verifies the OTP and issues a cryptographically random reset token.
     * Returns ["user_id" => int|string, "token" => string] on success,
     * null on invalid/expired OTP, or false on rate-limit exceeded.
     *
     * @return array{user_id: int|string, token: string}|false|null
     */
    public function verifyOtp(string $email, string $otp, ?string $ip = null): array|false|null
    {
        $normalizedEmail = mb_strtolower(trim($email));
        $otp = trim($otp);
        if (!$this->checkVerifyRateLimit($normalizedEmail, $ip)) {
            return false;
        }

        if (!filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL) || $otp === "") {
            return null;
        }

        $userClass = ConfigurationManager::getInstance()->getEntityInfo("users")["class"];
        /** @var User|null $user */
        $user = $userClass::getUserByEmail($normalizedEmail);
        if (!$user || $user->status->getValue() === User::STATUS_BANNED) {
            return null;
        }

        $userId = $user->ID->getValue();
        /** @var ResetPassword|null $resetPassword */
        $resetPassword = ResetPassword::get(["user" => $userId]);
        if (!$resetPassword) {
            return null;
        }

        $storedOtpHash = (string) $resetPassword->otp_hash->getValue();
        $otpExpiresAt = (string) $resetPassword->otp_expires_at->getValue();
        if (
            $storedOtpHash === "" ||
            $otpExpiresAt === "" ||
            strtotime($otpExpiresAt) < time() ||
            !hash_equals($storedOtpHash, self::hashSecret($userId, $otp))
        ) {
            return null;
        }

        $rawToken = self::generateResetToken();
        $resetPassword->otp_hash->setValue(null);
        $resetPassword->otp_expires_at->setValue(null);
        $resetPassword->key->setValue(self::hashSecret($userId, $rawToken));
        $resetPassword->expires_at->setValue(date("Y-m-d H:i:s", time() + self::TOKEN_TTL_SECONDS));
        $resetPassword->save();

        return [
            "user_id" => $userId,
            "token" => $rawToken
        ];
    }

    /**
     * Step 3 helper: Validates a reset token and returns the matching User if valid and unexpired.
     */
    public function validateResetToken(int|string $userId, string $rawToken): ?User
    {
        if ($userId === "" || $rawToken === "") {
            return null;
        }

        /** @var ResetPassword|null $resetPassword */
        $resetPassword = ResetPassword::get(["user" => $userId]);
        if (!$resetPassword) {
            return null;
        }

        $storedKeyHash = (string) $resetPassword->key->getValue();
        $expiresAt = (string) $resetPassword->expires_at->getValue();
        if (
            $storedKeyHash === "" ||
            $expiresAt === "" ||
            strtotime($expiresAt) < time() ||
            !hash_equals($storedKeyHash, self::hashSecret($userId, $rawToken))
        ) {
            return null;
        }

        $userClass = ConfigurationManager::getInstance()->getEntityInfo("users")["class"];
        /** @var User|null $user */
        $user = $userClass::get($userId);
        if (!$user || $user->status->getValue() === User::STATUS_BANNED) {
            return null;
        }

        return $user;
    }

    /**
     * Step 3: Resets the user's password after re-verifying the token, then deletes the reset record.
     */
    public function resetPassword(int|string $userId, string $rawToken, string $newPassword): bool
    {
        $user = $this->validateResetToken($userId, $rawToken);
        if (!$user) {
            return false;
        }

        $user->map([
            "password" => $newPassword,
            "status" => User::STATUS_ACTIVE
        ]);
        $user->save();

        $resetPassword = ResetPassword::get(["user" => $user->ID->getValue()]);
        if ($resetPassword) {
            $resetPassword->delete();
        }

        \CoreDB::database()->delete(Logins::getTableName())
            ->condition("username", $user->username)
            ->condition("ip_address", User::getUserIp(), "OR")
            ->execute();

        \CoreDB::HTMLMail(
            $user->email,
            Translation::getTranslation("reset_password"),
            Translation::getTranslation("password_reset_success"),
            $user->getFullName()
        );

        return true;
    }
}
