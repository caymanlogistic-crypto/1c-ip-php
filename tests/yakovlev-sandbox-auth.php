<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Integrations\{OnecMapping,Support,YakovlevSandbox,YakovlevSandboxRun,YakovlevTestProgress,YakovlevTestRun};

function check(bool $ok,string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

if (isset($argv[1])) {
    $deny = $argv[1]==='denied';
    YakovlevTestProgress::stream(static function (YakovlevTestProgress $progress) use ($deny): array {
        $id = Support::uuid();
        $calls = [];
        $client = new YakovlevSandbox([],Support::uuid(),1,null,
            static function (string $method,string $url,array $headers,?array $body) use (&$calls,$id,$deny): array {
                check($method==='GET' && $body===null && str_starts_with($url,YakovlevSandbox::BASE),'Demo-only GET');
                $path = rawurldecode($url);
                if (str_contains($path,'Catalog_Организации')) {
                    check(str_contains($path,OnecMapping::ORGANIZATION) && str_contains($path,'$select=Ref_Key'),'Exact minimal access probe');
                    $calls[] = 'auth';
                    return $deny ? [403,null] : [200,['Ref_Key'=>OnecMapping::ORGANIZATION]];
                }
                check(str_contains($path,'Catalog_Контрагенты'),'Expected counterparty lookup');
                $calls[] = 'lookup';
                return [200,['value'=>[['Ref_Key'=>$id,'КПП'=>YakovlevTestRun::PARTY['kpp']]]]];
            }
        );
        $client->reportProgress($progress);
        $actor = random_int(100000000,900000000);
        $directory = APP_ROOT.'/private/integrations';
        if (!is_dir($directory)) mkdir($directory,0700,true);
        $path = $directory.'/yakovlev-sandbox-'.$actor.'.json';
        check(!file_exists($path),'Use an independent run file');
        $service = new YakovlevSandboxRun($client,$actor);
        try {
            $run = $service->read();
            try {
                $service->apply('party',true,Support::uuid(),$run['revision']);
                throw new LogicException('Stale revision was accepted');
            } catch (RuntimeException $error) {
                check($error->getCode()===409 && !$calls,'Stale requests never connect to 1C');
            }
            $run = $service->apply('party',true,$run['id'],$run['revision']);
            check($calls===($deny?['auth']:['auth','lookup']),'Authorization is checked once before the business request');
            check(!isset($run['pending']),'The access probe never creates a pending write');
            $status = $run['results']['party']['status'];
            check($deny ? str_contains($status,YakovlevSandbox::ACCESS_DENIED) : $run['records']['party']['id']===$id,'Access result');
            return [$status,$deny];
        } finally {
            foreach ([$path,$path.'.lock'] as $file) if (is_file($file)) unlink($file);
        }
    });
}

foreach (['allowed','denied'] as $mode) {
    $process = proc_open([PHP_BINARY,__FILE__,$mode],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
    check(is_resource($process),'Start the progress stream test');
    $lines = explode("\n",stream_get_contents($pipes[1]));
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    check(proc_close($process)===0 && $stderr==='','Progress stream subprocess '.$stderr);
    $events = [];
    foreach ($lines as $line) {
        if (str_starts_with($line,'data: ')) $events[] = json_decode(substr($line,6),true,8,JSON_THROW_ON_ERROR);
    }
    $failed = $mode==='denied';
    check($events[1]['label']==='Подключение и авторизация в 1С','The first timed step checks access');
    check($events[2]['type']==='step-end' && $events[2]['failed']===$failed,'The access step reports its result');
    if (!$failed) check($events[3]['label']==='Поиск контрагента в 1С','Search starts after authorization');
    check(end($events)['type']==='finish' && end($events)['failed']===$failed,'Command result');
}

echo "Sandbox authorization step OK\n";
