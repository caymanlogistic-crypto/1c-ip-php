<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Integrations\YakovlevTestRun as Run;

function verify(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function step(array $run,string $slot,bool $add = true): array
{
    return Run::apply($run,$slot,$add,$run['id'],$run['revision']);
}

function blocked(callable $action): void
{
    try {
        $action();
    } catch (RuntimeException $error) {
        verify($error->getCode() === 409,$error->getMessage());
        return;
    }
    throw new RuntimeException('Expected a blocked action');
}

$empty = Run::start();
blocked(fn()=>step($empty,'invoice'));
blocked(fn()=>step($empty,'contract'));
$run = step($empty,'party');
blocked(fn()=>step($run,'invoice'));
blocked(fn()=>step($run,'invoice',false));
blocked(fn()=>Run::apply($run,'party',true,$empty['id'],$empty['revision']));
blocked(fn()=>step($run,'party'));
$existing = $run;
$existing['records']['party']['run'] = 'previous-run';
blocked(fn()=>step($existing,'party',false));
$matched = step($existing,'contract');
verify($matched['records']['contract']['basis'] === $existing['records']['party']['id'],'Reuse exact match');
$existing['records']['party']['kpp'] = '111111111';
blocked(fn()=>step($existing,'contract'));

foreach (['contract','invoice','sale','upd','invitation','draft'] as $slot) $run = step($run,$slot);
$records = $run['records'];
verify($records['invoice']['basis'] === $records['contract']['id'],'Invoice cites the confirmed contract');
verify($records['sale']['posted'] && $records['sale']['basis'] === $records['invoice']['id'],'Post against invoice');
verify($records['upd']['basis'] === $records['sale']['id'],'UPD cites sale');
if (isset($argv[1])) {
    $document = new DOMDocument();
    verify($document->loadXML($records['upd']['xml'],LIBXML_NONET),'Parse UPD');
    verify($document->schemaValidate($argv[1]),'UPD seller XSD');
}
verify($records['invitation']['status'] === 'Ожидает ответа','Invitation pending');
$manifest = $records['draft']['files'];
verify(count($manifest) === 2 && $manifest[$records['upd']['filename']] === hash('sha256',$records['upd']['xml']),'Exact UPD bytes');
verify(str_starts_with(reset($records['draft']['content']),'%PDF-'),'PDF attached');
foreach (['party','contract','invoice','sale','upd'] as $slot) blocked(fn()=>step($run,$slot,false));
foreach (['draft','invitation','upd','sale'] as $slot) $run = step($run,$slot,false);
verify(!$run['records']['sale']['posted'],'Unpost sale');
$reposted = step($run,'sale');
verify($reposted['records']['sale']['id'] === $records['sale']['id'],'Repost without creating another realization');
$run = step($run,'invoice',false);
verify(isset($run['records']['contract']),'Deleting the invoice preserves its contract');
blocked(fn()=>step($run,'invoice',false));
foreach (['contract','party'] as $slot) $run = step($run,$slot,false);
verify($run['records'] === [] && count($run['results']) === 7,'Clean run with receipts');
verify(step($run,'party')['records']['party']['id'] !== $records['party']['id'],'New reference after cleanup');
echo "Yakovlev test scenario OK\n";
