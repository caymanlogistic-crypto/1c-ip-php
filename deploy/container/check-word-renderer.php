<?php
declare(strict_types=1);

$executable = '/usr/lib/libreoffice/program/soffice';
$engine = dirname($executable).'/soffice.bin';
$artifactRoot = '/opt/app/artifacts/word-renderer';

if (($argv[1] ?? '') === '--configure') {
    foreach ([$executable, $engine] as $file) {
        if (!is_file($file) || is_link($file)) {
            throw new RuntimeException('LibreOffice executable missing: '.$file);
        }
    }
    echo json_encode([
        'project_id' => 'f6e21e3c-d974-4604-82fb-333da66559d2',
        'executable' => $executable,
        'executable_sha256' => hash_file('sha256', $executable),
        'executable_binary_sha256' => hash_file('sha256', $engine),
        'artifact_root' => $artifactRoot,
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
    exit;
}

define('APP_ROOT', dirname(__DIR__));
require APP_ROOT.'/modules/rental/Importer.php';
require APP_ROOT.'/modules/rental/Documents.php';
require APP_ROOT.'/modules/rental/DocxTemplate.php';
require APP_ROOT.'/modules/rental/WordRenderer.php';

$sample = 'Предмет и условия аренды';
$source = APP_ROOT.'/modules/rental/templates/addendum.docx';
$sourceHash = hash_file('sha256', $source);
$result = Modules\Rental\WordRenderer::configured()->render($source, $sourceHash);
$text = shell_exec('pdftotext '.escapeshellarg($result['path']).' -');
if (!str_contains((string)$text, $sample) || !hash_equals($sourceHash, hash_file('sha256', $source))) {
    throw new RuntimeException('Word renderer smoke check failed');
}
echo "Word renderer smoke check passed\n";
