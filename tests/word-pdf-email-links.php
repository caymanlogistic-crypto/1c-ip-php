<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Rental\DocxTemplate;

function assertPdfInput(bool $condition,string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$directory=sys_get_temp_dir().'/word-email-'.bin2hex(random_bytes(6));
mkdir($directory,0700);
$source=$directory.'/source.docx';
$copy=$directory.'/copy.docx';
$relationships='word/_rels/document.xml.rels';
$content='<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
    .' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
    .'<w:body><w:p><w:hyperlink r:id="rId7"><w:r><w:t>office@example.test</w:t></w:r></w:hyperlink>'
    .'<w:r><w:t xml:space="preserve"> — реквизиты</w:t></w:r></w:p></w:body></w:document>';
$links='<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
    .'<Relationship Id="rId7" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink"'
    .' TargetMode="External" Target="%s"/></Relationships>';

try {
    $zip=new ZipArchive();
    assertPdfInput($zip->open($source,ZipArchive::CREATE)===true,'Create fixture');
    $zip->addFromString('[Content_Types].xml','<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
    $zip->addFromString('word/document.xml',$content);
    $zip->addFromString($relationships,sprintf($links,'mailto:office@example.test'));
    $zip->close();
    $original=hash_file('sha256',$source);
    copy($source,$copy);

    DocxTemplate::preparePdfInput($copy,20*1024*1024);
    DocxTemplate::validate($copy);
    assertPdfInput(hash_equals($original,hash_file('sha256',$source)),'The approved Word must stay unchanged');
    assertPdfInput(DocxTemplate::previewBlocks($copy)===DocxTemplate::previewBlocks($source),'Preserve printed text');
    assertPdfInput($zip->open($copy)===true,'Open normalized copy');
    assertPdfInput(!str_contains($zip->getFromName('word/document.xml'),'r:id="rId7"'),'Remove hyperlink reference');
    $zip->addFromString($relationships,sprintf($links,'file:///unavailable.docx'));
    $zip->close();
    try {
        DocxTemplate::preparePdfInput($copy,20*1024*1024);
        throw new LogicException('A linked file must remain blocked.');
    } catch (RuntimeException $error) {
        assertPdfInput($error->getMessage()==='Внешние связи в Word-шаблоне запрещены.','Expected the existing external-link guard');
    }
    echo "PASS: mail link becomes text only for PDF, approved source is unchanged, external file stays blocked.\n";
} finally {
    foreach ([$copy,$source] as $path) if (is_file($path)) unlink($path);
    rmdir($directory);
}
