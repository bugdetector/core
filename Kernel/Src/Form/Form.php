<?php

namespace Src\Form;

use CoreDB\Kernel\Environment;
use CoreDB\Kernel\Messenger;
use CoreDB\Kernel\ServiceController;
use Src\Entity\Cache;
use Src\Entity\Translation;
use Src\Entity\User;
use Src\Form\Widget\FormWidget;
use Src\Form\Widget\InputWidget;
use Src\Theme\CoreRenderer;
use Src\Theme\View;
use Src\Views\AlertMessage;
use Src\Views\ViewGroup;

abstract class Form extends View
{
    public const ENCRYPTION_METHOD = "aes128";

    public string $form_id;
    public string $form_build_id;
    public string $form_token;

    public string $enctype;
    public string $method = "GET";

    public array $fields = [];
    public array $errors = [];

    public array $request;

    public function __construct()
    {
        $this->createCsrf($this->getFormId());
        $this->addField(
            InputWidget::create("form_id")->setValue($this->getFormId())->setType("hidden")
        )->addField(
            InputWidget::create("form_build_id")->setValue($this->form_build_id)->setType("hidden")
        )->addField(
            InputWidget::create("form_token")->setValue($this->form_token)->setType("hidden")
        );
        if ($this->method == "GET") {
            $this->request = $_GET;
        } elseif ($this->method == "POST") {
            $this->request = $_POST;
        }
    }


    public function processForm()
    {
        if (
            isset($this->request["form_id"]) &&
            is_string($this->request["form_id"]) &&
            $this->request["form_id"] === $this->getFormId()
        ) {
            if (
                $this->validateScalarFields() &&
                $this->checkCsrfToken() &&
                $this->validate() &&
                empty($this->errors)
            ) {
                $this->submit();
            }
            if (!empty($this->errors)) {
                foreach ($this->errors as $field_name => $value) {
                    if (isset($this->fields[$field_name])) {
                        $this->fields[$field_name]->addClass("is-invalid");
                    }
                }
                $this->restoreValues();
            }
        }
    }

    /**
     * Form-specific fields that must be single scalar strings (no arrays or duplicate URL-encoded parameters).
     * CSRF fields ("form_id", "form_build_id", "form_token") are validated directly in checkCsrfToken().
     *
     * @return string[]
     */
    protected function getSingleValueFields(): array
    {
        return [];
    }

    /**
     * Rejects array-form or duplicate parameters for form-specific single-value fields with HTTP 400.
     */
    protected function validateScalarFields(): bool
    {
        $singleFields = $this->getSingleValueFields();
        if (empty($singleFields)) {
            return true;
        }

        foreach ($singleFields as $field) {
            if (array_key_exists($field, $this->request) && !is_string($this->request[$field])) {
                $this->setError($field, Translation::getTranslation("invalid_operation"));
                http_response_code(400);
                return false;
            }
        }

        $rawEncoded = $this->getRawUrlEncodedInput();
        if ($rawEncoded !== "" && ServiceController::hasDuplicateUrlEncodedParams($rawEncoded, $singleFields)) {
            $this->setError("form_id", Translation::getTranslation("invalid_operation"));
            http_response_code(400);
            return false;
        }

        return true;
    }

    protected function getRawUrlEncodedInput(): string
    {
        if ($this->method === "GET") {
            return (string) ($_SERVER["QUERY_STRING"] ?? "");
        }
        if ($this->method === "POST") {
            $contentType = strtolower((string) ($_SERVER["CONTENT_TYPE"] ?? ""));
            if (str_contains($contentType, "application/x-www-form-urlencoded")) {
                $rawBody = file_get_contents("php://input");
                return is_string($rawBody) ? $rawBody : "";
            }
        }

        return "";
    }

    protected function restoreValues()
    {
        foreach ($this->fields as $field_name => $field) {
            if (
                !in_array(
                    $field_name,
                    ["form_id", "form_build_id", "form_token"]
                ) &&
                isset($this->request[$field_name]) &&
                !($field instanceof InputWidget && !is_scalar($this->request[$field_name]))
            ) {
                $this->fields[$field_name]->setValue($this->request[$field_name]);
            }
        }
    }

    abstract public function getFormId(): string;
    abstract public function validate(): bool;
    abstract public function submit();

    public function getTemplateFile(): string
    {
        return "form.twig";
    }

    public function render()
    {
        if ($this->cachable && !Environment::isDev()) {
            $cache = $this->getCache();
            if (!$cache) {
                $render = CoreRenderer::getInstance()
                        ->renderForm($this);
                Cache::set("view_render", $this->getCacheKey(), $render);
                echo $render;
            } else {
                echo $cache->value;
            }
        } else {
            echo CoreRenderer::getInstance()
                ->renderForm($this);
        }
    }

    public function setEnctype(string $enctype)
    {
        $this->enctype = $enctype;
        return $this;
    }

    public function addField(View $field)
    {
        if ($field instanceof FormWidget) {
            $this->fields[$field->name] = $field;
        } else {
            $this->fields[] = $field;
        }
        return $this;
    }

    public function setError(string $field_name, string $message)
    {
        if (!isset($this->errors[$field_name])) {
            $this->errors[$field_name] = ViewGroup::create("div", "");
        }
        $this->errors[$field_name]->addField(
            AlertMessage::create($message)
        );
        http_response_code(422);
    }

    public function setMessage(string $message, int $type = Messenger::SUCCESS)
    {
        \CoreDB::messenger()->createMessage($message, $type);
    }

    protected function createCsrf()
    {
        $encryption_key = bin2hex(random_bytes(10));
        $this->form_build_id = @openssl_encrypt($this->getFormId(), self::ENCRYPTION_METHOD, $encryption_key);
        $this->form_token = hash("SHA256", $this->form_build_id . User::getUserIp());
        $_SESSION[$this->form_build_id] = [
            "encryption_key" => $encryption_key,
            "value" => $this->form_token
        ];
    }

    protected function getCsrf(string $form_build_id, string $form_id): ?string
    {
        if ($form_build_id === "" || !isset($_SESSION[$form_build_id]) || !is_array($_SESSION[$form_build_id])) {
            return null;
        }

        $encryption_key = $_SESSION[$form_build_id]["encryption_key"] ?? null;
        $value = $_SESSION[$form_build_id]["value"] ?? null;
        unset($_SESSION[$form_build_id]);

        if (!is_string($encryption_key) || !is_string($value) || $value === "") {
            return null;
        }

        $decrypted_form_id = openssl_decrypt($form_build_id, self::ENCRYPTION_METHOD, $encryption_key);
        if (!is_string($decrypted_form_id) || !hash_equals($form_id, $decrypted_form_id)) {
            $this->setError("form_build_id", Translation::getTranslation("invalid_key"));
            return null;
        }

        return $value;
    }

    protected function checkCsrfToken(): bool
    {
        $formId = $this->request["form_id"] ?? null;
        $formBuildId = $this->request["form_build_id"] ?? null;
        $formToken = $this->request["form_token"] ?? null;

        if (
            !is_string($formId) ||
            $formId === "" ||
            !is_string($formBuildId) ||
            $formBuildId === "" ||
            !is_string($formToken) ||
            $formToken === ""
        ) {
            $this->csrfTokenCheckFailed();
            http_response_code(400);
            return false;
        }

        $rawEncoded = $this->getRawUrlEncodedInput();
        if (
            $rawEncoded !== "" &&
            ServiceController::hasDuplicateUrlEncodedParams(
                $rawEncoded,
                ["form_id", "form_build_id", "form_token"]
            )
        ) {
            $this->csrfTokenCheckFailed();
            http_response_code(400);
            return false;
        }

        $expectedToken = $this->getCsrf($formBuildId, $this->getFormId());
        if (!is_string($expectedToken) || $expectedToken === "" || !hash_equals($expectedToken, $formToken)) {
            $this->csrfTokenCheckFailed();
            return false;
        }

        return true;
    }

    protected function csrfTokenCheckFailed()
    {
        $this->setError("form_token", Translation::getTranslation("invalid_operation"));
    }
}
