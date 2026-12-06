<?php
declare(strict_types=1);

namespace App;

use RuntimeException;
use ZipArchive;

final class FeedbackTicketFiles
{
    private const LIMIT = 3;
    private const BYTES = 1800000;
    private const IMAGES = ['png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','webp'=>'image/webp'];

    public static function uploaded(array $upload): array
    {
        $names = $upload['name'] ?? [];
        if (!is_array($names) || !array_is_list($names) || count($names) > self::LIMIT) {
            throw new RuntimeException('К тикету можно приложить до трёх файлов.', 422);
        }
        $files = [];
        $remaining = self::BYTES;
        foreach ($names as $index => $name) {
            $error = $upload['error'][$index] ?? UPLOAD_ERR_NO_FILE;
            if ($error === UPLOAD_ERR_NO_FILE && $name === '') continue;
            if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                throw new RuntimeException('Общий размер файлов должен быть не больше 1,8 МБ.', 413);
            }
            $path = $upload['tmp_name'][$index] ?? null;
            if ($error !== UPLOAD_ERR_OK || !is_string($name) || !is_string($path) || !is_uploaded_file($path)) {
                throw new RuntimeException('Не удалось получить вложение. Выберите файл заново.', 422);
            }
            if (!mb_check_encoding($name, 'UTF-8')) {
                throw new RuntimeException('Имя вложения должно быть в кодировке UTF-8.', 422);
            }
            $contents = file_get_contents($path, false, null, 0, $remaining + 1);
            if ($contents === false || $contents === '') {
                throw new RuntimeException('Прикрепите непустой файл.', 422);
            }
            $remaining -= strlen($contents);
            if ($remaining < 0) throw new RuntimeException('Общий размер файлов должен быть не больше 1,8 МБ.', 413);
            $name = basename(str_replace(chr(92), '/', $name));
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $mime = self::type($extension, $contents, $path);
            if ($mime === null) {
                throw new RuntimeException('Выберите PNG, JPEG, WebP, PDF, DOCX, XLSX, CSV или TXT.', 422);
            }
            $stem = preg_replace('/[\x00-\x1f\x7f]/u', '', pathinfo($name, PATHINFO_FILENAME)) ?: 'Файл';
            $files[] = ['filename'=>mb_substr($stem, 0, 170).'.'.$extension, 'mime'=>$mime, 'contents'=>$contents];
        }
        return $files;
    }

    private static function type(string $extension, string $contents, string $path): ?string
    {
        $detected = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        if (isset(self::IMAGES[$extension])) {
            return $detected === self::IMAGES[$extension] ? $detected : null;
        }
        if ($extension === 'pdf') return $detected === 'application/pdf' ? $detected : null;
        if (in_array($extension, ['csv','txt'], true)) {
            return in_array($detected, ['text/plain','text/csv','application/csv'], true) ? 'application/octet-stream' : null;
        }
        $entry = ['docx'=>'word/document.xml','xlsx'=>'xl/workbook.xml'][$extension] ?? null;
        if ($entry === null) return null;
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) return null;
        try {
            return $zip->locateName('[Content_Types].xml') !== false && $zip->locateName($entry) !== false
                ? 'application/octet-stream' : null;
        } finally {
            $zip->close();
        }
    }
}
