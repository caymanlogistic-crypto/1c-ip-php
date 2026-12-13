<?php
declare(strict_types=1);

namespace Modules\Rental;

use Modules\Integrations\{Config, PrivateStore};

final class VariableExpenseReceiptPdf
{
    private const MAX_TEXT_BYTES = 65_536;
    private const CACHE_NAMESPACE = 'variable-expense-pdf-v1';
    private const CACHE_DIR = APP_ROOT.'/runtime/'.self::CACHE_NAMESPACE;
    private ?PrivateStore $store = null;
    private ?string $cacheKey = null;
    private array $texts = [];

    public function text(array $row): ?string
    {
        if ((int)$row['pdf_size']<=0 || (int)$row['pdf_size']>2_000_000) return null;
        $sha=$row['pdf_sha'];
        $key=$row['pdf_path'].':'.$sha;
        if (isset($this->texts[$key])) return $this->texts[$key];

        // Verify the source once per calculation, including when a previous extraction can be reused.
        $file=($this->store ??= Config::store())->verifiedPath($row['pdf_path'],$sha);
        $cache=self::CACHE_DIR.'/'.$sha;
        $text=$this->cachedText($cache,$sha);
        if ($text!==null) return $this->texts[$key]=$text;

        if (!is_executable('/usr/bin/pdftotext') || !is_executable('/usr/bin/timeout')) return null;
        $command=['/usr/bin/timeout','-k','1s','1s','/usr/bin/pdftotext','-layout','-nopgbrk','-f','1','-l','1',$file,'-'];
        $process=proc_open($command,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes);
        if (!is_resource($process)) return null;
        $text=stream_get_contents($pipes[1],self::MAX_TEXT_BYTES+1);
        fclose($pipes[1]);
        if (proc_close($process)!==0 || !is_string($text) || strlen($text)>self::MAX_TEXT_BYTES) {
            return null;
        }
        $this->saveText($cache,$sha,$text);
        return $this->texts[$key]=$text;
    }

    private function cachedText(string $path,string $sha): ?string
    {
        if (is_link(self::CACHE_DIR) || is_link($path)) return null;
        $entry=@file_get_contents($path,false,null,0,64+self::MAX_TEXT_BYTES+1);
        if (!is_string($entry) || strlen($entry)<64 || strlen($entry)>64+self::MAX_TEXT_BYTES) return null;
        $text=substr($entry,64);
        return hash_equals($this->signature($sha,$text),substr($entry,0,64)) ? $text : null;
    }

    private function saveText(string $path,string $sha,string $text): void
    {
        $dir=self::CACHE_DIR;
        if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir,0700) && !is_dir($dir)) || !is_writable($dir)) return;
        $temporary=@tempnam($dir,'receipt-');
        if ($temporary===false) return;
        $entry=$this->signature($sha,$text).$text;
        if (@file_put_contents($temporary,$entry)!==strlen($entry) || !@rename($temporary,$path)) {
            @unlink($temporary);
        }
    }

    private function signature(string $sha,string $text): string
    {
        return hash_hmac('sha256',self::CACHE_NAMESPACE.':'.$sha.':'.$text,$this->cacheKey ??= Config::key());
    }
}
