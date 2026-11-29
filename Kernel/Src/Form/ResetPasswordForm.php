<?php

namespace Src\Form;

use CoreDB\Kernel\ConfigurationManager;
use Src\Controller\LoginController;
use Src\Entity\Translation;
use Src\Entity\User;
use Src\Form\Widget\InputWidget;
use Src\Lib\PasswordResetService;

class ResetPasswordForm extends Form
{
    public string $method = "POST";

    private ?User $user;
    private ?string $resetToken;

    public function __construct(?User $user = null, ?string $resetToken = null)
    {
        $this->user = $user;
        $this->resetToken = $resetToken;
        parent::__construct();
        $this->addClass("user");
        $this->addField(
            InputWidget::create("password")
                ->setLabel(Translation::getTranslation("password"))
                ->setType("password")
                ->addClass("form-control-user")
                ->addAttribute("placeholder", Translation::getTranslation("password"))
                ->addAttribute("required", "true")
                ->addAttribute("autocomplete", "new-password")
        );
        $this->addField(
            InputWidget::create("password2")
                ->setLabel(Translation::getTranslation("password_again"))
                ->setType("password")
                ->addClass("form-control-user")
                ->addAttribute("placeholder", Translation::getTranslation("password_again"))
                ->addAttribute("required", "true")
                ->addAttribute("autocomplete", "new-password")
        );
    }

    public function getFormId(): string
    {
        return "reset_password_form";
    }

    protected function getSingleValueFields(): array
    {
        return ["password", "password2"];
    }

    public function getTemplateFile(): string
    {
        return "reset-password-form.twig";
    }

    public function validate(): bool
    {
        if (!$this->user || !$this->resetToken) {
            $this->setError("password", Translation::getTranslation("link_used"));
            return false;
        }

        $password = $this->request["password"] ?? null;
        $password2 = $this->request["password2"] ?? null;

        if (!is_string($password) || !is_string($password2) || $password !== $password2) {
            $this->setError("password", Translation::getTranslation("password_match_error"));
            return false;
        }

        $userClass = ConfigurationManager::getInstance()->getEntityInfo("users")["class"];
        if (!$userClass::validatePassword($password)) {
            $this->setError("password", Translation::getTranslation("password_validation_error"));
        }

        return empty($this->errors);
    }

    public function submit()
    {
        $service = new PasswordResetService();
        $updated = $service->resetPassword(
            $this->user->ID->getValue(),
            (string) $this->resetToken,
            (string) $this->request["password"]
        );

        if ($updated) {
            $this->setMessage(
                Translation::getTranslation("password_reset_success")
            );
            \CoreDB::goTo(LoginController::getUrl());
        } else {
            $this->setError("password", Translation::getTranslation("link_used"));
        }
    }
}
