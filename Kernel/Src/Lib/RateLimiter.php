<?php

namespace Src\Lib;

use Src\Entity\Cache;

/**
 * Sliding-window rate limiter backed by CoreDB Cache (with optional injectable storage for testing).
 */
class RateLimiter
{
    public const CACHE_BUNDLE = "rate_limit";

    /**
     * @var callable|null fn(string $key): ?string
     */
    private $reader;

    /**
     * @var callable|null fn(string $key, string $value): void
     */
    private $writer;

    public function __construct(?callable $reader = null, ?callable $writer = null)
    {
        $this->reader = $reader;
        $this->writer = $writer;
    }

    /**
     * Records an attempt if within limits (per-minute, per-hour, and optional cooldown) and returns true.
     * Returns false without recording when any limit or cooldown is exceeded.
     */
    public function attempt(
        string $scope,
        string $identifier,
        int $maxPerMinute = 5,
        int $maxPerHour = 10,
        ?int $now = null,
        int $cooldownSeconds = 0
    ): bool {
        $now = $now ?? time();
        $cacheKey = hash("sha256", $scope . ":" . $identifier);

        $raw = $this->read($cacheKey);
        $timestamps = [];
        if ($raw !== null && $raw !== "") {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $timestamps = array_values(array_filter(
                    $decoded,
                    static fn ($ts) => is_int($ts) && $ts > ($now - 3600)
                ));
            }
        }

        if ($cooldownSeconds > 0 && !empty($timestamps)) {
            $lastAttempt = max($timestamps);
            if (($now - $lastAttempt) < $cooldownSeconds) {
                return false;
            }
        }

        $minuteCount = 0;
        foreach ($timestamps as $ts) {
            if ($ts > ($now - 60)) {
                $minuteCount++;
            }
        }
        $hourCount = count($timestamps);

        if ($minuteCount >= $maxPerMinute || $hourCount >= $maxPerHour) {
            return false;
        }

        $timestamps[] = $now;
        $this->write($cacheKey, json_encode($timestamps));

        return true;
    }

    private function read(string $cacheKey): ?string
    {
        if ($this->reader !== null) {
            return ($this->reader)($cacheKey);
        }
        $cache = Cache::getByBundleAndKey(self::CACHE_BUNDLE, $cacheKey);
        return $cache ? (string) $cache->value->getValue() : null;
    }

    private function write(string $cacheKey, string $value): void
    {
        if ($this->writer !== null) {
            ($this->writer)($cacheKey, $value);
            return;
        }
        Cache::set(self::CACHE_BUNDLE, $cacheKey, $value);
    }
}
