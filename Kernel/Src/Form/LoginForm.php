<?php

namespace Src\Form;

use CoreDB;
use CoreDB\Kernel\ConfigurationManager;
use Src\Controller\AdminController;
use Src\Entity\Logins;
use Src\Entity\Translation;
use Src\Entity\User;
use Src\Form\Widget\InputWidget;

class LoginForm extends Form
{
    protected const PASSWORD_FALSE_COUNT = "PASSWORD_FALSE_COUNT";
    protected const LOGIN_UNTRUSTED_ACTIONS = "LOGIN_UNTRUSTED_ACTIONS";
    private const DUMMY_PASSWORD_HASH = '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
    public string $method = "POST";

    protected ?User $user;

    public function __construct()
    {
        parent::__construct();
        $this->addClass("user");
        $this->addField(
            InputWidget::create("username")
            ->setLabel(Translation::getTranslation("username_or_email"))
            ->addClass("form-control-solid")
            ->addAttribute("placeholder", Translation::getTranslation("username"))
            ->addAttribute("required", "true")
            ->addAttribute("autofocus", "true")
        );
        $this->addField(
            InputWidget::create("password")
            ->setLabel(Translation::getTranslation("password"))
            ->setType("password")
            ->addClass("form-control-solid")
            ->addAttribute("placeholder", Translation::getTranslation("password"))
            ->addAttribute("required", "true")
            ->addAttribute("autofocus", "true")
        );
    }

    public function getFormId(): string
    {
        return "login_form";
    }

    protected function getSingleValueFields(): array
    {
        return ["username", "password"];
    }

    public function getTemplateFile(): string
    {
        return "login-form.twig";
    }

    public function validate(): bool
    {
        //if ip address is blocked not let to login
        if (User::isIpAddressBlocked()) {
            $this->setError("username", Translation::getTranslation("ip_blocked"));
            return false;
        }

        $username = $this->request["username"] ?? null;
        $password = $this->request["password"] ?? null;
        if (!is_string($username) || !is_string($password) || trim($username) === "" || $password === "") {
            $this->setError("password", Translation::getTranslation("wrong_credidental"));
            return false;
        }

        $username = trim($username);
        $userClass = ConfigurationManager::getInstance()->getEntityInfo("users")["class"];
        $this->user = $userClass::getUserByUsername($username) ?:
            $userClass::getUserByEmail($username);

        //if login fails for more than 10 times block this ip
        if (isset($_SESSION[self::LOGIN_UNTRUSTED_ACTIONS]) && $_SESSION[self::LOGIN_UNTRUSTED_ACTIONS] > 10) {
            if (User::getLoginTryCountOfIp() > 10) {
                User::blockIpAddress();
            }
            if ($this->user && User::getLoginTryCountOfUser($username) > 10) {
                //blocking user
                $this->user->map([
                    "status" => User::STATUS_BLOCKED
                ]);
                $this->user->save();
            }
            $this->setError("username", Translation::getTranslation("ip_blocked"));
        }

        $storedHash = $this->user ? $this->user->password->getValue() : null;
        $passwordHash = (is_string($storedHash) && $storedHash !== "")
            ? $storedHash
            : self::DUMMY_PASSWORD_HASH;
        $passwordValid = password_verify($password, $passwordHash);
        $accountActive = $this->user && $this->user->status->getValue() === User::STATUS_ACTIVE;

        if (empty($this->errors) && (!$accountActive || !$passwordValid)) {
            if (isset($_SESSION[self::LOGIN_UNTRUSTED_ACTIONS])) {
                $_SESSION[self::LOGIN_UNTRUSTED_ACTIONS]++;
                if ($_SESSION[self::LOGIN_UNTRUSTED_ACTIONS] > 3) {
                    $this->setError("password", Translation::getTranslation("too_many_login_fails"));
                }
            } else {
                $_SESSION[self::LOGIN_UNTRUSTED_ACTIONS] = 1;
            }
            $this->setError("password", Translation::getTranslation("wrong_credidental"));
        }

        if (!empty($this->errors)) {
            //Logging failed login actions
            $login_log = new Logins();
            $login_log->ip_address->setValue(User::getUserIp());
            $login_log->username->setValue(mb_substr($username, 0, 255));
            $login_log->save();
            return false;
        }

        return true;
    }

    public function submit()
    {
        //login successful
        \CoreDB::userLogin($this->user, @$_POST["remember-me"] ? true : false);

        unset($_SESSION[self::PASSWORD_FALSE_COUNT]);
        unset($_SESSION[self::LOGIN_UNTRUSTED_ACTIONS]);

        //Clearing failed login actions
        CoreDB::database()->delete(Logins::getTableName())
            ->condition("username", $this->user->username)
            ->execute();
        if (isset($_GET["destination"])) {
            \CoreDB::goTo(BASE_URL . $_GET["destination"]);
        } elseif ($this->user->isAdmin()) {
            \CoreDB::goTo(AdminController::getUrl());
        } else {
            \CoreDB::goTo(BASE_URL);
        }
    }

    protected function csrfTokenCheckFailed()
    {
        parent::csrfTokenCheckFailed();
        if (isset($_SESSION[self::LOGIN_UNTRUSTED_ACTIONS])) {
            $_SESSION[self::LOGIN_UNTRUSTED_ACTIONS]++;
        } else {
            $_SESSION[self::LOGIN_UNTRUSTED_ACTIONS] = 1;
        }
    }
}
