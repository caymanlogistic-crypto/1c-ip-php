<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Integrations\{DiadocApiArchive,Registry,YakovlevDiadocApi};

function expectArchive(bool $ok,string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$box=YakovlevDiadocApi::SELLER_BOX;
$message='27996b1d-d58a-42e4-a081-fdcf0aba99e5';
$entity='b2ef0621-6af9-4033-a128-37eefba88faa';
$document=[
    'MessageId'=>$message,'EntityId'=>$entity,'DocumentDirection'=>'Inbound','DocumentDate'=>'30.11.2026',
    'Title'=>'УПД №ЗАО-0069328','DocumentNumber'=>'ЗАО-0069328','TypeNamedId'=>'UniversalTransferDocument',
    'Content'=>['Size'=>3330],'UniversalTransferDocumentMetadata'=>['Total'=>'20376.12'],
    'DocflowStatus'=>['PrimaryStatus'=>['StatusText'=>'Требуется подпись']],
    'RevocationStatus'=>'RevocationStatusNone',
];
$first=[];
for ($index=0;$index<100;$index++) {
    $first[]=['IndexKey'=>'c'.$index,
        'EntityId'=>sprintf('11111111-2222-3333-4444-%012d',$index)]+$document;
}
$revoked=['EntityId'=>'11111111-2222-3333-4444-999999999999','RevocationStatus'=>'RevocationAccepted']+$document;
$organizations=['Organizations'=>[['ShortName'=>'ИП Яковлев','Boxes'=>[['BoxIdGuid'=>$box]]]]];
$calls=[];
$read=static function(string $operation,array $query=[]) use($first,$document,$revoked,$organizations,&$calls):array {
    $calls[]=[$operation,$query];
    if ($operation==='organizations') return $organizations;
    expectArchive($operation==='documents','Only archive reads are expected.');
    return match ($query['filterCategory']) {
        'Any.Inbound'=>isset($query['afterIndexKey'])?['TotalCount'=>2,'Documents'=>[$document,$revoked]]
            :['TotalCount'=>102,'Documents'=>$first],
        'Any.Outbound'=>['TotalCount'=>0],
    };
};
$rows=DiadocApiArchive::readRows($read,$box,'2026-11-01','2026-11-30');
expectArchive(count($rows)===102 && count($calls)===4 && $calls[2][1]['afterIndexKey']==='c99','Read all inbound pages and the outgoing list.');
expectArchive($calls[1][1]['fromDocumentDate']==='01.11.2026' && $calls[1][1]['toDocumentDate']==='30.11.2026','The invoice date window is explicit.');
$record=Registry::normalize('diadoc',$rows[100]);
expectArchive($record['source_id']===$message.'/'.$entity && $record['account_id']===$box,'Registry and XML use the same mailbox and exact document identity.');
expectArchive($record['number']==='ЗАО-0069328' && $record['document_date']==='2026-11-30' && $record['amount']==='20376.12000000','Invoice number, date and amount survive import.');
expectArchive(Registry::normalize('diadoc',$rows[101])['status']==='Документ аннулирован','RevocationAccepted must override the displayed status.');
$probe=DiadocApiArchive::readRows($read,$box,'2026-11-01','2026-11-30',true);
expectArchive(count($probe)===100 && count($calls)===6,'An interactive check reads one page and skips paging and files.');

foreach ([
    'DIADOC_API_BOX_UNAVAILABLE'=>static fn()=>[],
    'SOURCE_TOTAL_CHANGED'=>static fn(string $operation,array $query=[])=>match(true) {
        $operation==='organizations'=>$organizations,
        isset($query['afterIndexKey'])=>['TotalCount'=>1,'Documents'=>[$document]],
        default=>['TotalCount'=>102,'Documents'=>$first],
    },
] as $code=>$broken) {
    try {
        DiadocApiArchive::readRows($broken,$box,'2026-11-01','2026-11-30');
        throw new RuntimeException('Expected an archive validation failure.');
    } catch (RuntimeException $error) {
        expectArchive($error->getMessage()===$code,'Unexpected validation outcome '.$error->getMessage());
    }
}

echo "Diadoc API archive: pagination, source identity, revoked document and unavailable mailbox passed\n";
