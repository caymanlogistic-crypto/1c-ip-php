<?php
declare(strict_types=1);

namespace Modules\Integrations;

use DateTimeImmutable;
use PDO;
use RuntimeException;

/** Binds each admitted archive mailbox to an OAuth profile and the ordinary document registry. */
final class DiadocApiArchive
{
    private const PAGE_SIZE = 100;
    private const PAGE_LIMIT = 25;

    public static function accounts(PDO $db): array
    {
        $path=Config::root().'/.local/diadoc-api-archive.json';
        if (getenv('APP_STAND')!=='ui' || !is_file($path) || is_link($path) || filesize($path)>4096) {
            throw new RuntimeException('DIADOC_API_ARCHIVE_NOT_ADMITTED');
        }
        try {
            $settings=json_decode(file_get_contents($path),true,12,JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new RuntimeException('DIADOC_API_ARCHIVE_NOT_ADMITTED',previous:$error);
        }
        $connection=Config::get($db,'diadoc');
        $reference=Support::decode($connection['config_json'])['access_reference']??'';
        $accounts=$settings['accounts']??null;
        if (!$connection['enabled'] || ($settings['scope']??null)!=='diadoc-api-archive-read'
            || ($settings['connection_reference']??null)!==$reference
            || ($settings['connection_revision']??null)!==(int)$connection['revision']
            || !is_array($accounts) || !$accounts || count($accounts)>8) {
            throw new RuntimeException('DIADOC_API_ARCHIVE_NOT_ADMITTED');
        }
        foreach ($accounts as $box=>$profile) {
            if (YakovlevRentalDraft::box($box)!==$box || !is_string($profile)
                || ($profile===YakovlevDiadocApi::PROFILE ? $box!==YakovlevDiadocApi::SELLER_BOX
                    : !preg_match('/\Aarchive-[a-z0-9-]{1,48}\z/D',$profile))) {
                throw new RuntimeException('DIADOC_API_ARCHIVE_NOT_ADMITTED');
            }
        }
        return $accounts;
    }

    public static function collect(array $accounts,string $from,string $to,bool $probe=false): array
    {
        if ($from>$to) throw new RuntimeException('INVALID_PERIOD');
        $rows=[];
        foreach ($accounts as $box=>$profile) {
            $batch=YakovlevDiadocApi::archiveSession($profile,$box,static fn(callable $read):array=>
                self::readRows($read,$box,$from,$to,$probe));
            foreach ($batch as $row) {
                $id=Registry::normalize('diadoc',$row)['source_id'];
                // A message between two of our mailboxes keeps its incoming archive identity.
                $previous=$rows[$id]??null;
                if ($previous!==null && $previous['direction']===$row['direction'] && $previous!==$row) {
                    throw new RuntimeException('CONFLICTING_SOURCE_ID');
                }
                if ($previous===null || $row['direction']==='Inbound') $rows[$id]=$row;
            }
        }
        return array_values($rows);
    }

    public static function readRows(callable $read,string $box,string $from,string $to,bool $probe=false): array
    {
        $names=[];
        foreach ($read('organizations')['Organizations']??[] as $organization) {
            if (!empty($organization['IsTest'])) continue;
            foreach ($organization['Boxes']??[] as $entry) {
                $id=YakovlevRentalDraft::box($entry['BoxIdGuid']??$entry['BoxId']??null);
                $name=$organization['ShortName']??$organization['FullName']??null;
                if ($id!==null && is_string($name) && trim($name)!=='') $names[$id]=$name;
            }
        }
        if (!isset($names[$box])) throw new RuntimeException('DIADOC_API_BOX_UNAVAILABLE');
        $rows=[];
        $period=['fromDocumentDate'=>(new DateTimeImmutable($from))->format('d.m.Y'),
            'toDocumentDate'=>(new DateTimeImmutable($to))->format('d.m.Y')];
        foreach (['Inbound','Outbound'] as $direction) {
            $query=['filterCategory'=>'Any.'.$direction]+$period;
            $seen=[];
            $remaining=null;
            for ($page=0; ; $page++) {
                if ($page>=self::PAGE_LIMIT) throw new RuntimeException('INCOMPLETE_SOURCE_COUNT');
                $result=$read('documents',$query);
                $total=$result['TotalCount']??null;
                $documents=$result['Documents']??($total===0?[]:null);
                if (!is_int($total) || $total<0 || !is_array($documents) || !array_is_list($documents)
                    || count($documents)!==min($total,self::PAGE_SIZE)) {
                    throw new RuntimeException('SOURCE_SCHEMA_CHANGED');
                }
                if ($remaining!==null && $total!==$remaining) throw new RuntimeException('SOURCE_TOTAL_CHANGED');
                $remaining=$total-count($documents);
                foreach ($documents as $document) {
                    if (!is_array($document)) throw new RuntimeException('SOURCE_SCHEMA_CHANGED');
                    $row=self::row($document,$box,$names,$direction);
                    if ($row['document_date']<$from || $row['document_date']>$to) {
                        throw new RuntimeException('SOURCE_SCHEMA_CHANGED');
                    }
                    $rows[]=$row;
                }
                if ($probe || $remaining===0) break;
                $cursor=$documents[array_key_last($documents)]['IndexKey']??null;
                if (!is_string($cursor) || $cursor==='' || isset($seen[$cursor])) {
                    throw new RuntimeException('REPEATED_CURSOR');
                }
                $seen[$cursor]=true;
                $query['afterIndexKey']=$cursor;
            }
            if ($probe) break;
        }
        return $rows;
    }

    private static function row(array $document,string $box,array $names,string $direction): array
    {
        $message=YakovlevRentalDraft::box($document['MessageId']??null);
        $entity=YakovlevRentalDraft::box($document['EntityId']??null);
        if ($message===null || $entity===null || ($document['DocumentDirection']??null)!==$direction) {
            throw new RuntimeException('SOURCE_SCHEMA_CHANGED');
        }
        $date=Support::day($document['DocumentDate']??null);
        $revocation=$document['RevocationStatus']??'';
        $status=$document['DocflowStatus']['PrimaryStatus']['StatusText']??$revocation;
        if (($document['IsDeleted']??false)===true) $status='Документ удалён';
        elseif ($revocation==='RevocationAccepted') $status='Документ аннулирован';
        elseif ($status==='RevocationStatusNone') $status='';
        $peer=YakovlevRentalDraft::box($document['CounteragentBoxId']??null);
        $metadata=array_column($document['Metadata']??[],'Value','Key');
        $counterparty=$document['CounteragentName']??$names[$peer??'']??$metadata['CounteragentName']??'';
        $name=$names[$box];
        $total=$document['InvoiceMetadata']['Total']??$document['UniversalTransferDocumentMetadata']['Total']??null;
        return [
            'account_id'=>$box,'account'=>$name,'transport'=>'diadoc_api','direction'=>$direction,
            'message_id'=>$message,'document_id'=>$entity,'document_date'=>$date,
            'name'=>$document['Title']??$document['FileName']??'Документ Диадока',
            'type'=>$document['TypeNamedId']??$document['DocumentType']??'',
            'number'=>$document['DocumentNumber']??'','amount'=>is_string($total)||is_int($total)?$total:null,
            'status'=>$status,'file_size'=>$document['Content']['Size']??null,
            'encrypted'=>($document['IsEncryptedContent']??$document['IsEncrypted']??false)===true,
            'sender'=>$direction==='Inbound'?$counterparty:$name,'recipient'=>$direction==='Inbound'?$name:$counterparty,
        ];
    }

    public static function readFile(array $accounts,string $box,string $kind,array $row): array
    {
        $message=YakovlevRentalDraft::box($row['message_id']??null);
        $entity=YakovlevRentalDraft::box($row['document_id']??null);
        $size=$row['file_size']??null;
        if (!isset($accounts[$box]) || $message===null || $entity===null || !empty($row['encrypted'])
            || ($kind==='original' && (!is_int($size) || $size<1 || $size>16*1024*1024))) {
            throw new RuntimeException('FILE_BINDING_FAILED');
        }
        return YakovlevDiadocApi::archiveSession($accounts[$box],$box,static function(callable $read) use($kind,$message,$entity,$size):array {
            $data=$read($kind,['messageId'=>$message,($kind==='original'?'entityId':'documentId')=>$entity]);
            $bytes=$data['bytes'];
            if ($kind==='original' && strlen($bytes)!==$size) throw new RuntimeException('FILE_BINDING_FAILED');
            return $data;
        });
    }

    public static function errorCode(\Throwable $error): ?string
    {
        $code=$error->getMessage();
        return in_array($code,[
            'DIADOC_API_ARCHIVE_NOT_ADMITTED','DIADOC_API_BOX_UNAVAILABLE','DIADOC_API_PDF_PENDING',
            'DIADOC_API_PDF_UNAVAILABLE','DIADOC_API_ARCHIVE_RATE_LIMITED',
            'DIADOC_LOCAL_AUTH','DIADOC_LOCAL_BUSY','DIADOC_LOCAL_ROUTE','DIADOC_LOCAL_NETWORK',
            'DIADOC_LOCAL_HTTP_401','DIADOC_LOCAL_HTTP_402','DIADOC_LOCAL_HTTP_403','DIADOC_LOCAL_HTTP_404',
            'DIADOC_LOCAL_HTTP_429',
        ],true)?$code:null;
    }
}
