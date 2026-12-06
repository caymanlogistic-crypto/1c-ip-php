<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use App\PagePolicy;
use Modules\Integrations\YakovlevDiadocApi;
use Modules\Rental\{Service,UpdCard,UpdClosing};

function check(bool $valid,string $description): void
{
    if (!$valid) throw new RuntimeException($description);
    echo "PASS $description\n";
}

$seller=['box'=>'11111111-1111-4111-8111-111111111111'];
$buyer=['box'=>'22222222-2222-4222-8222-222222222222'];
$draft='33333333-3333-4333-8333-333333333333';
$successor='44444444-4444-4444-8444-444444444444';
$outgoing='55555555-5555-4555-8555-555555555555';
$entity='66666666-6666-4666-8666-666666666666';
$other='77777777-7777-4777-8777-777777777777';
$receipt=['message'=>$draft,'entity'=>$entity,'number'=>'1207','date'=>'30.11.2026'];
$common=['FromBoxId'=>$seller['box'],'ToBoxId'=>$buyer['box'],
    'Entities'=>[['EntityId'=>$entity,'EntityType'=>'Attachment']]];
$start=$common+['MessageId'=>$draft,'IsDraft'=>true];
$middle=$common+['MessageId'=>$successor,'IsDraft'=>true,'DraftIsRecycled'=>true,
    'DraftIsTransformedToMessageIdList'=>[$outgoing]];
$letter=$common+['MessageId'=>$outgoing,'IsDraft'=>false];
$doc=['MessageId'=>$outgoing,'EntityId'=>$entity,'CounteragentBoxId'=>$buyer['box'],
    'DocumentDirection'=>'Outbound','SendTimestampTicks'=>123,'TypeNamedId'=>'UniversalTransferDocument',
    'DocumentNumber'=>'1207','DocumentDate'=>'30.11.2026','UniversalTransferDocumentMetadata'=>['Total'=>'23520.00'],
    'RecipientResponseStatus'=>'WithRecipientSignature'];
$messages=[$draft=>$start,$successor=>$middle,$outgoing=>$letter];
$requests=[];
$exchange=static function(string $method,string $url,array $headers,?string $body)use(&$messages,&$doc,&$requests):array {
    if ($method!=='GET' || $body!==null) throw new LogicException('Status checks must only read provider data.');
    $path=parse_url($url,PHP_URL_PATH);
    parse_str(parse_url($url,PHP_URL_QUERY) ?? '',$query);
    $requests[]=[$path,$query['messageId']??null];
    if (($query['injectEntityContent'] ?? null)!=='false') throw new LogicException('Do not read document contents.');
    return match ($path) {
        '/V6/GetMessage'=>isset($messages[$query['messageId']]) ? [200,$messages[$query['messageId']]] : [404,null],
        '/V3/GetDocument'=>[200,$doc],
        default=>throw new LogicException('Unexpected status request.'),
    };
};
$ref=new ReflectionClass(YakovlevDiadocApi::class);
$api=$ref->newInstanceWithoutConstructor();
$ref->getConstructor()->invoke($api,[],APP_ROOT.'/private/integrations/yakovlev-diadoc-monthly-closing.json',$exchange,true);
$ref->getProperty('accessToken')->setValue($api,'fixture');
$check=static fn()=> $api->closingDocumentStatus($seller,$buyer,$receipt,'23520.00');

check($check()===['status'=>'draft','message'=>$draft,'entity'=>$entity] && count($requests)===1,'existing active draft');
$messages[$draft]=$start+['DraftIsRecycled'=>true,'DraftIsTransformedToMessageIdList'=>[$successor]];
$requests=[];
check($check()===['status'=>'signed','message'=>$outgoing,'entity'=>$entity]
    && $requests===[['/V6/GetMessage',$draft],['/V6/GetMessage',$successor],
        ['/V6/GetMessage',$outgoing],['/V3/GetDocument',$outgoing]],'signed outgoing traced through recreated draft using only GET');
$doc['RecipientResponseStatus']='WaitingForRecipientSignature';
check($check()['status']==='sent','outgoing without signature is sent');
check(UpdClosing::sent(['edo'=>['status'=>'signed']]) && UpdClosing::sent(['edo'=>['status'=>'sent']])
    && !UpdClosing::jobPending(['mode'=>'sample','state'=>'saved','edo'=>['status'=>'signed']],['kind'=>'sample-rollback']),
    'reconciled outgoing is excluded from rollback');
$entry=['state'=>'saved','draft'=>$receipt,'case'=>['boxes'=>[$seller,$buyer]],'basis'=>['amount'=>'23520.00']];
check(UpdClosing::canReconcile($entry) && !UpdClosing::canReconcile(['state'=>'onec_only'])
    && !UpdClosing::canReconcile(array_replace($entry,['case'=>['boxes'=>[$seller]]])),
    'reconcile requires the journal receipt and both counterparties');
check(!UpdClosing::issuePending(['mode'=>'batch','state'=>'saved','edo'=>['status'=>'signed']],'batch'),
    'signed document is excluded from repeat release');
$label=new ReflectionMethod(UpdCard::class,'closingLabel');
check(str_contains($label->invoke(null,$entry),'Сохранён как черновик')
    && str_contains($label->invoke(null,$entry+['edo'=>['status'=>'signed']]),'Подписан контрагентом'),
    'ERP distinguishes the historical receipt from a verified signature');
check(PagePolicy::commandPage(UpdClosing::RECONCILE)==='rental.invoice-list'
    && Service::commandGrant(UpdClosing::RECONCILE,['role'=>'accountant'])==='finance.write'
    && Service::commandGrant(UpdClosing::RECONCILE,['role'=>'manager'])==='finance.write',
    'status reconciliation stays within the accounting command permission');

$reject=static function(string $case)use($check):void {
    try {
        $check();
    } catch (RuntimeException $error) {
        check($error->getCode()===409,$case);
        return;
    }
    throw new RuntimeException('Unexpected status acceptance: '.$case);
};
$doc['CounteragentBoxId']=$other;
$reject('different recipient requires review');
$doc['CounteragentBoxId']=$buyer['box'];
$doc['UniversalTransferDocumentMetadata']['Total']='23521';
$reject('different amount requires review');
$doc['UniversalTransferDocumentMetadata']['Total']='23520.00';
$doc['IsDeleted']=true;
$reject('deleted outgoing requires review');
unset($doc['IsDeleted']);
$messages[$outgoing]=array_replace($letter,['Entities'=>[['EntityId'=>$other,'EntityType'=>'Attachment']]]);
$reject('different attachment requires review');
$messages[$outgoing]=$letter;
$messages[$draft]=$start+['DraftIsRecycled'=>true,'DraftIsTransformedToMessageIdList'=>[$successor,$outgoing]];
$reject('ambiguous draft lineage requires review');
$messages[$draft]=$start+['DraftIsRecycled'=>true,'DraftIsTransformedToMessageIdList'=>[$draft]];
$reject('cyclic draft lineage terminates without accepting a status');
$messages[$draft]=$start+['DraftIsRecycled'=>true];
$reject('recycled draft without outgoing evidence requires review');
