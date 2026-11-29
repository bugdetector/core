<?php

namespace Src\Controller;

use CoreDB\Kernel\ServiceController;
use Src\Lib\CaptchaService;

class CaptchaController extends ServiceController
{
    public function checkAccess(): bool
    {
        return true;
    }
    public function generateCaptchaImage()
    {
        $this->response_type = self::RESPONSE_TYPE_RAW;
        $captchaService = new CaptchaService();
        $image = $captchaService->generateCaptchaImage();
        header('Content-Type: image/png');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        imagepng($image);
        imagedestroy($image);
    }
}
