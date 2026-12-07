<?php
declare(strict_types=1);

namespace Modules\Rental;

use Modules\Integrations\Config;

final class VariableExpenseReceiptPdf
{
    public static function text(array $row): ?string
    {
        if (!is_executable('/usr/bin/pdftotext') || !is_executable('/usr/bin/timeout')
            || (int)$row['pdf_size']<=0 || (int)$row['pdf_size']>2_000_000) return null;
        $file=Config::store()->verifiedPath($row['pdf_path'],$row['pdf_sha']);
        $command=['/usr/bin/timeout','-k','1s','1s','/usr/bin/pdftotext','-layout','-nopgbrk','-f','1','-l','1',$file,'-'];
        $process=proc_open($command,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes);
        if (!is_resource($process)) return null;
        $text=stream_get_contents($pipes[1],65_537);
        fclose($pipes[1]);
        return proc_close($process)===0 && is_string($text) && strlen($text)<=65_536 ? $text : null;
    }
}
