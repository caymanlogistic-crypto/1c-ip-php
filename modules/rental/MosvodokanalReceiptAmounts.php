<?php
declare(strict_types=1);

namespace Modules\Rental;

use Modules\Integrations\Config;

final class MosvodokanalReceiptAmounts
{
    public static function archived(array $row,string $archiveAmount): ?array
    {
        if (!is_executable('/usr/bin/pdftotext') || !is_executable('/usr/bin/timeout')
            || (int)$row['pdf_size']<=0 || (int)$row['pdf_size']>2_000_000) return null;
        $file = Config::store()->verifiedPath($row['pdf_path'],$row['pdf_sha']);
        $command = ['/usr/bin/timeout','-k','1s','1s','/usr/bin/pdftotext','-layout','-nopgbrk','-f','1','-l','1',$file,'-'];
        $process = proc_open($command,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes);
        if (!is_resource($process)) return null;
        $text = stream_get_contents($pipes[1],65_537);
        fclose($pipes[1]);
        if (proc_close($process)!==0 || !is_string($text) || strlen($text)>65_536) return null;
        return self::fromLayout($text,$archiveAmount);
    }

    public static function fromLayout(string $text,string $archiveAmount): ?array
    {
        $count = preg_match_all('/^\h*Итого\h+к\h+оплате\h*:?\h+(\d{1,18}(?:\h\d{3})*[.,]\d{2})\h+руб\.?\h*$/mu',$text,$matches);
        $payable = $count===1
            ? UpdEvidence::money(str_replace(',','.',preg_replace('/\h/u','',$matches[1][0]))) : null;
        $charges = self::currentCharges($text,$archiveAmount);
        if ($charges===null && $payable===null) return null;
        return ($charges ?? [])+['payable'=>$payable];
    }

    private static function currentCharges(string $text,string $archiveAmount): ?array
    {
        $columns = $totals = [];
        foreach (explode("\n",$text) as $line) {
            if (preg_match('/начисл\.\h+расч[её]ты\h+Всего\h+в том числе/u',$line,$header,PREG_OFFSET_CAPTURE)) {
                preg_match_all('/начисл\.|расч[её]ты|Всего/u',$header[0][0],$labels,PREG_OFFSET_CAPTURE);
                foreach ($labels[0] as [$label,$offset]) {
                    $columns[] = mb_strlen(substr($line,0,$header[0][1]+$offset+strlen($label)));
                }
            }
            if (preg_match('/^\h*Итого\h+[-+−]?\d/u',$line)) $totals[] = $line;
        }
        if (count($columns)!==3 || count($totals)!==1) return null;
        $line = $totals[0];
        preg_match_all('/(?<!\S)[+-−]?\d{1,18}\.\d{2}(?!\S)/u',$line,$matches,PREG_OFFSET_CAPTURE);
        $values = array_fill(0,3,[]);
        foreach ($matches[0] as [$number,$offset]) {
            $end = mb_strlen(substr($line,0,$offset+strlen($number)));
            foreach ($columns as $index=>$column) {
                if ($end>=$column-4 && $end<=$column+5) $values[$index][] = str_replace('−','-',ltrim($number,'+'));
            }
        }
        if (count($values[0])!==1 || count($values[1])>1 || count($values[2])!==1) return null;
        $amount = UpdEvidence::money($values[0][0]);
        $adjustment = bcadd($values[1][0] ?? '0.00','0',2);
        $total = bcadd($values[2][0],'0',2);
        if ($amount===null || bcadd($amount,$adjustment,2)!==$total || !in_array($archiveAmount,[$amount,$total],true)) return null;
        return compact('amount','adjustment');
    }
}
