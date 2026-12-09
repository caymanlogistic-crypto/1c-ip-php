<?php
declare(strict_types=1);

namespace Modules\Rental;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/** Inserts the completed office acts as editable Word paragraphs and tables. */
final class WordHandoverAppendix
{
    private const W='http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const REL='http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const DOCUMENT='word/document.xml';
    private const STYLES='word/styles.xml';
    public const VERSION=1;

    public static function insert(string $contract,array $acts): void
    {
        $package=new ZipArchive();
        if ($package->open($contract)!==true) throw new RuntimeException('Не удалось открыть Word договора.');
        try {
            $document=self::xml($package,self::DOCUMENT);
            $styles=self::xml($package,self::STYLES);
            $body=$document->getElementsByTagNameNS(self::W,'body')->item(0);
            $anchor=self::anchor($body);
            $stylesImported=[];
            foreach ($acts as $act) {
                $part=new ZipArchive();
                if ($part->open($act)!==true) throw new RuntimeException('Не удалось открыть Word акта приёма-передачи.');
                try {
                    $actDocument=self::xml($part,self::DOCUMENT);
                    $actBody=$actDocument->getElementsByTagNameNS(self::W,'body')->item(0);
                    $actStyles=self::xml($part,self::STYLES);
                } finally {
                    $part->close();
                }

                $xpath=new DOMXPath($actDocument);
                $xpath->registerNamespace('w',self::W);
                $xpath->registerNamespace('r',self::REL);
                if ($xpath->query('.//@r:* | .//w:numId | .//w:footnoteReference | .//w:endnoteReference | .//w:commentReference',$actBody)->length) {
                    throw new RuntimeException('Приложение № 3 требует шаблон акта без объектов, примечаний и автоматических списков.',422);
                }
                $heading=$document->createElementNS(self::W,'w:p');
                $properties=$heading->appendChild($document->createElementNS(self::W,'w:pPr'));
                $properties->appendChild($document->createElementNS(self::W,'w:keepNext'));
                $properties->appendChild($document->createElementNS(self::W,'w:pageBreakBefore'));
                $properties->appendChild($document->createElementNS(self::W,'w:jc'))->setAttributeNS(self::W,'w:val','right');
                $run=$heading->appendChild($document->createElementNS(self::W,'w:r'));
                $run->appendChild($document->createElementNS(self::W,'w:t','ПРИЛОЖЕНИЕ № 3'));
                $body->insertBefore($heading,$anchor);

                // All acts in this appendix use the same resolved office act template.
                $sourceStyles=[];
                foreach ($actStyles->getElementsByTagNameNS(self::W,'style') as $style) {
                    $sourceStyles[$style->getAttributeNS(self::W,'styleId')]=$style;
                }
                foreach ($actBody->childNodes as $node) {
                    if (!$node instanceof DOMElement || $node->localName==='sectPr') continue;
                    $block=$document->importNode($node,true);
                    foreach (['pStyle','rStyle','tblStyle'] as $tag) {
                        foreach ($block->getElementsByTagNameNS(self::W,$tag) as $reference) {
                            $id=$reference->getAttributeNS(self::W,'val');
                            $reference->setAttributeNS(self::W,'w:val',self::copyStyle($id,$sourceStyles,$styles,$stylesImported));
                        }
                    }
                    $body->insertBefore($block,$anchor);
                }
            }

            if (!$package->addFromString(self::DOCUMENT,$document->saveXML())
                || !$package->addFromString(self::STYLES,$styles->saveXML())) {
                throw new RuntimeException('Не удалось сохранить приложение № 3 в договоре.');
            }
        } finally {
            if (!$package->close()) throw new RuntimeException('Не удалось записать Word договора.');
        }
    }

    private static function anchor(DOMElement $body): ?DOMElement
    {
        $replace=false;
        foreach (iterator_to_array($body->childNodes) as $node) {
            if (!$node instanceof DOMElement) continue;
            $text='';
            if ($node->localName==='p') {
                foreach ($node->getElementsByTagNameNS(self::W,'t') as $part) $text.=$part->textContent;
            }
            if ($node->localName==='sectPr' || preg_match('/^\s*ПРИЛОЖЕНИЕ\s*№\s*(?:[4-9]|[1-9]\d+)\s*$/ui',$text)) return $node;
            if (preg_match('/^\s*ПРИЛОЖЕНИЕ\s*№\s*3\s*$/ui',$text)) $replace=true;
            if ($replace) $body->removeChild($node);
        }
        return null;
    }

    private static function copyStyle(string $id,array $styles,DOMDocument $target,array &$copied): string
    {
        if (isset($copied[$id])) return $copied[$id];
        if (!isset($styles[$id])) return $id;
        $renamed=$copied[$id]='OfficeAct'.bin2hex(random_bytes(6));
        $style=$target->importNode($styles[$id],true);
        $style->setAttributeNS(self::W,'w:styleId',$renamed);
        $style->removeAttributeNS(self::W,'default');
        foreach ($style->getElementsByTagNameNS(self::W,'name') as $name) {
            $name->setAttributeNS(self::W,'w:val','Приложение № 3 · '.$name->getAttributeNS(self::W,'val'));
        }
        foreach (['basedOn','next','link'] as $tag) {
            foreach ($style->getElementsByTagNameNS(self::W,$tag) as $reference) {
                $parent=$reference->getAttributeNS(self::W,'val');
                $reference->setAttributeNS(self::W,'w:val',self::copyStyle($parent,$styles,$target,$copied));
            }
        }
        $target->documentElement->appendChild($style);
        return $renamed;
    }

    private static function xml(ZipArchive $zip,string $path): DOMDocument
    {
        $document=new DOMDocument();
        $bytes=$zip->getFromName($path);
        if (!is_string($bytes) || !$document->loadXML($bytes,LIBXML_NONET)) {
            throw new RuntimeException('Не удалось прочитать содержимое Word.');
        }
        return $document;
    }
}
