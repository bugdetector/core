<?php

namespace Src\Form;

use Src\Controller\ResetPasswordController;
use Src\Entity\Translation;
use Src\Form\Widget\InputWidget;
use Src\Lib\PasswordResetService;

class VerifyResetOtpForm extends Form
{
    public string $method = "POST";

    /**
     * @var array{user_id: int|string, token: string}|null
     */
    private ?array $verifiedResult = null;

    public function __construct()
    {
        parent::__construct();
        $this->addClass("user");

        $emailWidget = InputWidget::create("email")
            ->setType("email")
            ->setLabel(Translation::getTranslation("email"))
            ->addClass("form-control-user")
            ->addAttribute("placeholder", Translation::getTranslation("email"))
            ->addAttribute("required", "true");

        if (!empty($_SESSION["password_reset_email"]) && is_string($_SESSION["password_reset_email"])) {
            $emailWidget->setValue($_SESSION["password_reset_email"]);
        }

        $this->addField($emailWidget);
        $this->addField(
            InputWidget::create("otp")
                ->setType("text")
                ->setLabel(Translation::getTranslation("otp_code"))
                ->addClass("form-control-user")
                ->addAttribute("placeholder", Translation::getTranslation("otp_code"))
                ->addAttribute("inputmode", "numeric")
                ->addAttribute("autocomplete", "one-time-code")
                ->addAttribute("maxlength", (string) PasswordResetService::OTP_LENGTH)
                ->addAttribute("required", "true")
        );
    }

    public function getFormId(): string
    {
        return "verify_reset_otp_form";
    }

    protected function getSingleValueFields(): array
    {
        return ["email", "otp"];
    }

    public function getTemplateFile(): string
    {
        return "verify-reset-otp-form.twig";
    }

    public function validate(): bool
    {
        $email = $this->request["email"] ?? null;
        $otp = $this->request["otp"] ?? null;

        if (!is_string($email) || !filter_var(trim($email), FILTER_VALIDATE_EMAIL)) {
            $this->setError("email", Translation::getTranslation("enter_valid_mail"));
        }
        if (!is_string($otp) || trim($otp) === "") {
            $this->setError("otp", Translation::getTranslation("invalid_otp"));
        }
        if (!empty($this->errors)) {
            return false;
        }

        $service = new PasswordResetService();
        $result = $service->verifyOtp(trim($email), trim($otp));
        if ($result === false) {
            $this->setError("otp", Translation::getTranslation("too_many_requests"));
            http_response_code(429);
            return false;
        }
        if ($result === null) {
            $this->setError("otp", Translation::getTranslation("invalid_otp"));
            return false;
        }

        $this->verifiedResult = $result;
        return true;
    }

    public function submit()
    {
        if (!$this->verifiedResult) {
            return;
        }

        unset($_SESSION["password_reset_email"]);
        \CoreDB::goTo(ResetPasswordController::getUrl(), [
            "USER" => $this->verifiedResult["user_id"],
            "KEY" => $this->verifiedResult["token"]
        ]);
    }
}
