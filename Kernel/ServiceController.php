<?php

namespace CoreDB\Kernel;

use Exception;

abstract class ServiceController extends BaseController
{
    public const RESPONSE_TYPE_JSON = 0;
    public const RESPONSE_TYPE_RAW = 1;
    public $arguments = [];
    public $messages = [];
    public $method;
    public $response_type = self::RESPONSE_TYPE_JSON;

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
        if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
            if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'])) {
                // may also be using PUT, PATCH, HEAD etc
                header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
            }

            if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'])) {
                header("Access-Control-Allow-Headers: {$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']}");
            }
            exit(0);
        }
        if ($data = json_decode(file_get_contents('php://input'), true)) {
            $_POST += $data;
        }
        $this->arguments = $arguments;
        $this->method = isset($this->arguments[0]) ? $this->arguments[0] : null;
        if ($data = json_decode(file_get_contents('php://input'), true)) {
            $_POST += $data;
        }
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

    public function processPage()
    {
        $response_data = ["data" => null];
        if ($this->method && method_exists($this, $this->method)) {
            try {
                $response = $this->{$this->method}();
                if ($response) {
                    $response_data["data"] = $response;
                }
            } catch (Exception $ex) {
                http_response_code(400);
                $this->createMessage($ex->getMessage());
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
