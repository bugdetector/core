<?php

namespace Src\Entity;

use CoreDB;
use CoreDB\Kernel\Database\DataType\DateTime;
use CoreDB\Kernel\Database\DataType\EnumaratedList;
use CoreDB\Kernel\Database\DataType\File;
use CoreDB\Kernel\Database\DataType\ShortText;
use CoreDB\Kernel\Database\SelectQueryPreparerAbstract;
use CoreDB\Kernel\EntityReference;
use CoreDB\Kernel\Model;
use Exception;
use PDOException;
use Src\Controller\LoginController;
use Src\Form\UserInsertForm;
use Src\Views\Link;
use Src\Views\TextElement;

class User extends Model
{
    public const DEFAULT_REMEMBER_ME_TIMEOUT = "1 week";
    public const MAX_EMAIL_LENGTH = 254;
    public const MAX_USERNAME_LENGTH = 20;

    /**
    * STATUS_ACTIVE description.
    */
    public const STATUS_ACTIVE = "active";
    /**
    * STATUS_BLOCKED description.
    */
    public const STATUS_BLOCKED = "blocked";
    /**
    * STATUS_BANNED description.
    */
    public const STATUS_BANNED = "banned";

    /**
    * @var ShortText $username
    * Username
    */
    public ShortText $username;

    public EntityReference $roles;

    /**
    * @var ShortText $name
    * Name
    */
    public ShortText $name;
    /**
    * @var ShortText $surname
    * Surname
    */
    public ShortText $surname;
    /**
    * @var File $profile_photo
    * User profile photo.
    */
    public File $profile_photo;
    /**
    * @var ShortText $email
    * Email
    */
    public ShortText $email;
    /**
    * @var ShortText $phone
    *
    */
    public ShortText $phone;
    /**
    * @var ShortText $password
    * Hashed user password
    */
    public ShortText $password;
    /**
    * @var EnumaratedList $status
    * Active is user can login and use the site.
    * Blocked is user has been blocked due to too many untrested actions. Need reset password.
    * Banned is user is not able to login to site.
    */
    public EnumaratedList $status;
    /**
    * @var DateTime $last_access
    *
    */
    public DateTime $last_access;

    /**
     * @inheritdoc
     */
    public static function getTableName(): string
    {
        return "users";
    }

    /**
     * @inheritdoc
     */
    public function map(array $array, bool $isConstructor = false)
    {
        if (isset($array["password"]) && !$array["password"]) {
            unset($array["password"]);
        }
        unset($array["last_access"]);
        parent::map($array);
    }

    public function getForm()
    {
        return new UserInsertForm($this);
    }

    public function getResultHeaders(bool $translateLabel = true): array
    {
        $headers = [""];
        $fields = [
            "ID",
            "username",
            "name",
            "surname",
            "email",
            "phone",
            "roles",
            "last_access",
            "created_at"
        ];
        foreach ($fields as $header) {
            $headers[$header] = $translateLabel ? Translation::getTranslation($header) : $header;
        }
        return $headers;
    }

    public function getSearchFormFields(bool $translateLabel = true): array
    {
        $fields = parent::getSearchFormFields($translateLabel);
        $searchFields = [
            "u.ID" => $fields["ID"]->setName("u.ID"),
            "username" => $fields["username"],
            "name" => $fields["name"],
            "surname" => $fields["surname"],
            "email" => $fields["email"],
            "phone" => $fields["phone"],
            "roles" => $fields["roles"],
            "last_access" => $fields["last_access"],
            "u.created_at" => $fields["created_at"]->setName("u.created_at"),
        ];
        return $searchFields;
    }

    public function getResultQuery(): SelectQueryPreparerAbstract
    {
        return \CoreDB::database()->select($this->getTableName(), "u")
            ->select("u", [
                "ID AS edit_actions",
                "ID",
                "username",
                "name",
                "surname",
                "email",
                "phone"
            ])
            ->selectWithFunction(["GROUP_CONCAT(roles.role SEPARATOR '\n') AS roles"])
            ->select(
                "u",
                [
                    "last_access",
                    "created_at"
                ]
            )->leftjoin("users_roles", "ur", "ur.user_id = u.ID")
            ->leftjoin(Role::getTableName(), "roles", "ur.role_id = roles.ID")
            ->groupBy("u.ID");
    }

    public function postProcessRow(&$row): void
    {
        $id = @$row["edit_actions"];
        parent::postProcessRow($row);
        if ($id && \CoreDB::currentUser()->isAdmin()) {
            $row["edit_actions"]->addField(
                // Log in as user
                Link::create(
                    LoginController::getUrl() . "?login_as_user={$id}",
                    TextElement::create(
                        "<i class='fa fa-sign-in-alt'></i> "
                    )->setIsRaw(true)
                )->addClass("ms-2")
                ->addAttribute("title", Translation::getTranslation("login_as_user"))
            );
        }
    }

    public static function getUserByUsername(string $username)
    {
        return static::get(["username" => $username]);
    }

    public static function getUserByEmail(string $email)
    {
        return static::get(["email" => $email]);
    }

    protected function insert()
    {
        $username = trim((string) $this->username->getValue());
        $email = trim((string) $this->email->getValue());

        if (!static::validateUsername($username)) {
            throw new Exception(
                Translation::getTranslation("username_max_length", [static::MAX_USERNAME_LENGTH])
            );
        } elseif (!$this->checkUsernameInsertAvailable()) {
            throw new Exception(Translation::getTranslation("username_exist"));
        } elseif (!static::validateEmail($email)) {
            throw new Exception(Translation::getTranslation("enter_valid_mail"));
        } elseif (!$this->checkEmailInsertAvailable()) {
            throw new Exception(Translation::getTranslation("email_not_available"));
        }

        try {
            return parent::insert();
        } catch (PDOException $ex) {
            $this->rethrowUniqueViolation($ex);
        }
    }

    protected function update()
    {
        $username = trim((string) $this->username->getValue());
        $email = trim((string) $this->email->getValue());

        if ($username !== "" && !static::validateUsername($username)) {
            throw new Exception(
                Translation::getTranslation("username_max_length", [static::MAX_USERNAME_LENGTH])
            );
        }
        if ($email !== "" && !static::validateEmail($email)) {
            throw new Exception(Translation::getTranslation("enter_valid_mail"));
        }
        if (!$this->checkUsernameUpdateAvailable()) {
            throw new Exception(Translation::getTranslation("username_exist"));
        }
        if (!$this->checkEmailUpdateAvailable()) {
            throw new Exception(Translation::getTranslation("email_not_available"));
        }

        try {
            return parent::update();
        } catch (PDOException $ex) {
            $this->rethrowUniqueViolation($ex);
        }
    }

    private function rethrowUniqueViolation(PDOException $ex): never
    {
        if ((string) $ex->getCode() === "23000" || stripos($ex->getMessage(), "Duplicate entry") !== false) {
            if (stripos($ex->getMessage(), "email") !== false) {
                throw new Exception(Translation::getTranslation("email_not_available"));
            }
            if (stripos($ex->getMessage(), "username") !== false) {
                throw new Exception(Translation::getTranslation("username_exist"));
            }
            throw new Exception(Translation::getTranslation("an_error_occured"));
        }
        throw $ex;
    }

    public function save()
    {
        if (isset($this->changed_fields["password"]) && $this->changed_fields["password"]["new_value"]) {
            $this->password->setValue(password_hash($this->password, PASSWORD_BCRYPT));
        }
        return parent::save();
    }

    public function delete(): bool
    {
        return CoreDB::database()->delete("users_roles")->condition("user_id", $this->ID)->execute() &&
            CoreDB::database()->delete(Session::getTableName())->condition("user", $this->ID)->execute() &&
            CoreDB::database()->delete(Logins::getTableName())->condition("username", $this->username)->execute() &&
            CoreDB::database()->delete(ResetPassword::getTableName())->condition("user", $this->ID)->execute()
            && parent::delete();
    }

    public function checkUsernameInsertAvailable(): bool
    {
        return !(bool) self::getUserByUsername((string) $this->username->getValue());
    }

    public function checkUsernameUpdateAvailable(): bool
    {
        $username = (string) $this->username->getValue();
        if ($username === "") {
            return true;
        }
        $user = self::getUserByUsername($username);
        return !$user ? true : (string) $user->ID->getValue() === (string) $this->ID->getValue();
    }

    public function checkEmailInsertAvailable(): bool
    {
        return !(bool) self::getUserByEmail((string) $this->email->getValue());
    }

    public function checkEmailUpdateAvailable(): bool
    {
        $email = (string) $this->email->getValue();
        if ($email === "") {
            return true;
        }
        $user = self::getUserByEmail($email);
        return !$user ? true : (string) $user->ID->getValue() === (string) $this->ID->getValue();
    }

    public static function validateEmail(string $email): bool
    {
        $email = trim($email);
        if ($email === "" || mb_strlen($email) > static::MAX_EMAIL_LENGTH) {
            return false;
        }

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function validateUsername(string $username): bool
    {
        $username = trim($username);
        return $username !== "" && mb_strlen($username) <= static::MAX_USERNAME_LENGTH;
    }

    public static function validatePassword(string $password)
    {
        return preg_match(
            "/^(?=.*?[A-Z])(?=.*?[a-z])(?=.*?[0-9])(?=.*?[^\w\s]).{8,}$/",
            $password
        );
    }

    public function isAdmin()
    {
        return $this->isUserInRole("Admin");
    }

    public function isLoggedIn(): bool
    {
        return $this->username->getValue() != "guest";
    }

    public function isUserInRole(string $role): bool
    {
        $roleObj = Role::get(["role" => $role]);
        if ($roleObj) {
            return in_array($roleObj->ID->getValue(), $this->roles->getValue());
        }
        return false;
    }

    public static function getAllAvailableUserRoles()
    {
        return array_map(function ($el) {
            return $el->role;
        }, Role::getAll([]));
    }

    public static function getUserIp()
    {
        $remote = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])
            ? trim($_SERVER['REMOTE_ADDR'])
            : '';

        if ($remote === '' || !filter_var($remote, FILTER_VALIDATE_IP)) {
            return $remote;
        }

        $trustedProxies = defined('TRUSTED_PROXIES') && is_array(TRUSTED_PROXIES)
            ? TRUSTED_PROXIES
            : [];

        if (
            !empty($trustedProxies) &&
            self::isTrustedProxy($remote, $trustedProxies) &&
            isset($_SERVER['HTTP_X_FORWARDED_FOR']) &&
            is_string($_SERVER['HTTP_X_FORWARDED_FOR'])
        ) {
            $forwardedIps = array_reverse(
                array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']))
            );
            foreach ($forwardedIps as $candidate) {
                if (!filter_var($candidate, FILTER_VALIDATE_IP)) {
                    break;
                }
                if (!self::isTrustedProxy($candidate, $trustedProxies)) {
                    return $candidate;
                }
            }
        }

        return $remote;
    }

    private static function isTrustedProxy(string $ip, array $trustedProxies): bool
    {
        $ipBin = @inet_pton($ip);
        if ($ipBin === false) {
            return false;
        }
        $ipBits = strlen($ipBin) * 8;

        foreach ($trustedProxies as $entry) {
            $entry = trim((string) $entry);
            if ($entry === '') {
                continue;
            }
            if (!str_contains($entry, '/')) {
                $entryBin = @inet_pton($entry);
                if ($entryBin !== false && $entryBin === $ipBin) {
                    return true;
                }
                continue;
            }
            [$subnet, $prefix] = explode('/', $entry, 2);
            $subnetBin = @inet_pton($subnet);
            if ($subnetBin === false || strlen($subnetBin) !== strlen($ipBin)) {
                continue;
            }
            if (!ctype_digit($prefix)) {
                continue;
            }
            $prefixLen = (int) $prefix;
            if ($prefixLen < 0 || $prefixLen > $ipBits) {
                continue;
            }
            $fullBytes = intdiv($prefixLen, 8);
            $remainingBits = $prefixLen % 8;
            if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
                continue;
            }
            if ($remainingBits > 0) {
                $mask = (0xFF << (8 - $remainingBits)) & 0xFF;
                if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($subnetBin[$fullBytes]) & $mask)) {
                    continue;
                }
            }
            return true;
        }

        return false;
    }

    public static function blockIpAddress()
    {
        $blocked_ip = new BlockedIp();
        $blocked_ip->ip->setValue(self::getUserIp());
        $blocked_ip->save();
    }
    public static function isIpAddressBlocked(): bool
    {
        return boolval(BlockedIp::get(["ip" => self::getUserIp()]));
    }

    public static function getLoginTryCountOfIp()
    {
        return count(Logins::getAll(["ip_address" => self::getUserIp()]));
    }

    public static function getLoginTryCountOfUser(string $username)
    {
        return count(Logins::getAll(["username" => $username, "ip_address" => self::getUserIp()]));
    }

    public function getFullName(): string
    {
        return "{$this->name} {$this->surname}";
    }

    public function getProfilePhotoUrl()
    {
        if ($this->profile_photo->getValue()) {
            /**
             * @var \Src\Entity\File $photo
             */
            $photo = \Src\Entity\File::get($this->profile_photo->getValue());
            return $photo->getUrl();
        } else {
            return BASE_URL . "/assets/default-profile-picture.png";
        }
    }

    /**
     * @return Session[]
     */
    public function getUserSessions(): array
    {
        self::deleteExpiredSessions();
        return Session::getAll(["user" => $this->ID->getValue()]);
    }

    public static function deleteExpiredSessions()
    {
        \CoreDB::database()->delete(Session::getTableName(), "s")
            ->condition("last_access", date("Y-m-d H:i:s", strtotime(
                "-" . ini_get("session.gc_maxlifetime") . " seconds"
            )), "<")
            ->condition("remember_me_token", null)
            ->execute();

        \CoreDB::database()->delete(Session::getTableName(), "s")
            ->condition("last_access", date("Y-m-d H:i:s", strtotime(
                "-" . ini_get("session.gc_maxlifetime") . " seconds"
            )), "<")
            ->condition("created_at", date("Y-m-d H:i:s", strtotime(
                defined("REMEMBER_ME_TIMEOUT") ? "-" . REMEMBER_ME_TIMEOUT : "-" . self::DEFAULT_REMEMBER_ME_TIMEOUT
            )), "<")
            ->condition("remember_me_token", null, "IS NOT")
            ->execute();
    }
}
