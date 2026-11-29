<?php
declare(strict_types=1);

namespace Modules\Integrations;

use App\SafeErrors;

final class YakovlevTestProgress
{
    public const CONTENT_TYPE = 'text/event-stream';

    private int $started;
    private int $lastEvent;

    public static function stream(callable $command): never
    {
        $progress = new self();
        $progress->started = hrtime(true);
        // Disconnecting the display must not interrupt a journaled 1C operation.
        ignore_user_abort(true);
        ini_set('zlib.output_compression','0');
        if (function_exists('apache_setenv')) apache_setenv('no-gzip','1');
        while (ob_get_level()>0 && @ob_end_clean()) {}
        header('Content-Type: '.self::CONTENT_TYPE.'; charset=utf-8');
        header('Cache-Control: no-store, no-transform');
        header('X-Accel-Buffering: no');
        $progress->send(['type'=>'start']);
        try {
            [$message,$failed] = $command($progress);
            $status = 200;
        } catch (\Throwable $error) {
            $status = in_array($error->getCode(),[400,403,409],true) ? $error->getCode() : 500;
            $message = $status===500 ? 'Не удалось выполнить действие. Код обращения: '.SafeErrors::record($error)
                : $error->getMessage();
            $failed = true;
        }
        session_write_close();
        $progress->send(['type'=>'finish','status'=>$status,'message'=>$message,'failed'=>$failed]);
        exit;
    }

    public function measure(string $label,callable $operation): mixed
    {
        $started = hrtime(true);
        $this->send(['type'=>'step','label'=>$label]);
        $failed = true;
        try {
            $result = $operation();
            $failed = false;
            return $result;
        } finally {
            $this->send(['type'=>'step-end','durationMs'=>self::milliseconds($started),'failed'=>$failed]);
        }
    }

    public function heartbeat(): int
    {
        if (self::milliseconds($this->lastEvent)>=5000) $this->send(['type'=>'heartbeat']);
        return 0;
    }

    private function send(array $event): void
    {
        $this->lastEvent = hrtime(true);
        echo 'data: ',json_encode($event+['elapsedMs'=>self::milliseconds($this->started)],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),"\n\n";
        flush();
    }

    private static function milliseconds(int $started): int
    {
        return (int)round((hrtime(true)-$started)/1_000_000);
    }
}
