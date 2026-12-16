<?php
declare(strict_types=1);

namespace Modules\Rental;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Modules\Integrations\Config;
use PDO;
use RuntimeException;

/** The confirmed inbound Diadoc document for the November waste allocation. */
final class VariableExpenseWasteDocument
{
    public const SOURCE='ecotechprom:ТКО';
    private const DOCUMENT='27996b1d-d58a-42e4-a081-fdcf0aba99e5/b2ef0621-6af9-4033-a128-37eefba88faa';
    private const NUMBER='ЗАО-0069328';
    private const DATE='2026-11-30';

    public static function read(PDO $db): ?array
    {
        $query=$db->prepare("SELECT d.id AS document,d.status,f.id,f.sha256,f.private_path
            FROM external_documents d JOIN external_files f ON f.document_id=d.id
            WHERE d.provider='diadoc' AND d.source_id=? AND f.provenance IN ('native','original')
              AND f.byte_size BETWEEN 1 AND 2097152
              AND (f.mime IN ('application/xml','text/xml') OR LOWER(f.filename) LIKE '%.xml')
            ORDER BY f.id");
        $query->execute([self::DOCUMENT]);
        $matched=[];
        foreach ($query as $file) {
            if (preg_match('/аннулир|удал[её]н|отказ|rejected|deleted/iu',$file['status'])) return null;
            try {
                $xml=Config::store()->read($file['private_path'],$file['sha256']);
            } catch (RuntimeException) {
                continue;
            }
            $row=self::row($xml);
            if ($row===null) continue;
            $matched[$file['sha256']]=[
                'provider'=>'ecotechprom','received'=>true,'pdf'=>null,'original'=>$file['id'],
                'amount'=>$row['amount'],'payable'=>$row['amount'],'adjustment'=>'0.00','hash'=>$file['sha256'],
                'rows'=>[$row],'document'=>$file['document'],'number'=>self::NUMBER,'date'=>self::DATE,
                'note'=>'Начисление по УПД Экотехпрома за ноябрь.',
            ];
        }
        return count($matched)===1 ? reset($matched) : null;
    }

    private static function row(string $xml): ?array
    {
        if ($xml==='' || strlen($xml)>2097152 || stripos($xml,'<!DOCTYPE')!==false) return null;
        $document=new DOMDocument();
        if (!@$document->loadXML($xml,LIBXML_NONET) || $document->doctype!==null) return null;
        $path=new DOMXPath($document);
        $root='/Файл/Документ';
        $headPath=$root.'/СвСчФакт';
        $headers=$path->query($headPath);
        $header=$headers->item(0);
        $seller=$path->query($headPath.'/СвПрод/ИдСв/СвЮЛУч')->item(0);
        $buyer=$path->query($headPath.'/СвПокуп/ИдСв/*')->item(0);
        if ($path->query($root)->length!==1 || $headers->length!==1 || !$header instanceof DOMElement
            || !$seller instanceof DOMElement || !$buyer instanceof DOMElement
            || $header->getAttribute('НомерДок')!==self::NUMBER || $header->getAttribute('ДатаДок')!=='30.11.2026'
            || $seller->getAttribute('ИННЮЛ')!=='9706038813' || $buyer->getAttribute('ИННФЛ')!=='390613939405') return null;
        $table=$root.'/ТаблСчФакт';
        $rows=$path->query($table.'/СведТов');
        $totals=$path->query($table.'/ВсегоОпл');
        $line=$rows->item(0);
        $total=$totals->item(0);
        if ($rows->length!==1 || $totals->length!==1 || !$line instanceof DOMElement || !$total instanceof DOMElement
            || !preg_match('/\bТКО\b|тв[её]рд\p{L}*\h+коммунальн\p{L}*\h+отход/iu',$line->getAttribute('НаимТов'))
            || !preg_match('/\Aбез\h*ндс\z/iu',$line->getAttribute('НалСт'))) return null;
        $quantity=self::decimal($line->getAttribute('КолТов'),6);
        $rate=self::decimal($line->getAttribute('ЦенаТов'),2);
        $amount=self::decimal($line->getAttribute('СтТовБезНДС'),2);
        if ($quantity===null || $rate===null || $amount===null
            || bccomp($quantity,'0',6)<=0 || bccomp($rate,'0',2)<=0
            || bcadd(bcmul($quantity,$rate,8),'0.005',2)!==$amount
            || self::decimal($line->getAttribute('СтТовУчНал'),2)!==$amount
            || self::decimal($total->getAttribute('СтТовБезНДСВсего'),2)!==$amount
            || self::decimal($total->getAttribute('СтТовУчНалВсего'),2)!==$amount) return null;
        return ['service'=>'waste','quantity'=>$quantity,'rate'=>$rate,'amount'=>$amount,'correction'=>'0.00'];
    }

    private static function decimal(string $value,int $scale): ?string
    {
        return preg_match('/\A\d{1,12}(?:\.\d{1,'.$scale.'})?\z/D',$value) ? bcadd($value,'0',$scale) : null;
    }
}
