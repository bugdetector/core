<?php

namespace Src\Form;

use CoreDB\Kernel\ConfigurationManager;
use Src\Entity\File as EntityFile;
use Src\Entity\Translation;
use Src\Entity\User;
use Src\Views\ViewGroup;

class UserInsertForm extends InsertForm
{
    public function __construct(User $user)
    {
        parent::__construct($user);
        $password_input = $this->fields[$user->entityName . "[password]"]
        ->setType("password")
        ->setDescription("")
        ->setValue("")
        ->addAttribute("autocomplete", "new-password");
        $new_password_input = ViewGroup::create("div", "");
        $current_user = \CoreDB::currentUser();
        if ($current_user->ID->getValue() == $user->ID->getValue()) {
            $new_password_input->addField((clone $password_input)
            ->setLabel(Translation::getTranslation("current_pass"))
            ->setName("current_pass"));
        }
        $new_password_input->addField($password_input)
        ->addField((clone $password_input)
        ->setLabel(Translation::getTranslation("password_again"))
        ->setName("password_again"))
        ->addClassToChildren(true);
        $this->fields[$user->entityName . "[password]"] = $new_password_input;
        $this->fields[$user->entityName . "[password]"]->addAttribute("disabled", "true");
        unset(
            $this->fields[$user->entityName . "[created_at]"],
            $this->fields[$user->entityName . "[last_access]"]
        );
    }

    public function validate(): bool
    {
        $parent_check = parent::validate();
        $entityData = $this->request[$this->object->entityName] ?? [];
        $userClass = ConfigurationManager::getInstance()->getEntityInfo("users")["class"];
        if (
            isset($entityData["username"]) &&
            (!is_string($entityData["username"]) || !$userClass::validateUsername($entityData["username"]))
        ) {
            $this->setError(
                $this->object->entityName . "[username]",
                Translation::getTranslation("username_max_length", [$userClass::MAX_USERNAME_LENGTH])
            );
        }
        if (
            isset($entityData["email"]) &&
            (!is_string($entityData["email"]) || !$userClass::validateEmail($entityData["email"]))
        ) {
            $this->setError(
                $this->object->entityName . "[email]",
                Translation::getTranslation("enter_valid_mail")
            );
        }
        if ($this->request[$this->object->entityName]["password"]) {
            $current_user = \CoreDB::currentUser();
            if ($current_user->ID->getValue() == $this->object->ID->getValue()) {
                if (!password_verify($this->request["current_pass"], $this->object->password)) {
                    $this->setError(
                        $this->object->entityName . "[password]",
                        Translation::getTranslation("current_pass_wrong")
                    );
                }
            }
            if ($this->request[$this->object->entityName]["password"] != $this->request["password_again"]) {
                $this->setError(
                    $this->object->entityName . "[password]",
                    Translation::getTranslation("password_match_error")
                );
            }
            if (
                !$userClass::validatePassword($this->request[$this->object->entityName]["password"])
            ) {
                $this->setError(
                    $this->object->entityName . "[password]",
                    Translation::getTranslation("password_validation_error")
                );
            }
        }
        if ($profilePhotoId = @$this->request[$this->object->entityName]["profile_photo"]) {
            /** @var EntityFile */
            $profilePhoto = EntityFile::get($profilePhotoId);
            if (!\CoreDB::isImage($profilePhoto->getFilePath())) {
                $this->setError("profile_photo", Translation::getTranslation("upload_an_image"));
                $profilePhoto->delete();
            } else {
                $contents = file_get_contents($profilePhoto->getFilePath());
                $image = imagecreatefromstring($contents);
                $image = imagescale($image, 200, 200);
                imagejpeg($image, $profilePhoto->getFilePath());
                $exif = exif_read_data($profilePhoto->getFilePath());
                if (!empty($exif['Orientation'])) {
                    switch ($exif['Orientation']) {
                        case 8:
                            $image = imagerotate($image, 90, 0);
                            break;
                        case 3:
                            $image = imagerotate($image, 180, 0);
                            break;
                        case 6:
                            $image = imagerotate($image, -90, 0);
                            break;
                    }
                }
                imagejpeg($image, $profilePhoto->getFilePath());
                $profilePhoto->mime_type->setValue("image/jpeg");
                $profilePhoto->file_size->setValue(filesize($profilePhoto->getFilePath()));
                $profilePhoto->is_compressed->setValue(true);
                $profilePhoto->save();
            }
        }
        return $parent_check && empty($this->errors);
    }
}
