<?php

use CoreDB\Kernel\Database\DatabaseInstallationException;
use CoreDB\Kernel\Environment;

include __DIR__ . '/vendor/autoload.php';
include __DIR__ . '/Kernel/CoreDB.php';
define("IS_CLI", php_sapi_name() === 'cli');

Environment::load(__DIR__);

ini_set("log_errors", "1");
if (Environment::isDev()) {
    ini_set("display_errors", "1");
    ini_set("display_startup_errors", "1");
} else {
    ini_set("display_errors", "0");
    ini_set("display_startup_errors", "0");
    if (!IS_CLI) {
        set_exception_handler(static function (\Throwable $ex): void {
            error_log(sprintf(
                "[CoreDB] Uncaught %s: %s in %s:%d\n%s",
                get_class($ex),
                $ex->getMessage(),
                $ex->getFile(),
                $ex->getLine(),
                $ex->getTraceAsString()
            ));
            if (!headers_sent()) {
                http_response_code(500);
            }
            $accept = (string) ($_SERVER["HTTP_ACCEPT"] ?? "");
            $contentType = (string) ($_SERVER["CONTENT_TYPE"] ?? "");
            $wantsJson = stripos($accept, "application/json") !== false
                || stripos($contentType, "application/json") !== false;
            if ($wantsJson) {
                if (!headers_sent()) {
                    header("Content-Type: application/json");
                }
                echo json_encode([
                    "data" => null,
                    "messages" => [
                        \CoreDB\Kernel\Messenger::ERROR => ["An error occurred."]
                    ]
                ]);
            } else {
                echo "An error occurred.";
            }
        });
    }
}

try {
    if (!IS_CLI) {
        $host = \CoreDB::baseHost();
        if (defined("TIMEZONE")) {
            date_default_timezone_set(TIMEZONE);
        }
        define("BASE_URL", (@$_SERVER["REQUEST_SCHEME"] ?: "http") . "://" . $host . SITE_ROOT);

        $headers = getallheaders();
        $httpAuthorizationHeader = @$_SERVER["HTTP_AUTHORIZATION"] ?: (
            @$_SERVER["REDIRECT_HTTP_AUTHORIZATION"] ?: @$_SERVER["REDIRECT_REDIRECT_HTTP_AUTHORIZATION"]
        );
        if (!@$headers["Authorization"] && $httpAuthorizationHeader) {
            $headers["Authorization"] = $httpAuthorizationHeader;
        }
        ini_set("session.use_strict_mode", "1");
        $isHttps = (!empty($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] !== "off")
            || (($_SERVER["SERVER_PORT"] ?? null) == 443)
            || (($_SERVER["HTTP_X_FORWARDED_PROTO"] ?? "") === "https");
        session_set_cookie_params([
            "lifetime" => 0,
            "path" => (defined("SITE_ROOT") && SITE_ROOT !== "") ? SITE_ROOT : "/",
            "secure" => $isHttps,
            "httponly" => true,
            "samesite" => "Lax",
        ]);
        if (
            isset($headers["Authorization"]) &&
            is_string($headers["Authorization"]) &&
            !isset($_COOKIE[session_name()]) &&
            preg_match('/^Bearer\s+([A-Za-z0-9,-]{22,128})$/i', trim($headers["Authorization"]), $matches)
        ) {
            session_id($matches[1]);
        }
        session_start();
        CoreDB\Kernel\Router::getInstance()->route();
    } else {
        define("BASE_URL", APP_URL);
    }
} catch (DatabaseInstallationException $ex) {
    // Tables are missing: the database has not been installed yet.
    http_response_code(503);
    if (Environment::isDev()) {
        echo $ex->getMessage() . PHP_EOL
            . "Install the database with: php bin/console.php config:import";
    } else {
        error_log("[CoreDB] DatabaseInstallationException: " . $ex->getMessage());
        echo "Service temporarily unavailable.";
    }
}
