<?php
declare(strict_types=1);

namespace Modules\Integrations;

use App\{SafeErrors,View};

final class YakovlevTestProgress
{
    public const CONTENT_TYPE = 'text/event-stream';
    private const FASTCGI_FLUSH_BYTES = 8192;

    private int $started;
    private int $lastEvent;

    public function __construct(private ?\Closure $record=null)
    {
        $this->started=$this->lastEvent=hrtime(true);
    }

    public static function recording(\Closure $record): self
    {
        return new self($record);
    }

    public static function stream(callable $command): never
    {
        $progress = new self();
        // Disconnecting the display must not interrupt a journaled 1C operation.
        ignore_user_abort(true);
        ini_set('zlib.output_compression','0');
        if (function_exists('apache_setenv')) apache_setenv('no-gzip','1');
        while (ob_get_level()>0 && @ob_end_clean()) {}
        header('Content-Type: '.self::CONTENT_TYPE.'; charset=utf-8');
        header('Cache-Control: no-store, no-transform');
        header('X-Accel-Buffering: no');
        $progress->send(['type'=>'start']);
        $extra = [];
        try {
            $result = $command($progress);
            [$message,$failed] = $result;
            $extra = $result[2] ?? [];
            $status = 200;
        } catch (\Throwable $error) {
            $status = in_array($error->getCode(),[400,403,404,409,422],true) ? $error->getCode() : 500;
            $message = $status===500 ? 'Не удалось выполнить действие. Код обращения: '.SafeErrors::record($error)
                : $error->getMessage();
            $failed = true;
        }
        session_write_close();
        $progress->send(['type'=>'finish','status'=>$status,'message'=>$message,'failed'=>$failed]+$extra);
        exit;
    }

    public static function dialog(string $id,bool $queueSummary=false): string
    {
        $id = View::e($id);
        return '<dialog id="'.$id.'" class="modal registry-ui-modal registry-ui-modal--probe" aria-labelledby="'.$id.'-title">'
            .'<div class="modal-head"><h2 id="'.$id.'-title" class="modal-title">Ход операции</h2></div>'
            .'<div class="modal-body demo-stack"><p data-progress-state role="status"></p>'
            .($queueSummary ? '<p data-progress-summary></p>' : '')
            .'<p>Общее время <strong data-progress-total>0,0 с</strong></p>'
            .'<div class="table-scroll registry-ui-compact-table-scroll"><table class="table registry-ui-compact-table" data-column-profile="connection-steps" aria-label="Шаги операции">'
            .'<thead><tr><th scope="col">Шаг</th><th scope="col">Состояние</th><th scope="col">Время</th></tr></thead><tbody></tbody></table></div></div>'
            .'<div class="modal-foot"><div class="modal-foot-actions"><button class="btn btn-primary" type="button" data-dialog-close disabled>Закрыть</button></div></div></dialog>';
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

    public function note(string $label,string $result): void
    {
        $this->send(['type'=>'note','label'=>$label,'result'=>$result]);
    }

    public function heartbeat(): int
    {
        if (self::milliseconds($this->lastEvent)>=5000) $this->send(['type'=>'heartbeat']);
        return 0;
    }

    private function send(array $event): void
    {
        $this->lastEvent = hrtime(true);
        $event+=['elapsedMs'=>self::milliseconds($this->started)];
        if ($this->record!==null) {
            ($this->record)($event);
            return;
        }
        $frame = 'data: '.json_encode($event,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n\n";
        // Apache can hold short FastCGI writes until the response ends. SSE clients ignore comments.
        if (PHP_SAPI==='fpm-fcgi' && strlen($frame)<self::FASTCGI_FLUSH_BYTES) {
            $frame = str_pad($frame.':', self::FASTCGI_FLUSH_BYTES-2)."\n\n";
        }
        echo $frame;
        flush();
    }

    private static function milliseconds(int $started): int
    {
        return (int)round((hrtime(true)-$started)/1_000_000);
    }
}
