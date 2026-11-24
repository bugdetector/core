<?php

namespace Src\Controller;

use CoreDB\Kernel\ServiceController;
use Src\Entity\File;
use Src\Entity\Translation;

class FilesController extends ServiceController
{
    private const INLINE_UNSAFE_MIME_TYPES = [
        "text/html",
        "application/xhtml+xml",
        "image/svg+xml",
        "text/javascript",
        "application/javascript",
        "application/x-javascript",
        "text/xml",
        "application/xml",
    ];

    public function checkAccess(): bool
    {
        return \CoreDB::currentUser()->isLoggedIn();
    }

    /**
     * Object-level authorization check for serving an uploaded file.
     * Override in App\Controller\FilesController for domain-specific ownership checks.
     */
    protected function canAccessFile(File $file): bool
    {
        $currentUser = \CoreDB::currentUser();
        if ($currentUser->isAdmin()) {
            return true;
        }

        $fileId = $file->ID->getValue();
        if ($fileId && (string) $currentUser->profile_photo->getValue() === (string) $fileId) {
            return true;
        }

        $uploadedIds = $_SESSION["uploaded_file_ids"] ?? [];
        if (
            $file->status->getValue() === File::STATUS_TEMPORARY &&
            is_array($uploadedIds) &&
            in_array($fileId, $uploadedIds, false)
        ) {
            return true;
        }

        return false;
    }

    /**
     * Sanitizes a filename for safe use in Content-Disposition headers.
     */
    public static function sanitizeHeaderFilename(string $filename): string
    {
        $filename = basename(str_replace("\\", "/", $filename));
        $filename = preg_replace('/[\r\n\x00-\x1F\x7F"\\\\;]/', "", $filename) ?? "";
        $filename = trim($filename);

        return $filename !== "" ? $filename : "download";
    }

    /**
     * Sanitizes a MIME type string for safe use in Content-Type headers.
     */
    public static function sanitizeMimeType(string $mimeType): string
    {
        $mimeType = trim(explode(";", $mimeType)[0]);
        if (!preg_match('/^[a-zA-Z0-9!#$&^_.+-]+\/[a-zA-Z0-9!#$&^_.+-]+$/', $mimeType)) {
            return "application/octet-stream";
        }

        return strtolower($mimeType);
    }

    public function uploaded()
    {
        $this->response_type = self::RESPONSE_TYPE_RAW;

        $filePathArray = $this->arguments;
        array_shift($filePathArray);
        $filePath = implode("/", $filePathArray);
        if ($filePath === "" || str_contains($filePath, "..") || str_contains($filePath, "\0")) {
            http_response_code(404);
            return null;
        }

        /** @var File|null $file */
        $file = File::get(["file_path" => $filePath]);
        if (!$file) {
            http_response_code(404);
            return null;
        }

        if (!$this->canAccessFile($file)) {
            http_response_code(403);
            $this->response_type = self::RESPONSE_TYPE_JSON;
            return ["message" => Translation::getTranslation("access_denied")];
        }

        $baseDir = realpath(getcwd() . "/files/uploaded");
        $realFilePath = realpath($file->getFilePath());
        if (
            $baseDir === false ||
            $realFilePath === false ||
            !str_starts_with($realFilePath, $baseDir . DIRECTORY_SEPARATOR) ||
            !is_file($realFilePath)
        ) {
            http_response_code(404);
            return null;
        }

        $mimeType = self::sanitizeMimeType((string) $file->mime_type->getValue());
        $safeFilename = self::sanitizeHeaderFilename((string) $file->file_name->getValue());
        $disposition = in_array($mimeType, self::INLINE_UNSAFE_MIME_TYPES, true) ? "attachment" : "inline";

        header("Content-Type: " . $mimeType);
        header('Content-Disposition: ' . $disposition . '; filename="' . $safeFilename . '"');
        header("Content-Length: " . filesize($realFilePath));
        header("Cache-Control: private, no-store");

        $fileModificationTime = gmdate("D, d M Y H:i:s", strtotime($file->last_updated)) . " GMT";
        $headers = getallheaders();
        if (isset($headers["If-Modified-Since"]) && $headers["If-Modified-Since"] == $fileModificationTime) {
            http_response_code(304);
            return null;
        }
        header("Last-Modified: " . $fileModificationTime);

        readfile($realFilePath);
        return null;
    }
}
