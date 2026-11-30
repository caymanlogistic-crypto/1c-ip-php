<?php
declare(strict_types=1);

namespace Modules\Integrations;

final class YakovlevSandboxRun
{
    public const GROUPS = ['party','contract','invoice','sale','upd'];
    public const UNCONFIRMED = '1С пока не подтвердила результат.';
    private const UPD_NOT_FOUND = 'УПД в 1С не найден. Можно повторить создание или отменить попытку.';
    private const UPD_ISSUED = 'Оформлен в демобазе';
    private string $file;

    public function __construct(private YakovlevSandbox $client,int $actor)
    {
        $suffix = $client->production ? '-production-planex' : (isset($client->reference['rent']) ? '-rent' : '');
        $this->file = APP_ROOT.'/private/integrations/yakovlev-sandbox-'.$actor.$suffix.'.json';
    }

    public function read(): array
    {
        $handle = fopen($this->file.'.lock','c');
        if (!$handle || !flock($handle,LOCK_EX)) throw new \RuntimeException('ONEC_SANDBOX_LOCK');
        try {
            if (!is_file($this->file)) $this->save($this->newRun());
            $run = $this->load();
            if ($this->client->reference!==null && !isset($run['reference']) && !isset($run['pending']) && !isset($run['contract'])
                && !array_diff_key($run['records'],['party'=>true])) {
                $run['reference'] = $this->client->reference;
                $run['revision']++;
                $this->save($run);
            }
            if ($contract = self::contractRecord($run)) {
                $run['records']['contract'] = $contract;
                $run['results']['contract'] = ($run['results']['contract']??[])+$contract;
            }
            return $run;
        } finally {
            fclose($handle);
        }
    }

    public static function hasRentalUpd(?array $run): bool
    {
        return isset($run['reference']['rent'],$run['records']['upd']['id'],$run['results']['upd']['id'])
            && !isset($run['pending'])
            && $run['results']['upd']['id']===$run['records']['upd']['id']
            && ($run['results']['upd']['status']??null)===self::UPD_ISSUED;
    }

    public function draftUpd(string $id,int $revision): array
    {
        return $this->referenceUpd($id,$revision);
    }

    public function referenceUpd(string $id,int $revision,?string $downloadId=null): array
    {
        $handle = fopen($this->file.'.lock','c');
        if (!$handle || !flock($handle,LOCK_EX)) throw new \RuntimeException('ONEC_SANDBOX_LOCK');
        try {
            $run = $this->load();
            if ($id!==$run['id'] || $revision!==$run['revision']) {
                throw new \RuntimeException('Прогон изменился. Проверьте текущий УПД и повторите действие.',409);
            }
            $record = $run['records']['upd']??[];
            $rental = isset($run['reference']['rent']);
            if ($downloadId!==null && ($downloadId!==($record['id']??null) || isset($run['pending']))) {
                throw new \RuntimeException('Учебный документ не найден.',404);
            }
            if (($downloadId===null || $rental) && !self::hasRentalUpd($run)) {
                throw new \RuntimeException('Сначала оформите УПД аренды в демобазе 1С.',409);
            }
            $firstFormation = !empty($record['xml_details']) && !isset($record['xml_formed_at']);
            if ($firstFormation) {
                $run['records']['upd']['xml_formed_at'] =
                    (new \DateTimeImmutable('now',new \DateTimeZone('Europe/Moscow')))->format(DATE_ATOM);
            }
            $render = YakovlevReferenceDocuments::upd($run);
            if ($firstFormation) $this->save($run);
            return $render;
        } finally {
            fclose($handle);
        }
    }

    public static function canRetryUpd(array $run): bool
    {
        $pending=$run['pending']??[];
        $saleId=$run['records']['sale']['id']??null;
        return ($pending['kind']??null)==='upd' && ($pending['operation']??null)==='upd-create'
            && isset($pending['id'],$run['reference']) && !isset($run['records']['upd'])
            && $saleId!==null && ($run['upd_intent']??null)===$saleId;
    }

    public static function canCancelUpd(array $run): bool
    {
        return self::canRetryUpd($run) && ($run['pending']['absence_confirmed']??false)===true;
    }

    public static function canRetryDeletion(array $run): bool
    {
        $pending = $run['pending']??[];
        $group = $pending['kind']??null;
        if (($pending['operation']??null)!=='delete' || ($pending['still_present']??null)!==true
            || !in_array($group,self::cleanupOrder($run),true)) return false;
        $record = $group==='contract' ? self::contractRecord($run) : ($run['records'][$group]??null);
        if (!$record && $group==='upd') {
            return isset($pending['id'],$run['upd_draft']) && $pending['id']===$run['upd_draft'];
        }
        return !empty($record['owned']) && ($record['run']??null)===$run['id'] && $record['id']===($pending['id']??null);
    }

    public function retryDeletion(string $id,int $revision): string
    {
        $handle = fopen($this->file.'.lock','c');
        if (!$handle || !flock($handle,LOCK_EX)) throw new \RuntimeException('ONEC_SANDBOX_LOCK');
        try {
            $run = $this->load();
            if ($id!==$run['id'] || $revision!==$run['revision'] || !self::canRetryDeletion($run)) {
                throw new \RuntimeException('Состояние прогона изменилось. Проверьте статус удаления.',409);
            }
            $run['revision']++;
            $group = $this->reconcilePending($run,true);
            $this->save($run);
            if (!isset($run['pending'])) return 'Удаление подтверждено в 1С. Можно продолжить очистку прогона.';
            if (!self::canRetryDeletion($run)) return 'Очистка приостановлена. Проверьте статус в строке этапа.';
            return $this->cleanGroup($run,$group,false)
                ?? 'Удаление подтверждено в 1С. Можно продолжить очистку прогона.';
        } finally {
            fclose($handle);
        }
    }

    public function apply(string $group,bool $add,string $id,int $revision,bool $retry=false): array
    {
        if (!in_array($group,self::GROUPS,true) || (in_array($group,['sale','upd'],true) && $this->client->saleSample===null)) {
            throw new \RuntimeException('Действие для демобазы ещё недоступно.',403);
        }
        $handle = fopen($this->file.'.lock','c');
        if (!$handle || !flock($handle,LOCK_EX)) throw new \RuntimeException('ONEC_SANDBOX_LOCK');
        try {
            $run = $this->load();
            if ($id!==$run['id'] || $revision!==$run['revision']) {
                throw new \RuntimeException('Состояние прогона изменилось. Обновите страницу.',409);
            }
            if ($retry) {
                if ($group!=='upd' || !$add || $this->client->reference===null || !self::canRetryUpd($run))
                    throw new \RuntimeException('Повтор создания УПД для этого прогона недоступен.',409);
                $retryId=OnecMapping::guid($run['pending']['id']);
            } elseif ($reason=self::problem($run,$group,$add)) {
                throw new \RuntimeException($reason,409);
            }
            if ($group==='upd' && $add && isset($run['reference']['rent']) && !isset($run['upd_intent'])) {
                $rent = &$run['reference']['rent'];
                $configured = $this->client->reference['rent']??[];
                if (YakovlevRentalExample::hasUpdDetails($configured)) {
                    $rent['seller']['okpo'] = $configured['seller']['okpo'];
                    $rent['seller']['phone'] = $configured['seller']['phone'];
                    $rent['buyer']['bank'] = $configured['buyer']['bank'];
                }
                if (!YakovlevRentalExample::hasUpdDetails($rent)) {
                    throw new \RuntimeException('Для УПД заполните ОКПО и телефон ИП Яковлева и банковские реквизиты ПЛАНЭКС.',409);
                }
            }
            $run['revision']++;
            if ($group==='upd' && !$add) {
                $this->cleanGroup($run,$group,true);
                return $run;
            }
            try {
                $detachParty = !$add && $group==='party' && self::hasBorrowedParty($run);
                if (!$detachParty) $this->client->checkAccess();
                $result = match ($group) {
                    'sale' => $this->changeSale($run,$add),
                    'upd' => $this->issueUpd($run,$retryId??null),
                    default => $add ? $this->create($run,$group) : $this->remove($run,$group),
                };
                $run['results'][$group] = $result;
            } catch (\Throwable $error) {
                $code = preg_match('/\AONEC_[A-Z0-9_]+\z/D',$error->getMessage()) ? $error->getMessage() : 'ONEC_SANDBOX_STEP_FAILED';
                $attempt = $run['pending']??null;
                if ($attempt) $run['pending']['failure_code']=$code;
                $run['results'][$group] = $this->receipt($attempt['id']??'—',$run['id'],isset($run['pending'])
                    ? self::UNCONFIRMED.' · '.$code : 'Ошибка проверки · '.$code);
                if ($error instanceof YakovlevOnecHttpError && $attempt) {
                    $run['pending']['provider_error'] = $error->details;
                    $this->save($run);
                }
                if ($attempt) $this->confirmUnknown($run);
            }
            $this->save($run);
            return $run;
        } finally {
            fclose($handle);
        }
    }

    public function clean(string $id,int $revision,bool $saleOnly=false): string
    {
        $handle = fopen($this->file.'.lock','c');
        if (!$handle || !flock($handle,LOCK_EX)) throw new \RuntimeException('ONEC_SANDBOX_LOCK');
        try {
            $run = $this->load();
            if ($id!==$run['id'] || $revision!==$run['revision'] || isset($run['pending'])) {
                throw new \RuntimeException('Состояние прогона изменилось. Обновите страницу или завершите сверку.',409);
            }
            $groups = self::cleanupOrder($run);
            if ($saleOnly) {
                if (!in_array('sale',$groups,true) || in_array('upd',$groups,true)) {
                    throw new \RuntimeException('Реализация недоступна для удаления.',409);
                }
                $groups = ['sale'];
            }
            if (!$groups && !isset($run['records']['party'])) {
                throw new \RuntimeException('В прогоне нет записей для очистки.',409);
            }
            $run['revision']++;
            foreach ($groups as $index=>$group) {
                $notice = $this->cleanGroup($run,$group,$index===0);
                if ($notice!==null) return $notice;
            }
            if (!$saleOnly) {
                if (isset($run['records']['party'])) {
                    $party = $run['records']['party'];
                    $run['results']['party'] = array_replace($party,['status'=>'Существующая карточка сохранена в 1С']);
                    unset($run['records']['party']);
                }
                $fresh = $this->newRun();
                $run['id'] = $fresh['id'];
                unset($run['reference'],$run['reference_item_keys']);
                if (isset($fresh['reference'])) $run['reference'] = $fresh['reference'];
                $this->save($run);
            }
            return $saleOnly?'Реализация удалена из демобазы.':'Прогон очищен. Можно начать заново.';
        } finally {
            fclose($handle);
        }
    }

    private function cleanGroup(array &$run,string $group,bool $checkAccess): ?string
    {
        for ($resume=0; ; $resume++) {
            try {
                if ($checkAccess && $resume===0) $this->client->checkAccess();
                $run['results'][$group] = match ($group) {
                    'upd' => $this->deleteUpd($run),
                    'sale' => $this->deleteSale($run),
                    default => $this->remove($run,$group),
                };
                $this->save($run);
                return null;
            } catch (\Throwable $error) {
                $code = preg_match('/\AONEC_[A-Z0-9_]+\z/D',$error->getMessage()) ? $error->getMessage() : 'ONEC_SANDBOX_CLEANUP_FAILED';
                $pending = isset($run['pending']);
                if ($pending) {
                    $run['pending']['failure_code']=$code;
                    if ($error instanceof YakovlevOnecHttpError) $run['pending']['provider_error']=$error->details;
                }
                $previous = $group==='contract' ? self::contractRecord($run) : ($run['records'][$group]??null);
                $failure = $this->receipt(
                    $run['pending']['id']??$previous['id']??'—', $run['id'],
                    ($pending?self::UNCONFIRMED:'Ошибка очистки').' · '.$code
                );
                $run['results'][$group] = array_replace($previous??[],$failure);
                $this->save($run);
                $prefix = 'Очистка приостановлена на шаге «'.YakovlevTestRun::GROUPS[$group][0].'». ';
                if ($pending) {
                    if (!$this->confirmUnknown($run)) {
                        return $prefix.explode(' · ONEC_',$run['results'][$group]['status'],2)[0];
                    }
                    if (!in_array($group,self::cleanupOrder($run),true)) return null;
                    // A confirmed unpost or flag change allows the next substep to run.
                    // Verify again if a later substep also loses its response.
                    if ($resume<2) continue;
                    return $prefix.'1С подтвердила последний выполненный шаг. Очистку можно продолжить.';
                }
                if ($code===YakovlevSandbox::NETWORK_TIMEOUT) return $prefix.YakovlevSandbox::TIMEOUT_MESSAGE;
                return $prefix.(YakovlevSandbox::accessFailure($code)??'Подробности указаны в таблице.');
            }
        }
    }

    private function confirmUnknown(array &$run): bool
    {
        foreach ([5,15] as $delay) {
            $this->client->waitForConfirmation($delay);
            $this->reconcilePending($run);
            $this->save($run);
            if (!isset($run['pending'])) return true;
        }
        return false;
    }

    public static function cleanupOrder(array $run): array
    {
        $order = [];
        if (isset($run['records']['upd']) || isset($run['upd_intent'])) $order[] = 'upd';
        if (isset($run['records']['sale'])) $order[] = 'sale';
        if (isset($run['records']['invoice'])) $order[] = 'invoice';
        if (isset($run['contract'])) $order[] = 'contract';
        if (!empty($run['records']['party']['owned'])) $order[] = 'party';
        return $order;
    }

    private function deleteSale(array &$run): array
    {
        $record = $run['records']['sale'];
        if (empty($record['owned']) || $record['run']!==$run['id'] || isset($run['records']['upd']) || isset($run['upd_intent'])) {
            throw new \RuntimeException('ONEC_SANDBOX_SALE_CLEANUP_DENIED');
        }
        $row = $this->client->get('sale',$record['id']);
        if (!$row || !YakovlevSandboxSale::verified($run,$row,$this->client->item)) {
            throw new \RuntimeException('ONEC_SANDBOX_SALE_CHANGED');
        }
        if (($row['ЭтоУниверсальныйДокумент']??null)!==false) {
            throw new \RuntimeException('ONEC_SANDBOX_UPD_FLAG_LINKED');
        }
        if ($row['Posted']) {
            $run['results']['sale'] = $this->changeSale($run,false);
            $this->save($run);
            $row = $this->client->get('sale',$record['id']);
            if (!$row || !YakovlevSandboxSale::verified($run,$row,$this->client->item) || $row['Posted']) {
                throw new \RuntimeException('ONEC_SANDBOX_SALE_POSTING_READBACK');
            }
        }
        if ($this->issuedFor($run,$record['id'])) {
            throw new \RuntimeException('ONEC_SANDBOX_FOREIGN_DEPENDENCY');
        }
        $this->deleteConfirmed($run,'sale',$row);
        unset($run['records']['sale'],$run['pending']);
        return array_replace($record,['status'=>'Удалена из демобазы','posted'=>false]);
    }

    private function issueUpd(array &$run,?string $retryId=null): array
    {
        $sale = $this->verifiedSale($run);
        if (!$sale['Posted']) throw new \RuntimeException('ONEC_SANDBOX_UPD_REQUIRES_POSTED_SALE');
        $links = $this->issuedFor($run,$sale['Ref_Key']);
        $ownedIntent = ($run['upd_intent']??null)===$sale['Ref_Key'];
        if ($retryId!==null && (!$ownedIntent || ($sale['ЭтоУниверсальныйДокумент']??null)!==true)) {
            throw new \RuntimeException('ONEC_SANDBOX_UPD_CHANGED');
        }
        if ($ownedIntent && isset($run['reference'])) return $this->issueReference($run,$sale,$links,$retryId);
        if ($links && $ownedIntent) {
            $result = $this->confirmIssued($run,$links);
            unset($run['pending']);
            return $result;
        }
        if ($links || (($sale['ЭтоУниверсальныйДокумент']??null)===true && !$ownedIntent)) {
            throw new \RuntimeException('ONEC_SANDBOX_UPD_ALREADY_LINKED');
        }
        $run['upd_intent'] = $sale['Ref_Key'];

        $this->changeUpdFlag($run,$sale,true);
        $links = $this->issuedFor($run,$sale['Ref_Key']);
        if (isset($run['reference'])) return $this->issueReference($run,$sale,$links);
        if (!$links) {
            $run['pending'] = ['operation'=>'upd-issue','kind'=>'upd','id'=>$sale['Ref_Key']];
            $this->save($run);
            $this->client->setSalePosted($sale['Ref_Key'],true);
            $links = $this->issuedFor($run,$sale['Ref_Key']);
        }
        $result = $this->confirmIssued($run,$links);
        unset($run['pending']);
        return $result;
    }

    private function issueReference(array &$run,array $sale,array $links,?string $retryId=null): array
    {
        if (count($links)>1) throw new \RuntimeException('ONEC_SANDBOX_UPD_LINK_NOT_UNIQUE');
        $linked = $links[0]??null;
        if ($retryId!==null) {
            if ($linked && $linked['Ref_Key']!==$retryId) throw new \RuntimeException('ONEC_SANDBOX_UPD_ALREADY_LINKED');
            $linked=$this->client->get('upd',$retryId) ?? $linked;
        }
        if (isset($run['upd_draft']) && (!$linked || $linked['Ref_Key']!==$run['upd_draft'])) {
            throw new \RuntimeException('ONEC_SANDBOX_UPD_CHANGED');
        }
        if (!$linked) {
            $key = $retryId ?? Support::uuid();
            $body = YakovlevSandboxUpd::body($sale,$run['records']['invoice'],$key);
            if ($this->client->get('upd',$key)!==null) throw new \RuntimeException('ONEC_SANDBOX_ID_EXISTS');
            $run['pending'] = ['operation'=>'upd-create','kind'=>'upd','id'=>$key];
            $this->save($run);
            $this->client->create('upd',$body);
            $linked = $this->rememberIssuedDraft($run,$this->client->get('upd',$key));
        }
        if (!YakovlevSandboxUpd::verified($run,$linked)) {
            throw new \RuntimeException('ONEC_SANDBOX_UPD_READBACK');
        }
        if (!$linked['Posted']) {
            $key = $linked['Ref_Key'];
            $run['upd_draft'] = $key;
            $run['pending'] = ['operation'=>'upd-post','kind'=>'upd','id'=>$key];
            $this->save($run);
            $this->client->postReferenceIssued($key);
        }
        $result = $this->confirmIssued($run,$this->issuedFor($run,$sale['Ref_Key']),$linked['Ref_Key']);
        unset($run['pending'],$run['upd_draft']);
        return $result;
    }

    private function rememberIssuedDraft(array &$run,?array $draft): array
    {
        if (!$draft || !YakovlevSandboxUpd::verified($run,$draft)) {
            throw new \RuntimeException('ONEC_SANDBOX_UPD_READBACK');
        }
        $run['upd_draft'] = $draft['Ref_Key'];
        unset($run['pending']);
        $this->save($run);
        return $draft;
    }

    private function findPendingIssued(array $run,string $id,string $saleId): ?array
    {
        $issued = $this->client->get('upd',$id);
        if ($issued===null && ($this->issuedFor($run,$saleId) || $this->client->linkedIssued($saleId))) {
            throw new \RuntimeException('ONEC_SANDBOX_UPD_ALREADY_LINKED');
        }
        return $issued;
    }

    private function foundDuringCancellation(array &$run,array $issued): array
    {
        $draft = $this->rememberIssuedDraft($run,$issued);
        return $this->receipt($draft['Ref_Key'],$run['id'],'УПД найден в 1С. Сначала уберите его.');
    }

    private function finishUpdCancellation(array &$run,string $id,string $saleId): array
    {
        if ($issued = $this->findPendingIssued($run,$id,$saleId)) {
            return $this->foundDuringCancellation($run,$issued);
        }
        unset($run['pending'],$run['upd_intent'],$run['upd_draft']);
        return $this->receipt($id,$run['id'],'Попытка создания УПД отменена. Можно откатить предыдущие шаги.');
    }

    private function deleteUpd(array &$run): array
    {
        $sale = $this->verifiedSale($run);
        if (self::canCancelUpd($run)) {
            $id = $run['pending']['id'];
            if ($issued = $this->findPendingIssued($run,$id,$sale['Ref_Key'])) {
                return $this->foundDuringCancellation($run,$issued);
            }
            $this->changeUpdFlag($run,$sale,false,$id);
            return $this->finishUpdCancellation($run,$id,$sale['Ref_Key']);
        }
        $links = $this->issuedFor($run,$sale['Ref_Key']);
        $record = $run['records']['upd']??null;
        if (!$record && ($run['upd_intent']??null)===$sale['Ref_Key']) {
            if (!$links && isset($run['upd_draft']) && ($draft=$this->client->get('upd',$run['upd_draft']))) {
                if (!YakovlevSandboxUpd::verified($run,$draft)) {
                    throw new \RuntimeException('ONEC_SANDBOX_UPD_CHANGED');
                }
                $links = [$draft];
            }
            if (!$links) {
                $this->changeUpdFlag($run,$sale,false);
                unset($run['upd_intent'],$run['upd_draft']);
                return $this->receipt($sale['Ref_Key'],$run['id'],'Режим УПД снят');
            }
            if (isset($run['upd_draft']) && count($links)===1 && $links[0]['Ref_Key']===$run['upd_draft']
                && YakovlevSandboxUpd::verified($run,$links[0])) {
                $record = $this->receipt($links[0]['Ref_Key'],$run['id'],'Черновик счёта-фактуры') + ['owned'=>true];
            } else {
                $record = $this->confirmIssued($run,$links);
            }
            $this->save($run);
        }
        if (!$record || empty($record['owned']) || $record['run']!==$run['id']) {
            throw new \RuntimeException('ONEC_SANDBOX_NOT_OWNED');
        }
        if (count($links)>1 || ($links && $links[0]['Ref_Key']!==$record['id'])) {
            throw new \RuntimeException('ONEC_SANDBOX_FOREIGN_DEPENDENCY');
        }
        $issued = $this->client->get('upd',$record['id']);
        if ($issued && !YakovlevSandboxUpd::verified($run,$issued)) {
            throw new \RuntimeException('ONEC_SANDBOX_UPD_CHANGED');
        }
        $this->changeUpdFlag($run,$sale,false);
        if ($issued) $issued = $this->client->get('upd',$record['id']);
        if ($issued) {
            if (!YakovlevSandboxUpd::verified($run,$issued)) throw new \RuntimeException('ONEC_SANDBOX_UPD_CHANGED');
            if ($issued['Posted']) {
                $run['pending'] = ['operation'=>'upd-unpost','kind'=>'upd','id'=>$record['id']];
                $this->save($run);
                $this->client->unpostIssued($record['id']);
                $issued = $this->client->get('upd',$record['id']);
                if (!$issued || !YakovlevSandboxUpd::verified($run,$issued) || $issued['Posted']) {
                    throw new \RuntimeException('ONEC_SANDBOX_UPD_UNPOST_READBACK');
                }
                unset($run['pending']);
                $this->save($run);
            }
            $this->deleteConfirmed($run,'upd',$issued);
        }
        unset($run['records']['upd'],$run['pending'],$run['upd_intent'],$run['upd_draft']);
        return array_replace($record,['status'=>'Удалён из демобазы']);
    }

    private function changeUpdFlag(array &$run,array $sale,bool $enabled,?string $cancelCreateId=null): void
    {
        if (!is_bool($sale['ЭтоУниверсальныйДокумент']??null)) throw new \RuntimeException('ONEC_SANDBOX_UPD_FLAG_MISSING');
        if ($sale['ЭтоУниверсальныйДокумент']===$enabled) return;
        $run['pending'] = ['operation'=>'upd-flag','kind'=>'upd','id'=>$sale['Ref_Key'],'enabled'=>$enabled];
        if ($cancelCreateId!==null) $run['pending']['cancel_create_id'] = $cancelCreateId;
        $this->save($run);
        $this->client->setUniversal($sale['Ref_Key'],$sale['DataVersion']??'',$enabled);
        if (($this->verifiedSale($run)['ЭтоУниверсальныйДокумент']??null)!==$enabled) {
            throw new \RuntimeException('ONEC_SANDBOX_UPD_FLAG_READBACK');
        }
        if (!$enabled && $cancelCreateId===null) {
            unset($run['pending']);
            $this->save($run);
        }
    }

    private function issuedFor(array $run,string $saleId): array
    {
        if (!isset($run['reference'])) return $this->client->linkedIssued($saleId);
        // The reference contract belongs to this run. 1C may not find composite basis
        // values when filtering them as text, even though the typed link is saved.
        $contract = OnecMapping::guid($run['contract']['id']??null);
        $rows = $this->client->lookup('upd',"ДоговорКонтрагента_Key eq guid'$contract' and DeletionMark eq false",['Ref_Key']);
        if (count($rows)>1) throw new \RuntimeException('ONEC_SANDBOX_UPD_LINK_NOT_UNIQUE');
        if (!$rows) return [];
        $issued = $this->client->get('upd',OnecMapping::guid($rows[0]['Ref_Key']));
        if (!$issued || $saleId!==($run['records']['sale']['id']??null) || !YakovlevSandboxUpd::verified($run,$issued)) {
            throw new \RuntimeException('ONEC_SANDBOX_FOREIGN_DEPENDENCY');
        }
        return [$issued];
    }

    private function verifiedSale(array $run): array
    {
        $record = $run['records']['sale']??null;
        if (!$record || empty($record['owned']) || $record['run']!==$run['id']) {
            throw new \RuntimeException('ONEC_SANDBOX_NOT_OWNED');
        }
        $sale = $this->client->get('sale',$record['id']);
        if (!$sale || !YakovlevSandboxSale::verified($run,$sale,$this->client->item)) {
            throw new \RuntimeException('ONEC_SANDBOX_SALE_CHANGED');
        }
        return $sale;
    }

    private function confirmIssued(array &$run,array $links,?string $expectedId=null): array
    {
        $sale = $this->verifiedSale($run);
        if (!$sale['Posted'] || ($sale['ЭтоУниверсальныйДокумент']??null)!==true
            || count($links)!==1 || !YakovlevSandboxUpd::verified($run,$links[0])
            || $links[0]['Posted']!==true || ($expectedId!==null && $links[0]['Ref_Key']!==$expectedId)) {
            throw new \RuntimeException('ONEC_SANDBOX_UPD_READBACK');
        }
        $issued = $links[0];
        $receipt = $this->receipt($issued['Ref_Key'],$run['id'],self::UPD_ISSUED);
        $receipt['date'] = substr($issued['Date'],0,10);
        if (YakovlevRentalExample::hasUpdDetails($run['reference']['rent']??[])) {
            $receipt['xml_details'] = true;
        }
        return $run['records']['upd'] = $receipt + array_intersect_key($run['records']['invoice'],YakovlevTestRun::TOTALS) + [
            'owned'=>true,'number'=>$issued['Number'],'basis'=>$sale['Ref_Key'],'basis_number'=>$sale['Number'],
        ];
    }

    private function reconcileUpd(array &$run,array $pending): ?array
    {
        $sale = $this->verifiedSale($run);
        if ($pending['operation']==='upd-flag' && isset($pending['cancel_create_id'])) {
            $id = $pending['cancel_create_id'];
            $enabled = $sale['ЭтоУниверсальныйДокумент']??null;
            if ($enabled===false) return $this->finishUpdCancellation($run,$id,$sale['Ref_Key']);
            if ($enabled!==true) throw new \RuntimeException('ONEC_SANDBOX_UPD_FLAG_READBACK');
            $pending = $run['pending'] = ['operation'=>'upd-create','kind'=>'upd','id'=>$id];
        }
        if ($pending['operation']==='upd-create') {
            $issued = $this->findPendingIssued($run,$pending['id'],$sale['Ref_Key']);
            if ($issued===null && self::canRetryUpd($run)) {
                $run['pending']['absence_confirmed'] = true;
                return null;
            }
            $draft = $this->rememberIssuedDraft($run,$issued);
            return $this->receipt($draft['Ref_Key'],$run['id'],'Счёт-фактура записан. Можно завершить проведение.');
        }
        if ($pending['operation']==='upd-unpost') {
            $issued = $this->client->get('upd',$pending['id']);
            if (!$issued || !YakovlevSandboxUpd::verified($run,$issued) || $issued['Posted']) {
                throw new \RuntimeException('ONEC_SANDBOX_UPD_UNPOST_READBACK');
            }
            return $this->receipt($pending['id'],$run['id'],'Проведение снято. Можно продолжить удаление.');
        }
        if (($sale['ЭтоУниверсальныйДокумент']??null)!==($pending['enabled']??true)) {
            throw new \RuntimeException('ONEC_SANDBOX_UPD_FLAG_READBACK');
        }
        if (empty($pending['enabled']) && $pending['operation']==='upd-flag') {
            return $this->receipt($pending['id'],$run['id'],'Режим УПД снят. Можно продолжить удаление.');
        }
        $links = $this->issuedFor($run,$sale['Ref_Key']);
        if (!$links && ($pending['operation']==='upd-flag'
            || ($pending['operation']==='upd-issue' && isset($run['reference'])))) {
            return $this->receipt($pending['id'],$run['id'],'Режим УПД включён. Можно завершить оформление.');
        }
        $result = $this->confirmIssued($run,$links,$pending['operation']==='upd-post'?$pending['id']:null);
        unset($run['upd_draft']);
        return $result;
    }

    public function reconcile(string $id,int $revision): string
    {
        $handle = fopen($this->file.'.lock','c');
        if (!$handle || !flock($handle,LOCK_EX)) throw new \RuntimeException('ONEC_SANDBOX_LOCK');
        try {
            $run = $this->load();
            if ($id!==$run['id'] || $revision!==$run['revision'] || !isset($run['pending'])) {
                throw new \RuntimeException('Состояние прогона изменилось. Обновите страницу.',409);
            }
            $display = $this->reconcilePending($run,true);
            $run['revision']++;
            $this->save($run);
            return $display;
        } finally {
            fclose($handle);
        }
    }

    private function reconcilePending(array &$run,bool $checkAccess=false): string
    {
        $pending = $run['pending'];
        $group = $pending['kind'];
        $record = $group==='contract' ? self::contractRecord($run) : ($run['records'][$group]??null);
        $status = self::UNCONFIRMED;
        $code = $pending['failure_code']??null;
        unset($run['pending']['absence_confirmed'],$run['pending']['still_present']);
        try {
            if ($checkAccess) $this->client->checkAccess();
            $operation = $pending['operation'];
            $isUpd = str_starts_with($operation,'upd-');
            $row = $isUpd ? null : $this->client->get($group,$pending['id']);
            if ($isUpd) {
                $result = $this->reconcileUpd($run,$pending);
                if ($result===null) $status = self::UPD_NOT_FOUND;
                else unset($run['pending']);
            } elseif ($operation==='create' && $row && ($row['DeletionMark']??null)===false
                && $this->matchesPending($pending,$row)) {
                $result = $this->confirmCreated($run,$group,$row);
                unset($run['pending']);
            } elseif (($operation==='post' || $operation==='unpost') && $row
                && ($row['Posted']??null)===($operation==='post')) {
                $result = $this->confirmCreated($run,$group,$row);
                unset($run['pending']);
            } elseif ($operation==='delete' && $row===null) {
                $prior = $record??$run['results'][$group]??null;
                if ($group==='contract') unset($run['contract']);
                else unset($run['records'][$group]);
                if ($group==='upd') unset($run['upd_intent'],$run['upd_draft']);
                $status = 'Удаление подтверждено в 1С';
                if ($prior) $result = array_replace($prior,['status'=>$status]);
                unset($run['pending']);
            } elseif ($operation==='delete' && $row) {
                $document = in_array($group,['sale','invoice','upd'],true);
                $run['pending']['still_present'] = ($row['DeletionMark']??null)===false
                    && (!$document || ($row['Posted']??null)===false);
                if ($group==='sale') {
                    $run['pending']['still_present'] = $run['pending']['still_present']
                        && ($row['ЭтоУниверсальныйДокумент']??null)===false
                        && YakovlevSandboxSale::verified($run,$row,$this->client->item);
                }
                $status = $group==='sale' && ($row['Posted']??null)===false
                    ? 'Проведение снято. Реализация осталась в 1С.' : 'Запись осталась в 1С.';
                $status .= self::canRetryDeletion($run) ? ' Можно повторить удаление.' : ' Проверьте состояние записи.';
                $result = array_replace($record??[],
                    $this->receipt($pending['id'],$run['id'],$status.($code!==null?' · '.$code:'')));
                if (isset($record['date'])) $result['date'] = $record['date'];
            }
        } catch (\Throwable $error) {
            $reason = $error->getMessage();
            $status = YakovlevSandbox::accessFailure($reason)
                ?? ($reason===YakovlevSandbox::NETWORK_TIMEOUT ? YakovlevSandbox::TIMEOUT_MESSAGE : self::UNCONFIRMED);
            if (in_array($reason,['ONEC_SANDBOX_UPD_ALREADY_LINKED','ONEC_SANDBOX_FOREIGN_DEPENDENCY'],true)) $code = $reason;
        }
        if (!isset($result)) {
            if ($code!==null) $status.=' · '.$code;
            $receipt = $this->receipt($pending['id'],$run['id'],$status);
            $result = array_replace($record??[],$receipt);
        }
        $run['results'][$group] = $result;
        return $group;
    }

    private function matchesPending(array $pending,array $row): bool
    {
        if (isset($pending['expect'])) {
            return !array_diff_assoc($pending['expect'],array_intersect_key($row,$pending['expect']));
        }
        // Attempts made before the first reconciliation release contain only the assigned UUID.
        return $pending['kind']==='party' && ($row['Description']??null)==='ПЛАНЭКС (тест ERP)'
            && ($row['ИНН']??null)===YakovlevTestRun::PARTY['inn']
            && ($row['КПП']??null)===YakovlevTestRun::PARTY['kpp'];
    }

    public static function problem(array $run,string $group,bool $add): ?string
    {
        if (!in_array($group,self::GROUPS,true)) return 'Действие для демобазы ещё недоступно.';
        if (isset($run['pending'])) {
            return $group==='upd' && !$add && self::canCancelUpd($run) ? null : self::UNCONFIRMED;
        }
        if ($group==='upd' && !$add && isset($run['upd_draft'],$run['upd_intent'])) return null;
        $invoiceDraft = isset($run['reference'],$run['records']['invoice']) && empty($run['records']['invoice']['posted']);
        if ($add && $group==='sale' && $invoiceDraft) return 'Сначала проведите счёт покупателю.';
        if ($group==='invoice' && $invoiceDraft && $add) return null;
        if (!$add && $group==='invoice' && isset($run['records']['sale'])) return 'К счёту привязана реализация.';
        if ($contract = self::contractRecord($run)) $run['records']['contract'] = $contract;
        if (!$add && isset($run['records'][$group]) && empty($run['records'][$group]['owned'])
            && !($group==='party' && self::hasBorrowedParty($run))) {
            return 'Используется существующая карточка. Удаление недоступно.';
        }
        return YakovlevTestRun::problem($run,$group,$add);
    }

    public static function hasBorrowedParty(array $run): bool
    {
        return isset($run['reference']['rent'],$run['records']['party'])
            && ($run['records']['party']['owned']??null)===false;
    }

    private static function contractRecord(array $run): ?array
    {
        $contract = $run['contract']??null;
        if (!$contract) return null;
        return $contract + [
            'run'=>$run['id'],
            'date'=>$run['results']['contract']['date']??$run['records']['party']['date']??date('Y-m-d'),
            'status'=>'Создан в демобазе',
            'basis'=>$run['records']['party']['id']??null,
            'owned'=>$contract['description']==='Тест ERP '.$run['id'],
        ];
    }

    private function changeSale(array &$run,bool $post): array
    {
        $draft = $run['records']['sale']??null;
        $row = null;
        if ($draft===null) {
            $id = OnecMapping::guid($run['records']['invoice']['id']??null);
            $linked = $this->client->lookup('sale',"СчетНаОплатуПокупателю_Key eq guid'$id' and DeletionMark eq false",['Ref_Key']);
            if ($linked) throw new \RuntimeException('ONEC_SANDBOX_SALE_ALREADY_LINKED');

            $invoice = $this->client->get('invoice',$id);
            if (!$invoice || ($invoice['DeletionMark']??null)!==false
                || ($invoice['Number']??null)!==($run['records']['invoice']['number']??null)
                || ($invoice['Контрагент_Key']??null)!==($run['records']['party']['id']??null)
                || ($invoice['ДоговорКонтрагента_Key']??null)!==($run['contract']['id']??null)
                || ($invoice['Комментарий']??null)!=='Тест ERP '.$run['id']
                || (isset($run['reference']) && ($invoice['Posted']??null)!==true)
                || bccomp((string)($invoice['СуммаДокумента']??'0'),$run['records']['invoice']['gross'],2)!==0
                || (isset($run['reference'])
                    ? YakovlevRentalExample::lines($invoice['Товары']??[],array_column($run['reference']['lines'],'unit'))
                        !==($run['records']['invoice']['lines']??[])
                    : bccomp((string)($invoice['Товары'][0]['СуммаНДС']??'0'),$run['records']['invoice']['vat'],2)!==0)) {
                throw new \RuntimeException('ONEC_SANDBOX_SALE_INVOICE_CHANGED');
            }
            $sample = $this->client->get('sale',$this->client->saleSample);
            $period = $run['reference']['rent']['period']??null;
            $saleDate = $period ? (new \DateTimeImmutable($period))->format('Y-m-t') : date('Y-m-d');
            $body = YakovlevSandboxSale::build($invoice,$sample??[],$this->client->item,Support::uuid(),$saleDate,isset($run['reference']));
            $this->createConfirmed($run,'sale',$body,YakovlevSandboxSale::MATCH,$row);
            $draft = $this->confirmCreated($run,'sale',$row);
            unset($run['pending']);
            $this->save($run);
        }
        $id = $draft['id'];
        $row ??= $this->client->get('sale',$id);
        if (!$row || !YakovlevSandboxSale::verified($run,$row,$this->client->item)) {
            throw new \RuntimeException('ONEC_SANDBOX_SALE_CHANGED');
        }
        if (!$post && $this->issuedFor($run,$id)) throw new \RuntimeException('ONEC_SANDBOX_FOREIGN_DEPENDENCY');
        if ($row['Posted']!==$post) {
            $run['pending'] = ['operation'=>$post?'post':'unpost','kind'=>'sale','id'=>$id];
            $this->save($run);
            try {
                $this->client->setSalePosted($id,$post);
            } catch (\RuntimeException $error) {
                if (!str_starts_with($error->getMessage(),'ONEC_SANDBOX_NETWORK_')) throw $error;
            }
            $row = $this->client->get('sale',$id);
        }
        if (($row['Posted']??null)!==$post) throw new \RuntimeException('ONEC_SANDBOX_SALE_POSTING_READBACK');
        $result = $this->confirmCreated($run,'sale',$row);
        unset($run['pending']);
        return $result;
    }

    private function create(array &$run,string $group): array
    {
        if ($group==='invoice' && isset($run['reference'],$run['records']['invoice'])) {
            $row = $this->client->get('invoice',$run['records']['invoice']['id']);
            return $this->changeReferenceInvoicePosting($run,$row,true);
        }
        if ($group==='party') {
            $inn = YakovlevTestRun::PARTY['inn'];
            $name = 'ПЛАНЭКС (тест ERP)';
            if (isset($run['reference']['rent'])) {
                if ($this->client->production && $this->client->lookup('party',
                    "ИНН eq '$inn' and DeletionMark eq false and IsFolder eq false",['Ref_Key'])) {
                    throw new \RuntimeException('ONEC_YAKOVLEV_PRODUCTION_PARTY_EXISTS');
                }
                $name = self::rentalPartyName($run);
            } else {
                $matches = $this->client->lookup('party',"ИНН eq '$inn' and DeletionMark eq false and IsFolder eq false",
                    ['Ref_Key','ИНН','КПП','Description','DataVersion']);
                if (count($matches)>1 || ($matches && ($matches[0]['КПП']??null)!==YakovlevTestRun::PARTY['kpp'])) {
                    throw new \RuntimeException('ONEC_SANDBOX_PARTY_AMBIGUOUS');
                }
                if ($matches) {
                    $id = OnecMapping::guid($matches[0]['Ref_Key']);
                    return $run['records']['party'] = $this->receipt($id,$run['id'],'Найдена по ИНН и КПП')
                        + YakovlevTestRun::PARTY + ['owned'=>false];
                }
            }
            $id = Support::uuid();
            $body = OnecMapping::build('counterparty',[
                'entity_type'=>'legal_entity','name'=>$name,
                'full_name'=>'Общество с ограниченной ответственностью «ПЛАНЭКС»',
                'inn'=>$inn,'kpp'=>YakovlevTestRun::PARTY['kpp'],
            ],$id,OnecMapping::profile());
            $this->createConfirmed($run,$group,$body,['ИНН','КПП','Description'],$row);
        } else {
            $currency = $this->one('currency',"Code eq '643' and DeletionMark eq false");
            $org = $this->client->get('organization',OnecMapping::ORGANIZATION);
            if (!$org || ($org['ИНН']??null)!=='390613939405' || ($org['DeletionMark']??null)!==false) {
                throw new \RuntimeException('ONEC_SANDBOX_REFERENCES');
            }
            $party = $this->client->get('party',$run['records']['party']['id']);
            if (!$party || ($party['ИНН']??null)!==YakovlevTestRun::PARTY['inn']
                || ($party['КПП']??null)!==YakovlevTestRun::PARTY['kpp'] || ($party['DeletionMark']??null)!==false) {
                throw new \RuntimeException('ONEC_SANDBOX_PARTY_CHANGED');
            }
            $reference = $run['reference']??null;
            if ($group==='contract') {
                $body = [
                    'Ref_Key'=>Support::uuid(),'Description'=>self::contractName($run),
                    'Owner_Key'=>$party['Ref_Key'],'Организация_Key'=>$org['Ref_Key'],
                    'ВалютаВзаиморасчетов_Key'=>$currency['Ref_Key'],'ВидДоговора'=>'СПокупателем',
                    'IsFolder'=>false,'DeletionMark'=>false,
                ];
                $match = ['Owner_Key','Организация_Key','ВалютаВзаиморасчетов_Key','Description','ВидДоговора'];
                if ($reference) {
                    $partyId = $party['Ref_Key'];
                    $number = $reference['contract_number'];
                    if ($this->client->lookup('contract',"Owner_Key eq guid'$partyId' and Номер eq '$number' and DeletionMark eq false",['Ref_Key'])) {
                        throw new \RuntimeException('ONEC_SANDBOX_REFERENCE_CONTRACT_EXISTS');
                    }
                    $body['Номер'] = $reference['contract_number'];
                    $body['Дата'] = $reference['contract_date'].'T00:00:00';
                    $match[] = 'Номер';
                    $match[] = 'Дата';
                    if (isset($reference['rent'])) {
                        $body['Комментарий'] = YakovlevRentalExample::rentTerms($reference['rent']);
                        $match[] = 'Комментарий';
                    }
                }
                $this->createConfirmed($run,$group,$body,$match,$row);
            } else {
                if ($reference) {
                    $lines = YakovlevRentalExample::invoiceRows($this->client,$reference);
                    $run['reference_item_keys'] = array_map(static fn(array $line): string=>$line['item']['key'],$lines);
                } else {
                    $item = $this->client->get('item',$this->client->item);
                    if (!$item || ($item['Услуга']??null)!==true || ($item['DeletionMark']??null)!==false) {
                        throw new \RuntimeException('ONEC_SANDBOX_REFERENCES');
                    }
                    $lines = [['item'=>$this->reference('item',$item),'description'=>'Учебная услуга','quantity'=>'1',
                        'price'=>YakovlevTestRun::TOTALS['gross'],'vat_code'=>'НДС22']];
                }
                $contract = $this->client->get('contract',$run['contract']['id']);
                if (!$contract || ($contract['Description']??null)!==$run['contract']['description']
                    || ($contract['DeletionMark']??null)!==false
                    || !OnecMapping::customerContract($contract,$org['Ref_Key'],$party['Ref_Key'],$currency['Ref_Key'])) {
                    throw new \RuntimeException('ONEC_SANDBOX_CONTRACT_CHANGED');
                }
                $body = OnecMapping::build('customer_invoice',[
                    'organization'=>$this->reference('organization',$org),'counterparty'=>$this->reference('counterparty',$party),
                    'contract'=>$this->reference('contract',$contract)+['organization_key'=>$org['Ref_Key'],'counterparty_key'=>$party['Ref_Key']],
                    'currency'=>$this->reference('currency',$currency),
                    'date'=>$reference['rent']['period']??date('Y-m-d'),'prices_include_vat'=>$reference===null,
                    'comment'=>'Тест ERP '.$run['id'],'lines'=>$lines,
                ],Support::uuid(),OnecMapping::profile([$currency['Ref_Key']=>['rate'=>'1','multiplicity'=>'1']]));
                $match = ['Организация_Key','Контрагент_Key','ДоговорКонтрагента_Key','Комментарий'];
                if (isset($reference['rent'])) {
                    $header = $this->client->get('invoice_header',$reference['rent']['invoice_header']);
                    if (!$header || ($header['DeletionMark']??null)!==false) {
                        throw new \RuntimeException('ONEC_SANDBOX_RENT_INVOICE_HEADER');
                    }
                    $body['ЗаголовокСчета_Key'] = $header['Ref_Key'];
                    $match[] = 'ЗаголовокСчета_Key';
                }
                $this->createConfirmed($run,$group,$body,$match,$row);
            }
        }
        $record = $this->confirmCreated($run,$group,$row);
        if ($group==='invoice' && isset($run['reference'])) {
            return $this->changeReferenceInvoicePosting($run,$row,true);
        }
        unset($run['pending']);
        return $record;
    }

    private function changeReferenceInvoicePosting(array &$run,?array $row,bool $posted): array
    {
        $record = $run['records']['invoice'];
        if (!$row || empty($record['owned']) || $record['run']!==$run['id']
            || $row['Ref_Key']!==$record['id'] || $row['Number']!==$record['number']) {
            throw new \RuntimeException('ONEC_SANDBOX_INVOICE_CHANGED');
        }
        $verified = $this->confirmCreated($run,'invoice',$row);
        if ($row['Posted']===$posted) {
            unset($run['pending']);
            return $verified;
        }
        $id = $row['Ref_Key'];
        $run['pending'] = ['operation'=>$posted?'post':'unpost','kind'=>'invoice','id'=>$id];
        $this->save($run);
        $this->client->setReferenceInvoicePosted($id,$posted);
        $confirmed = $this->client->get('invoice',$id);
        if (!$confirmed || $confirmed['Posted']!==$posted || $confirmed['Number']!==$record['number']) {
            throw new \RuntimeException('ONEC_SANDBOX_INVOICE_READBACK');
        }
        $verified = $this->confirmCreated($run,'invoice',$confirmed);
        unset($run['pending']);
        return $verified;
    }

    private function confirmCreated(array &$run,string $group,array $row): array
    {
        $receipt = $this->receipt($row['Ref_Key'],$run['id'],'Создан в демобазе');
        if ($group==='party') {
            return $run['records']['party'] = $receipt + YakovlevTestRun::PARTY
                + ['owned'=>true,'name_check'=>$row['Description']];
        }
        if ($group==='contract') {
            if (isset($run['reference'])) {
                $receipt['date'] = substr($row['Дата'],0,10);
                $receipt['number'] = $row['Номер'];
            }
            return $run['contract'] = $receipt + ['description'=>$row['Description'],'basis'=>$row['Owner_Key'],'owned'=>true]
                + (isset($run['reference']['rent']) ? ['terms'=>$row['Комментарий']] : []);
        }
        if ($group==='sale') {
            if (!YakovlevSandboxSale::verified($run,$row,$this->client->item)) {
                throw new \RuntimeException('ONEC_SANDBOX_SALE_READBACK');
            }
            $status = $row['Posted']?'Проведена в демобазе':
                (($run['records']['sale']['posted']??false)?'Проведение снято':'Создана, ожидает проведения');
            $sale = $this->receipt($row['Ref_Key'],$run['id'],$status);
            $sale['date'] = substr($row['Date'],0,10);
            return $run['records']['sale'] = $sale + array_intersect_key($run['records']['invoice'],YakovlevTestRun::TOTALS) + [
                'owned'=>true,'posted'=>$row['Posted'],'number'=>$row['Number'],'basis'=>$row['СчетНаОплатуПокупателю_Key'],
                'basis_number'=>$run['records']['invoice']['number'],
            ];
        }
        if (isset($run['reference'])) {
            $data = $run['reference'];
            $rent = $data['rent']??null;
            $rows = $row['Товары']??[];
            if (trim($row['Number']??'')==='' || count($rows)!==count($data['lines'])
                || ($row['СуммаВключаетНДС']??null)!==false || !is_bool($row['Posted']??null)
                || ($row['DeletionMark']??null)!==false || ($row['Организация_Key']??null)!==OnecMapping::ORGANIZATION
                || ($row['Контрагент_Key']??null)!==($run['records']['party']['id']??null)
                || ($row['ДоговорКонтрагента_Key']??null)!==($run['contract']['id']??null)
                || (isset($run['records']['invoice']) && $row['Number']!==$run['records']['invoice']['number'])
                || ($rent && (substr($row['Date']??'',0,10)!==$rent['period']
                    || ($row['ЗаголовокСчета_Key']??null)!==$rent['invoice_header']))
                || ($row['Комментарий']??null)!=='Тест ERP '.$run['id']) {
                throw new \RuntimeException('ONEC_SANDBOX_INVOICE_READBACK');
            }
            $lines = YakovlevRentalExample::lines($rows,array_column($data['lines'],'unit'));
            foreach ($lines as $i=>$line) {
                $expected = $data['lines'][$i];
                $description = str_replace('{договор}',YakovlevRentalExample::contractCaption($data),$expected['description']);
                $net = bcadd(bcmul($expected['quantity'],$expected['price'],5),'0.005',2);
                $tax = bcadd(bcmul($net,'0.05',4),'0.005',2);
                if ($line['description']!==$description || $line['vat_code']!=='НДС5'
                    || (isset($run['reference_item_keys']) && $line['item']!==$run['reference_item_keys'][$i])
                    || $line['quantity']!==bcadd($expected['quantity'],'0',3) || $line['price']!==bcadd($expected['price'],'0',2)
                    || $line['net']!==$net || $line['tax']!==$tax) {
                    throw new \RuntimeException('ONEC_SANDBOX_INVOICE_READBACK');
                }
            }
            $totals = YakovlevRentalExample::totals($lines);
            if (bccomp($totals['gross'],(string)($row['СуммаДокумента']??'0'),2)!==0) {
                throw new \RuntimeException('ONEC_SANDBOX_INVOICE_READBACK');
            }
            $status = $row['Posted']?'Проведён в демобазе':'Сохранён, ожидает проведения';
            return $run['records']['invoice'] = array_replace($receipt,['status'=>$status,'date'=>substr($row['Date'],0,10)])
                + $totals + ['owned'=>true,'posted'=>$row['Posted'],'number'=>$row['Number'],
                    'basis'=>$row['ДоговорКонтрагента_Key'],'lines'=>$lines];
        }
        if (trim($row['Number']??'')==='' || bccomp((string)($row['СуммаДокумента']??'0'),YakovlevTestRun::TOTALS['gross'],2)!==0
            || ($row['Posted']??null)!==false || bccomp((string)($row['Товары'][0]['СуммаНДС']??'0'),YakovlevTestRun::TOTALS['vat'],2)!==0) {
            throw new \RuntimeException('ONEC_SANDBOX_INVOICE_READBACK');
        }
        return $run['records']['invoice'] = array_replace($receipt,['status'=>'Сохранён в демобазе'])
            + YakovlevTestRun::TOTALS + ['owned'=>true,'number'=>$row['Number'],'basis'=>$row['ДоговорКонтрагента_Key']];
    }

    private function remove(array &$run,string $group): array
    {
        if ($group==='contract') return $this->removeContract($run);
        $record = $run['records'][$group]??null;
        if ($record) {
            if ($group==='party' && self::hasBorrowedParty($run) && ($record['run']??null)===$run['id']) {
                unset($run['records']['party']);
                return array_replace($record,['status'=>'Убрана из прогона. Карточка сохранена в 1С']);
            }
            if (empty($record['owned']) || ($record['run']??null)!==$run['id']) {
                throw new \RuntimeException('ONEC_SANDBOX_NOT_OWNED');
            }
            $remote = $this->client->get($group,$record['id']);
            $field = $group==='party'?'Description':'Комментарий';
            $expected = $group==='party'?$record['name_check']:'Тест ERP '.$run['id'];
            $referenceInvoice = $group==='invoice' && isset($run['reference']);
            if (!$remote || ($remote[$field]??null)!==$expected || (!$referenceInvoice && ($remote['Posted']??false)!==false)) {
                throw new \RuntimeException('ONEC_SANDBOX_UNDO_CHANGED');
            }
            if ($group==='party' && isset($run['reference']['rent'])
                && (!in_array($expected,[self::rentalPartyName($run),'ПЛАНЭКС (тест ERP)'],true)
                    || ($remote['ИНН']??null)!==YakovlevTestRun::PARTY['inn']
                    || ($remote['КПП']??null)!==YakovlevTestRun::PARTY['kpp']
                    || ($remote['DeletionMark']??null)!==false)) {
                throw new \RuntimeException('ONEC_SANDBOX_PARTY_CHANGED');
            }
            $id = OnecMapping::guid($record['id']);
            $linked = $group==='invoice'
                ? $this->client->lookup('sale',"СчетНаОплатуПокупателю_Key eq guid'$id' and DeletionMark eq false",['Ref_Key'])
                : $this->client->lookup('contract',"Owner_Key eq guid'$id' and DeletionMark eq false",['Ref_Key']);
            if ($linked || ($group==='party' && $this->client->lookup(
                'invoice',"Контрагент_Key eq guid'$id' and DeletionMark eq false",['Ref_Key']
            ))) throw new \RuntimeException('ONEC_SANDBOX_FOREIGN_DEPENDENCY');
            if ($group==='party' && isset($run['reference']['rent'])) {
                $this->assertNoClosingDocuments("Контрагент_Key eq guid'$id'");
            }
            if ($referenceInvoice && $remote['Posted']) {
                $this->changeReferenceInvoicePosting($run,$remote,false);
                $remote = $this->client->get('invoice',$id);
                if (!$remote || $remote['Posted']!==false) throw new \RuntimeException('ONEC_SANDBOX_INVOICE_READBACK');
                $this->confirmCreated($run,'invoice',$remote);
            }
            $this->deleteConfirmed($run,$group,$remote);
            unset($run['records'][$group],$run['pending']);
            $this->save($run);
        }
        return array_replace($record??$this->receipt('—',$run['id'],''),['status'=>'Удалён из демобазы']);
    }

    private static function rentalPartyName(array $run): string
    {
        return 'ПЛАНЭКС (тест ERP '.$run['id'].')';
    }

    private function assertNoClosingDocuments(string $filter): void
    {
        foreach (['sale','upd'] as $group) {
            if ($this->client->lookup($group,$filter.' and DeletionMark eq false',['Ref_Key'])) {
                throw new \RuntimeException('ONEC_SANDBOX_FOREIGN_DEPENDENCY');
            }
        }
    }

    private static function contractName(array $run): string
    {
        return isset($run['reference']) ? YakovlevRentalExample::contractName($run['reference']) : 'Тест ERP '.$run['id'];
    }

    private function removeContract(array &$run): array
    {
        $record = self::contractRecord($run);
        if (!$record || !$record['owned'] || isset($run['records']['invoice'])) {
            throw new \RuntimeException('ONEC_SANDBOX_CONTRACT_CHANGED');
        }
        $id = OnecMapping::guid($record['id']);
        $contract = $this->client->get('contract',$id);
        if (!$contract || ($contract['Description']??null)!==self::contractName($run)
            || ($contract['Owner_Key']??null)!==($run['records']['party']['id']??null)
            || ($contract['Организация_Key']??null)!==OnecMapping::ORGANIZATION
            || ($contract['DeletionMark']??null)!==false) {
            throw new \RuntimeException('ONEC_SANDBOX_CONTRACT_CHANGED');
        }
        if ($this->client->lookup('invoice',"ДоговорКонтрагента_Key eq guid'$id' and DeletionMark eq false",['Ref_Key'])) {
            throw new \RuntimeException('ONEC_SANDBOX_FOREIGN_DEPENDENCY');
        }
        if (isset($run['reference']['rent'])) $this->assertNoClosingDocuments("ДоговорКонтрагента_Key eq guid'$id'");
        $this->deleteConfirmed($run,'contract',$contract);
        unset($run['contract'],$run['pending']);
        return array_replace($record,['status'=>'Удалён из демобазы']);
    }

    private function one(string $group,string $filter): array
    {
        $rows = $this->client->lookup($group,$filter,['Ref_Key','DataVersion']);
        if (count($rows)!==1) throw new \RuntimeException('ONEC_SANDBOX_REFERENCE_NOT_UNIQUE');
        return $rows[0];
    }

    private function createConfirmed(array &$run,string $group,array $body,array $match,?array &$row): void
    {
        $id = $body['Ref_Key'];
        if ($this->client->get($group,$id)!==null) throw new \RuntimeException('ONEC_SANDBOX_ID_EXISTS');
        $run['pending'] = ['operation'=>'create','kind'=>$group,'id'=>$id,
            'expect'=>array_intersect_key($body,array_flip($match))];
        $this->save($run);
        try {
            $this->client->create($group,$body);
        } catch (\RuntimeException $error) {
            // A timed-out POST can still commit. A single read is safe, another POST is not.
            if (!str_starts_with($error->getMessage(),'ONEC_SANDBOX_NETWORK_')) throw $error;
        }
        $row = $this->client->get($group,$id);
        if (!$row || ($row['DeletionMark']??null)!==false
            || array_diff_assoc(array_intersect_key($body,array_flip($match)),array_intersect_key($row,array_flip($match)))) {
            throw new \RuntimeException('ONEC_SANDBOX_READBACK');
        }
    }

    private function deleteConfirmed(array &$run,string $group,array $row): void
    {
        $run['pending'] = ['operation'=>'delete','kind'=>$group,'id'=>$row['Ref_Key']];
        $this->save($run);
        $this->client->delete($group,$row['Ref_Key'],$row['DataVersion']??'');
    }

    private function reference(string $name,array $row): array
    {
        return ['type'=>OnecMapping::REFS[$name],'key'=>$row['Ref_Key'],'version'=>$row['DataVersion']];
    }

    private function receipt(string $id,string $run,string $status): array
    {
        return ['id'=>$id,'run'=>$run,'status'=>$status,'date'=>date('Y-m-d')];
    }

    private function newRun(): array
    {
        $run = YakovlevTestRun::start();
        if ($this->client->reference!==null) $run['reference'] = $this->client->reference;
        return $run;
    }

    private function load(): array
    {
        $data = file_get_contents($this->file);
        if ($data===false) throw new \RuntimeException('ONEC_SANDBOX_STATE');
        $run = json_decode($data,true,12,JSON_THROW_ON_ERROR);
        // Earlier versions displayed the contract outcome in the invoice row.
        $contractId = $run['contract']['id']??null;
        if (($run['pending']['kind']??null)==='contract') $contractId = $run['pending']['id'];
        if ($contractId!==null && !isset($run['records']['invoice']) && ($run['results']['invoice']['id']??null)===$contractId) {
            $run['results']['contract'] ??= $run['results']['invoice'];
            unset($run['results']['invoice']);
        }
        return $run;
    }

    private function save(array $run): void
    {
        $temp = $this->file.'.tmp';
        $bytes = Support::json($run);
        $old = umask(0077);
        try {
            if (file_put_contents($temp,$bytes)!==strlen($bytes) || !rename($temp,$this->file)) {
                throw new \RuntimeException('ONEC_SANDBOX_STATE');
            }
        } finally {
            umask($old);
        }
    }
}
