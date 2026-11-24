<?php

namespace Src\Controller;

use CoreDB\Kernel\Messenger;
use CoreDB\Kernel\Model;
use CoreDB\Kernel\ServiceController;
use Exception;
use Src\Entity\DynamicModel;
use Src\Entity\File;
use Src\Entity\Translation;
use Src\Entity\User;
use Src\Form\Widget\CollapsableWidgetGroup;
use Src\Form\Widget\InputWidget;
use Src\JWT;

class AjaxController extends ServiceController
{
    public const ACTION_ENTITY_DELETE = "entity_delete";
    public const ACTION_FILE_UPLOAD = "file_upload";

    /**
     * Entity-level authorization check for deletion/unset operations.
     * Override in App\Controller\AjaxController for custom ownership rules.
     */
    protected function canDeleteEntity(string $entityName, Model $object, ?string $field = null): bool
    {
        if (\CoreDB::currentUser()->isAdmin()) {
            return true;
        }

        if (
            $object instanceof File &&
            $object->status->getValue() === File::STATUS_TEMPORARY &&
            isset($_SESSION["uploaded_file_ids"]) &&
            is_array($_SESSION["uploaded_file_ids"]) &&
            in_array($object->ID->getValue(), $_SESSION["uploaded_file_ids"], false)
        ) {
            return true;
        }

        return false;
    }

    /**
     * Entity-level authorization check for file uploads.
     * Override in App\Controller\AjaxController for custom ownership rules.
     */
    protected function canUploadForEntity(string $entityName, Model $object, string $field): bool
    {
        $currentUser = \CoreDB::currentUser();
        if ($currentUser->isAdmin()) {
            return true;
        }

        if (
            $object instanceof User &&
            (string) $object->ID->getValue() === (string) $currentUser->ID->getValue() &&
            $field === "profile_photo"
        ) {
            return true;
        }

        return false;
    }

    private function recordUploadedFileId(int|string $fileId): void
    {
        if (!isset($_SESSION["uploaded_file_ids"]) || !is_array($_SESSION["uploaded_file_ids"])) {
            $_SESSION["uploaded_file_ids"] = [];
        }
        $_SESSION["uploaded_file_ids"][] = $fileId;
    }

    public function autocompleteFilter()
    {
        $autocompleteToken = @$_POST["token"];
        $data = @$_POST["term"];
        if ($autocompleteToken && isset($_SESSION["autocomplete"][$autocompleteToken])) {
            $autocompleteData = $_SESSION["autocomplete"][$autocompleteToken];
            $referenceTable = $autocompleteData["referenceTable"];
            $referenceColumn = $autocompleteData["referenceColumn"];
            $conditions = $autocompleteData["conditions"];

            $data = "%{$data}%";
            $query = \CoreDB::database()->select($referenceTable)
                ->select($referenceTable, ["ID AS id", $referenceColumn . " AS text"])
                ->condition($referenceColumn, $data, "LIKE")
                ->limit(20);
            foreach ($conditions ?: [] as $column => $value) {
                $query->condition($column, $value);
            }
            return $query->execute()->fetchAll(\PDO::FETCH_ASSOC);
        } else {
            return [];
        }
    }

    public function getEntityCard()
    {
        if (!\CoreDB::currentUser()->isAdmin()) {
            http_response_code(403);
            throw new Exception(Translation::getTranslation("access_denied"));
        }
        $entityName = @$_POST["entity"];
        $index = @$_POST["index"] + 1;
        $name = @$_POST["name"];
        $hiddenFields = @$_POST["hiddenFields"];
        $referenceClass = \CoreDB::config()->getEntityInfo($entityName)["class"];
        $object = new $referenceClass();

        $this->response_type = self::RESPONSE_TYPE_RAW;
        echo CollapsableWidgetGroup::getObjectCard(
            $object,
            $name,
            $index,
            $hiddenFields
        )->setOpened(true);
    }

    public function entityDelete()
    {
        $key = isset($_POST["key"]) && is_string($_POST["key"]) ? $_POST["key"] : "";
        $data = JWT::verifyActionToken($key, self::ACTION_ENTITY_DELETE);

        if (empty($data->entity) || !is_string($data->entity) || !isset($data->id)) {
            throw new Exception(Translation::getTranslation("invalid_operation"));
        }

        $entityInfo = \CoreDB::config()->getEntityInfo($data->entity);
        if (!$entityInfo || empty($entityInfo["class"])) {
            throw new Exception(Translation::getTranslation("invalid_operation"));
        }

        $referenceClass = $entityInfo["class"];
        /** @var Model|null $object */
        $object = $referenceClass::get($data->id);
        if (!$object) {
            throw new Exception(Translation::getTranslation("invalid_operation"));
        }

        $field = isset($data->field) && is_string($data->field) ? $data->field : null;
        if (!$this->canDeleteEntity($data->entity, $object, $field)) {
            http_response_code(403);
            throw new Exception(Translation::getTranslation("access_denied"));
        }

        if ($field) {
            $object->unsetField($field);
        } else {
            $object->delete();
        }
        $this->createMessage(
            Translation::getTranslation("record_removed"),
            Messenger::SUCCESS
        );
    }

    public function saveFile()
    {
        $key = isset($_POST["key"]) && is_string($_POST["key"]) ? $_POST["key"] : "";
        $data = JWT::verifyActionToken($key, self::ACTION_FILE_UPLOAD);

        if (empty($data->entity) || !is_string($data->entity) || empty($data->field) || !is_string($data->field)) {
            throw new Exception(Translation::getTranslation("invalid_operation"));
        }

        $object = $this->resolveEntity($data->entity, $data->id ?? null);
        if (!$this->canUploadForEntity($data->entity, $object, $data->field)) {
            http_response_code(403);
            throw new Exception(Translation::getTranslation("access_denied"));
        }

        $file = new File();
        $file->storeUploadedFile($object->getTableName(), $data->field, $_FILES["file"]);
        $file->status->setValue(File::STATUS_TEMPORARY);
        $file->save();
        $this->recordUploadedFileId($file->ID->getValue());

        $fileWidget = InputWidget::create(@$_POST["name"]);
        $fileWidget->addFileKey(
            $object->entityName ?: $object->getTableName(),
            $object->ID->getValue(),
            $data->field,
            $object->{$data->field} ? $object->{$data->field}->isNull : true
        );
        $fileWidget->setLabel(@$_POST["label"]);
        $fileWidget->setType("file");
        $fileWidget->setValue($file->ID->getValue());
        $this->response_type = self::RESPONSE_TYPE_RAW;
        echo \Src\Theme\CoreRenderer::getInstance()
            ->renderWidget($fileWidget);
    }

    public function uploadFile()
    {
        $key = isset($_POST["key"]) && is_string($_POST["key"]) ? $_POST["key"] : "";
        $data = JWT::verifyActionToken($key, self::ACTION_FILE_UPLOAD);

        if (empty($data->entity) || !is_string($data->entity) || empty($data->field) || !is_string($data->field)) {
            throw new Exception(Translation::getTranslation("invalid_operation"));
        }

        $object = $this->resolveEntity($data->entity, $data->id ?? null);
        if (!$this->canUploadForEntity($data->entity, $object, $data->field)) {
            http_response_code(403);
            throw new Exception(Translation::getTranslation("access_denied"));
        }

        $file = new File();
        $file->storeUploadedFile($object->getTableName(), $data->field, $_FILES["file"]);
        $file->status->setValue(File::STATUS_TEMPORARY);
        $file->save();
        $this->recordUploadedFileId($file->ID->getValue());

        return $this->buildUploadResponse($file);
    }

    public function uploadFileForTextarea()
    {
        $key = isset($_POST["key"]) && is_string($_POST["key"]) ? $_POST["key"] : "";
        $data = JWT::verifyActionToken($key, self::ACTION_FILE_UPLOAD);

        if (empty($data->entity) || !is_string($data->entity) || empty($data->field) || !is_string($data->field)) {
            throw new Exception(Translation::getTranslation("invalid_operation"));
        }

        $object = $this->resolveEntity($data->entity, $data->id ?? null);
        if (!$this->canUploadForEntity($data->entity, $object, $data->field)) {
            http_response_code(403);
            throw new Exception(Translation::getTranslation("access_denied"));
        }

        $file = new File();
        $file->storeUploadedFile($object->getTableName(), $data->field, $_FILES["file"]);
        $file->status->setValue(File::STATUS_PERMANENT);
        $file->save();

        return $this->buildUploadResponse($file);
    }

    private function resolveEntity(string $entityName, $id): Model
    {
        $referenceClass = \CoreDB::config()->getEntityClassName($entityName);
        if ($referenceClass) {
            return ($id ? $referenceClass::get($id) : null) ?: new $referenceClass();
        }
        return ($id ? DynamicModel::get($id, $entityName) : null) ?: new DynamicModel($entityName);
    }

    private function buildUploadResponse(File $file): array
    {
        $response = $file->toArray();
        $response["ID"] = $file->ID->getValue();
        $response["file_size"] = $file->sizeConvertToString($response["file_size"]);
        $response["is_image"] = $file->isImage;

        $removeKeyJwt = JWT::createActionToken([
            "entity" => $file->entityName,
            "id" => $file->ID->getValue()
        ], self::ACTION_ENTITY_DELETE);
        $response["remove_key"] = $removeKeyJwt->createToken();
        $response["icon_class"] = $file->getFileIconClass();

        return $response;
    }
}
