<?php

namespace Src\Controller;

use CoreDB\Kernel\BaseController;
use CoreDB\Kernel\Messenger;
use Src\Entity\Translation;
use Src\Form\ResetPasswordForm;
use Src\Form\VerifyResetOtpForm;
use Src\Lib\PasswordResetService;

class ResetPasswordController extends BaseController
{
    public $form;

    public function __construct($arguments)
    {
        parent::__construct($arguments);
        $this->setTitle(Translation::getTranslation("reset_password"));
    }

    public function getTemplateFile(): string
    {
        return "page-login.twig";
    }

    public function checkAccess(): bool
    {
        return !\CoreDB::currentUser()->isLoggedIn();
    }

    public function preprocessPage()
    {
        $userId = $_GET["USER"] ?? null;
        $key = $_GET["KEY"] ?? null;

        if (is_string($userId) && $userId !== "" && is_string($key) && $key !== "") {
            $service = new PasswordResetService();
            $user = $service->validateResetToken($userId, $key);
            if (!$user) {
                $this->createMessage(Translation::getTranslation("link_used"), Messenger::ERROR);
                $this->form = new VerifyResetOtpForm();
                $this->form->processForm();
            } else {
                $this->form = new ResetPasswordForm($user, $key);
                $this->form->processForm();
            }
            return;
        }

        $this->form = new VerifyResetOtpForm();
        $this->form->processForm();
    }

    protected function addDefaultJsFiles()
    {
    }

    public function echoContent()
    {
        return $this->form;
    }
}
