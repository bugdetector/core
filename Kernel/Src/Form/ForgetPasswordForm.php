<?php

namespace Src\Form;

use Src\Controller\ResetPasswordController;
use Src\Entity\Translation;
use Src\Form\Widget\InputWidget;
use Src\Lib\PasswordResetService;

class ForgetPasswordForm extends Form
{
    public string $method = "POST";

    public function __construct()
    {
        parent::__construct();
        $this->addClass("user");
        $this->addField(
            InputWidget::create("email")
                ->setType("email")
                ->setLabel(Translation::getTranslation("email"))
                ->addClass("form-control-user")
                ->addAttribute("placeholder", Translation::getTranslation("email"))
                ->addAttribute("required", "true")
        );
    }

    public function getFormId(): string
    {
        return "forget_password_form";
    }

    public function getTemplateFile(): string
    {
        return "forget-password-form.twig";
    }

    public function validate(): bool
    {
        $email = $this->request["email"] ?? null;
        if (!is_string($email) || !filter_var(trim($email), FILTER_VALIDATE_EMAIL)) {
            $this->setError("email", Translation::getTranslation("enter_valid_mail"));
        }

        return empty($this->errors);
    }

    public function submit()
    {
        $email = mb_strtolower(trim((string) $this->request["email"]));
        $service = new PasswordResetService();

        if (!$service->requestOtp($email)) {
            $this->setError("email", Translation::getTranslation("too_many_requests"));
            http_response_code(429);
            return;
        }

        $_SESSION["password_reset_email"] = $email;
        $this->setMessage(Translation::getTranslation("password_reset_mail_success"));
        \CoreDB::goTo(ResetPasswordController::getUrl());
    }
}
