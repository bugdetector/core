<?php

use CoreDB\Kernel\Database\DatabaseInstallationException;
use CoreDB\Kernel\Environment;

include __DIR__ . '/vendor/autoload.php';
include __DIR__ . '/Kernel/CoreDB.php';
define("IS_CLI", php_sapi_name() === 'cli');

Environment::load(__DIR__);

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
    echo $ex->getMessage() . PHP_EOL
        . "Install the database with: php bin/console.php config:import";
}
