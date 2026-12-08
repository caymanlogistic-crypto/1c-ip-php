<?php
declare(strict_types=1);

namespace Modules\Rental {
    function is_executable(string $path): bool
    {
        return in_array($path,['/usr/bin/pdftotext','/usr/bin/timeout'],true);
    }

    function proc_open(array $command,array $descriptors,?array &$pipes)
    {
        $GLOBALS['receiptConversions']++;
        $exit = $GLOBALS['receiptConversionFails'] ? 'exit(1);' : '';
        $output = var_export($GLOBALS['receiptLayout'],true);
        $null = PHP_OS_FAMILY==='Windows' ? 'NUL' : '/dev/null';
        $descriptors[0][1] = $descriptors[2][1] = $null;
        return \proc_open([PHP_BINARY,'-r',$exit.'echo '.$output.';'],$descriptors,$pipes);
    }
}

namespace {
    use Modules\Integrations\Config;
    use Modules\Rental\VariableExpenseReceiptPdf;

    require dirname(__DIR__).'/modules/integrations/Config.php';
    require dirname(__DIR__).'/modules/integrations/PrivateStore.php';
    require dirname(__DIR__).'/modules/rental/VariableExpenseReceiptPdf.php';

    define('APP_ROOT',sys_get_temp_dir().'/expense-receipt-'.bin2hex(random_bytes(8)));
    $runtime=APP_ROOT.'/runtime';
    mkdir($runtime,0700,true);
    function checkReceipt(bool $condition,string $message): void
    {
        if (!$condition) throw new RuntimeException($message);
    }

    $GLOBALS['receiptConversions']=0;
    $GLOBALS['receiptConversionFails']=false;
    $GLOBALS['receiptLayout']="Fixture receipt\nAmount 328.30\n";
    $sourceBlobs=[];
    $cache=$runtime.'/variable-expense-pdf-v1';
    $row=static function (string $content) use (&$sourceBlobs): array {
        $path=Config::store()->put('native',$content);
        $sourceBlobs[]=APP_ROOT.'/private/integrations/blobs/'.$path;
        return ['pdf_path'=>$path,'pdf_sha'=>hash('sha256',$content),'pdf_size'=>strlen($content)];
    };
    try {
        $receipt=$row('%PDF-first-fixture');
        $pdfs=new VariableExpenseReceiptPdf();
        checkReceipt($pdfs->text($receipt)===$GLOBALS['receiptLayout']
            && $pdfs->text($receipt)===$GLOBALS['receiptLayout']
            && $GLOBALS['receiptConversions']===1,'The same file is extracted only once per calculation');
        checkReceipt((new VariableExpenseReceiptPdf())->text($receipt)===$GLOBALS['receiptLayout']
            && $GLOBALS['receiptConversions']===1,'Another calculation reuses the extraction');

        $replacement=$row('%PDF-second-fixture');
        $GLOBALS['receiptConversionFails']=true;
        checkReceipt((new VariableExpenseReceiptPdf())->text($replacement)===null
            && $GLOBALS['receiptConversions']===2,'A new PDF checksum requires extraction');
        $GLOBALS['receiptConversionFails']=false;
        checkReceipt((new VariableExpenseReceiptPdf())->text($replacement)===$GLOBALS['receiptLayout']
            && $GLOBALS['receiptConversions']===3,'A failed conversion does not persist in the cache');

        file_put_contents($cache.'/'.$receipt['pdf_sha'],str_repeat('0',64).'Incorrect text');
        checkReceipt((new VariableExpenseReceiptPdf())->text($receipt)===$GLOBALS['receiptLayout']
            && $GLOBALS['receiptConversions']===4,'A damaged cache entry is regenerated');

        file_put_contents($sourceBlobs[0],'%PDF-corrupted');
        $rejected=false;
        try {
            (new VariableExpenseReceiptPdf())->text($receipt);
        } catch (RuntimeException $error) {
            $rejected=$error->getMessage()==='PRIVATE_FILE_CORRUPT';
        }
        checkReceipt($rejected && $GLOBALS['receiptConversions']===4,'Cached text cannot mask a damaged original');
    } finally {
        foreach (array_merge($sourceBlobs,glob($cache.'/*') ?: [],[APP_ROOT.'/private/integrations/key']) as $path) {
            if (is_file($path)) unlink($path);
        }
        foreach ([$cache,$runtime,APP_ROOT.'/private/integrations/blobs/native',APP_ROOT.'/private/integrations/blobs',
            APP_ROOT.'/private/integrations',APP_ROOT.'/private',APP_ROOT] as $path) {
            if (is_dir($path)) rmdir($path);
        }
    }
    echo "Receipt cache reuse, source verification and recovery OK\n";
}
