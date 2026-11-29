<?php

namespace CoreDB\Kernel;

use Exception;
use PDOException;
use Src\Entity\Translation;
use Throwable;

abstract class ServiceController extends BaseController
{
    public const RESPONSE_TYPE_JSON = 0;
    public const RESPONSE_TYPE_RAW = 1;
    public $arguments = [];
    public $messages = [];
    public $method;
    public $response_type = self::RESPONSE_TYPE_JSON;
    protected string $rawInput = "";

    /**
     * ServiceController class construction
     * @param array $arguments
     *  Page arguments
     */
    public function __construct(array $arguments)
    {
        $this->sendSecurityHeaders();
        header('Access-Control-Allow-Origin: ' . FRONTEND_URL);
        header("Access-Control-Allow-Credentials: true");
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') == 'OPTIONS') {
            if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'])) {
                // may also be using PUT, PATCH, HEAD etc
                header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
            }

            if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'])) {
                header("Access-Control-Allow-Headers: {$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']}");
            }
            exit(0);
        }
        $rawInput = file_get_contents('php://input');
        $this->rawInput = is_string($rawInput) ? $rawInput : "";
        if ($this->rawInput !== "") {
            $data = json_decode($this->rawInput, true);
            if (is_array($data)) {
                $_POST += $data;
            }
        }
        $this->arguments = $arguments;
        $this->method = isset($this->arguments[0]) ? $this->arguments[0] : null;
    }

    /**
     * @inheritdoc
     */
    public function checkAccess(): bool
    {
        return \CoreDB::currentUser()->isLoggedIn()
            && boolval($this->method)
            && $this->validateOrigin();
    }

    /**
     * Returns normalized allowed origins (scheme://host[:port]) for cookie-authenticated state-changing requests.
     *
     * @return string[]
     */
    protected function getAllowedOrigins(): array
    {
        $candidates = [];
        if (defined("FRONTEND_URL") && is_string(FRONTEND_URL) && FRONTEND_URL !== "") {
            $candidates[] = FRONTEND_URL;
        }
        if (defined("BASE_URL") && is_string(BASE_URL) && BASE_URL !== "") {
            $candidates[] = BASE_URL;
        }
        if (defined("APP_URL") && is_string(APP_URL) && APP_URL !== "") {
            $candidates[] = APP_URL;
        }

        $origins = [];
        foreach ($candidates as $url) {
            $origin = self::extractOrigin($url);
            if ($origin !== null) {
                $origins[] = $origin;
            }
        }

        return array_values(array_unique($origins));
    }

    /**
     * Validates Origin/Referer for cookie-authenticated state-changing requests to mitigate CSRF.
     */
    protected function validateOrigin(): bool
    {
        $method = strtoupper((string) ($_SERVER["REQUEST_METHOD"] ?? "GET"));
        if (!in_array($method, ["POST", "PUT", "PATCH", "DELETE"], true)) {
            return true;
        }

        $hasCookieAuth = isset($_COOKIE[session_name()]) || isset($_COOKIE["session-token"]);
        if (!$hasCookieAuth) {
            return true;
        }

        $sourceHeader = $_SERVER["HTTP_ORIGIN"] ?? ($_SERVER["HTTP_REFERER"] ?? null);
        if (!is_string($sourceHeader) || trim($sourceHeader) === "") {
            return false;
        }

        $requestOrigin = self::extractOrigin($sourceHeader);
        if ($requestOrigin === null) {
            return false;
        }

        return in_array($requestOrigin, $this->getAllowedOrigins(), true);
    }

    private static function extractOrigin(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || empty($parts["scheme"]) || empty($parts["host"])) {
            return null;
        }

        $origin = strtolower($parts["scheme"]) . "://" . strtolower($parts["host"]);
        if (isset($parts["port"])) {
            $origin .= ":" . $parts["port"];
        }

        return $origin;
    }

    /**
     * @inheritdoc
     */
    public function createMessage($message, int $type = Messenger::ERROR): void
    {
        if (!isset($this->messages[$type])) {
            $this->messages[$type] = [];
        }
        $this->messages[$type][] = $message;
    }

    /**
     * Parameter names that must never appear more than once or as arrays (HTTP Parameter Pollution defense).
     *
     * @return string[]
     */
    protected function getSingleValueParams(): array
    {
        return [
            "username",
            "email",
            "password",
            "password2",
            "password_again",
            "otp",
            "form_id",
            "form_build_id",
            "form_token",
            "token",
        ];
    }

    /**
     * Detects duplicate or array-form URL-encoded parameters for protected single-value keys.
     *
     * @param string $rawEncoded
     * @param string[] $singleValueKeys
     */
    public static function hasDuplicateUrlEncodedParams(string $rawEncoded, array $singleValueKeys): bool
    {
        if ($rawEncoded === "" || empty($singleValueKeys)) {
            return false;
        }

        $lookup = array_flip($singleValueKeys);
        $seen = [];
        foreach (explode("&", $rawEncoded) as $pair) {
            if ($pair === "") {
                continue;
            }
            $rawKey = explode("=", $pair, 2)[0];
            $decodedKey = urldecode($rawKey);
            $baseKey = preg_replace('/\[.*$/', '', $decodedKey);
            if (!isset($lookup[$baseKey])) {
                continue;
            }
            if ($decodedKey !== $baseKey) {
                return true;
            }
            if (isset($seen[$baseKey])) {
                return true;
            }
            $seen[$baseKey] = true;
        }

        return false;
    }

    /**
     * Checks query string, URL-encoded body, $_GET, and $_POST for polluted or non-scalar auth/form parameters.
     */
    protected function hasParameterPollution(): bool
    {
        $singleValueKeys = $this->getSingleValueParams();

        foreach ($singleValueKeys as $key) {
            if (
                (array_key_exists($key, $_POST) && is_array($_POST[$key])) ||
                (array_key_exists($key, $_GET) && is_array($_GET[$key]))
            ) {
                return true;
            }
        }

        $queryString = (string) ($_SERVER["QUERY_STRING"] ?? "");
        if (self::hasDuplicateUrlEncodedParams($queryString, $singleValueKeys)) {
            return true;
        }

        $contentType = strtolower((string) ($_SERVER["CONTENT_TYPE"] ?? ""));
        if (
            $this->rawInput !== "" &&
            str_contains($contentType, "application/x-www-form-urlencoded") &&
            self::hasDuplicateUrlEncodedParams($this->rawInput, $singleValueKeys)
        ) {
            return true;
        }

        return false;
    }

    public function processPage()
    {
        $response_data = ["data" => null];
        if ($this->hasParameterPollution()) {
            http_response_code(400);
            $this->createMessage(Translation::getTranslation("invalid_operation"));
            $response_data["messages"] = $this->messages;
            header("Content-Type: application/json");
            echo json_encode($response_data);
            return;
        }
        if ($this->method && method_exists($this, $this->method)) {
            try {
                $response = $this->{$this->method}();
                if ($response) {
                    $response_data["data"] = $response;
                }
            } catch (PDOException $ex) {
                error_log(sprintf(
                    "[CoreDB] Database error in %s::%s: %s in %s:%d",
                    static::class,
                    (string) $this->method,
                    $ex->getMessage(),
                    $ex->getFile(),
                    $ex->getLine()
                ));
                http_response_code(500);
                $this->createMessage(
                    Environment::isDev()
                        ? $ex->getMessage()
                        : Translation::getTranslation("an_error_occured")
                );
            } catch (Exception $ex) {
                $message = $ex->getMessage();
                if (!Environment::isDev() && stripos($message, "SQLSTATE") !== false) {
                    error_log(sprintf(
                        "[CoreDB] Sanitized SQLSTATE exception in %s::%s: %s",
                        static::class,
                        (string) $this->method,
                        $message
                    ));
                    $message = Translation::getTranslation("an_error_occured");
                }
                http_response_code(400);
                $this->createMessage($message);
            } catch (Throwable $ex) {
                error_log(sprintf(
                    "[CoreDB] Unhandled %s in %s::%s: %s in %s:%d",
                    get_class($ex),
                    static::class,
                    (string) $this->method,
                    $ex->getMessage(),
                    $ex->getFile(),
                    $ex->getLine()
                ));
                http_response_code(500);
                $this->createMessage(
                    Environment::isDev()
                        ? $ex->getMessage()
                        : Translation::getTranslation("an_error_occured")
                );
            }
        } else {
            header('HTTP/1.0 404 Not Found');
            return;
        }
        if ($this->messages) {
            $response_data["messages"] = $this->messages;
        }
        switch ($this->response_type) {
            case self::RESPONSE_TYPE_JSON:
                header("Content-Type: application/json");
                echo json_encode($response_data);
                break;
            case self::RESPONSE_TYPE_RAW:
                echo $response_data["data"];
                break;
        }
    }

    /**
     * Set page title
     * @param string $title
     *  Page Title
     */
    public function setTitle(string $title): void
    {
    }

    /**
     * No theme.
     */
    public static function getTemplateDirectories(): array
    {
        return [];
    }

    protected function getContentSecurityPolicy(): string
    {
        return "default-src 'none'; frame-ancestors 'none'";
    }
}
