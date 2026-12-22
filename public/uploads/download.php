<?php

declare(strict_types=1);

/*
 * This file is part of the Fraym package.
 *
 * (c) Alex Garshin <alxgarshin@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Fraym\Helper\UploadHelper;
use WideImage\WideImage;

require_once __DIR__ . '/../fraym.php';

$path = is_string($_GET['path'] ?? null) ? basename($_GET['path']) : '';
$name = is_string($_GET['name'] ?? null) ? $_GET['name'] : '';
$thumbnail = $_GET['thumbnail'] ?? false;

$filePath = UploadHelper::getFilePath($path, $name);
$uploadData = UploadHelper::getUploadData($path);

if (is_null($filePath) || !UploadHelper::checkViewAccess($uploadData, $name)) {
    http_response_code(404);
    exit;
}

if ($thumbnail === 'true') {
    $thumbnailDirectory = dirname($filePath) . '/thumbnail';
    $fname = $thumbnailDirectory . '/' . $name . '.webp';

    if (!file_exists($fname)) {
        $hasThumbnailSize = isset($uploadData['thumbwidth'], $uploadData['thumbheight']);

        if (!is_dir($thumbnailDirectory)) {
            mkdir($thumbnailDirectory, 0o755);
        }

        WideImage::load($filePath)->resize(
            $hasThumbnailSize ? $uploadData['thumbwidth'] : 200,
            $hasThumbnailSize ? $uploadData['thumbheight'] : 200,
        )->saveToFile($fname);
    }

    header("Content-Type: image/webp");
    header("Content-Length: " . filesize($fname));
    readfile($fname);
    exit;
}

$downloadedFileName = $name;
$fileRecord = is_null($uploadData) ? null : UploadHelper::findFileRecord($uploadData, $name);

if ($fileRecord) {
    preg_match_all('#{([^:]+):([^}]+)}#', (string) $fileRecord[$uploadData['columnname']], $matches);

    foreach ($matches[1] as $key => $value) {
        if ($name === $matches[2][$key]) {
            $downloadedFileName = $value;
        }
    }
}

header("Content-Disposition: attachment; filename=\"" . $downloadedFileName . "\"");
header("Content-Length: " . filesize($filePath));
header("Content-Type: application/octet-stream;");
readfile($filePath);
