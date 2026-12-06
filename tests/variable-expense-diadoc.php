<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Integrations\YakovlevDiadocApi as Api;

function expect(bool $condition,string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$pdf='%PDF-1.7 invoice fixture';
$filename='Счёт № 12.pdf';
$from=['box'=>Api::SELLER_BOX];
$buyer=['box'=>'11111111-2222-4333-8444-555555555555'];
$message='aaaaaaaa-2222-4333-8444-555555555555';
$entity='bbbbbbbb-2222-4333-8444-555555555555';
$key=hash('sha256','variable-expense-fixture');
$journal=tempnam(sys_get_temp_dir(),'expense-diadoc-');
unlink($journal);
$posts=0;
$removals=0;
$removed=false;
$transformed=false;
$request=static function(string $method,string $url,array $headers,?string $body) use
    ($pdf,$filename,$key,$from,$buyer,$message,$entity,&$posts,&$removals,&$removed,&$transformed): array {
    $path=parse_url($url,PHP_URL_PATH);
    if ($path==='/connect/token') return [200,['token_type'=>'Bearer','access_token'=>'fixture']];
    parse_str(parse_url($url,PHP_URL_QUERY) ?? '',$query);
    $attachment=['EntityType'=>'Attachment','EntityId'=>$entity,
        'DocumentInfo'=>['TypeNamedId'=>'Nonformalized'],'Content'=>['Data'=>base64_encode($pdf)]];
    $draft=['IsDraft'=>true,'FromBoxId'=>$from['box'],'ToBoxId'=>$buyer['box'],'MessageId'=>$message,
        'Entities'=>[$attachment],'DraftIsRecycled'=>$removed];
    if ($transformed) $draft['DraftIsTransformedToMessageIdList']=['cccccccc-2222-4333-8444-555555555555'];
    if ($path==='/V3/PostMessage') {
        expect($method==='POST' && $query===['operationId'=>$key],'Same operation ID when the provider response is lost');
        expect(json_decode($body,true,flags:JSON_THROW_ON_ERROR)===['FromBoxId'=>$from['box'],'ToBoxId'=>$buyer['box'],
            'IsDraft'=>true,'StrictDraftValidation'=>true,'DocumentAttachments'=>[['TypeNamedId'=>'Nonformalized',
                'SignedContent'=>['Content'=>base64_encode($pdf)],'Metadata'=>[['Key'=>'FileName','Value'=>$filename]]]]],
            'Only one unsigned PDF invoice goes into the draft');
        if (++$posts===1) throw new RuntimeException('DIADOC_LOCAL_NETWORK');
        return [200,$draft];
    }
    if ($path==='/V6/GetMessage') {
        expect($method==='GET' && $query['boxId']===$from['box'] && $query['messageId']===$message,'Read the saved draft');
        return [200,$draft];
    }
    if ($path==='/RecycleDraft') {
        expect($method==='POST' && !$transformed && $query===['boxId'=>$from['box'],'draftId'=>$message],'Recycle only the original draft');
        $removals++;
        $removed=true;
        return [200,null];
    }
    throw new RuntimeException('Unexpected endpoint '.$path);
};

try {
    $api=Api::local($request,$journal,['client_id'=>Api::CLIENT,'client_secret'=>'fixture','refresh_token'=>'fixture']);
    (new ReflectionMethod(Api::class,'authorize'))->invoke($api);
    $draft=new ReflectionMethod(Api::class,'draft');
    $document=['number'=>'12','date'=>'2026-12-04'];
    try {
        $draft->invoke($api,$api->receipts(),$from,$buyer,$document,$pdf,$key,$filename);
        throw new LogicException('Expected an uncertain provider response');
    } catch (RuntimeException $error) {
        expect($error->getMessage()==='DIADOC_LOCAL_NETWORK','The first response is uncertain');
    }
    $receipt=$draft->invoke($api,$api->receipts(),$from,$buyer,$document,$pdf,$key,$filename);
    expect($receipt['message']===$message,'The provider returns the draft ID');
    $draft->invoke($api,$api->receipts(),$from,$buyer,$document,$pdf,$key,$filename);
    expect($posts===2,'The confirmed draft is reused');
    $check=new ReflectionMethod(Api::class,'checkExpenseDraft');
    $check->invoke($api,$receipt,$from,$buyer,false);
    $transformed=true;
    try {
        $check->invoke($api,$receipt,$from,$buyer,true);
        throw new LogicException('Expected rollback to stop');
    } catch (RuntimeException $error) {
        expect($error->getCode()===409 && $removals===0,'A transformed draft blocks rollback');
    }
    $transformed=false;
    $remove=new ReflectionMethod(Api::class,'removeDraft');
    $removedReceipt=$remove->invoke($api,$api->receipts(),$from,$buyer,$message,$key,true);
    expect($removedReceipt['removed']===true && $removals===1,'The original draft is recycled and read back');
    echo "PASS: unsigned single PDF, stable retry, exact draft readback and rollback guard\n";
} finally {
    if (is_file($journal)) unlink($journal);
}
