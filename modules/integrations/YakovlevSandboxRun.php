<?php
declare(strict_types=1);

namespace Modules\Integrations;

final class YakovlevSandboxRun
{
    public const GROUPS = ['party','invoice','sale','upd'];
    public const UNCONFIRMED = '1С пока не подтвердила результат.';
    private string $file;

    public function __construct(private YakovlevSandbox $client,int $actor)
    {
        $this->file = APP_ROOT.'/private/integrations/yakovlev-sandbox-'.$actor.'.json';
    }

    public function read(): array
    {
        $handle = fopen($this->file.'.lock','c');
        if (!$handle || !flock($handle,LOCK_EX)) throw new \RuntimeException('ONEC_SANDBOX_LOCK');
        try {
            if (!is_file($this->file)) $this->save(YakovlevTestRun::start());
            return $this->load();
        } finally {
            fclose($handle);
        }
    }

    public function apply(string $group,bool $add,string $id,int $revision): array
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
            if ($reason=self::problem($run,$group,$add)) throw new \RuntimeException($reason,409);
            $run['revision']++;
            try {
                $this->client->checkAccess();
                $result = match ($group) {
                    'sale' => $this->changeSale($run,$add),
                    'upd' => $add ? $this->issueUpd($run) : $this->deleteUpd($run),
                    default => $add ? $this->create($run,$group) : $this->remove($run,$group),
                };
                $run['results'][$group] = $result;
            } catch (\Throwable $error) {
                $code = preg_match('/\AONEC_[A-Z0-9_]+\z/D',$error->getMessage()) ? $error->getMessage() : 'ONEC_SANDBOX_STEP_FAILED';
                $attempt = $run['pending']??null;
                $run['results'][$group] = $this->receipt($attempt['id']??'—',$run['id'],isset($run['pending'])
                    ? self::UNCONFIRMED.' · '.$code : 'Ошибка проверки · '.$code);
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
                $run['id'] = Support::uuid();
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
                $failure = $this->receipt(
                    $run['pending']['id']??$run['records'][$group]['id']??'—', $run['id'],
                    ($pending?self::UNCONFIRMED:'Ошибка очистки').' · '.$code
                );
                $run['results'][$group] = array_replace($run['records'][$group]??[],$failure);
                $this->save($run);
                $prefix = 'Очистка приостановлена на шаге «'.YakovlevTestRun::GROUPS[$group][0].'». ';
                if ($pending) {
                    if (!$this->confirmUnknown($run)) return $prefix.self::UNCONFIRMED;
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
        if (isset($run['records']['invoice']) || isset($run['contract'])) $order[] = 'invoice';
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
        if ($this->client->linkedIssued($record['id'])) {
            throw new \RuntimeException('ONEC_SANDBOX_FOREIGN_DEPENDENCY');
        }
        $this->deleteConfirmed($run,'sale',$row);
        unset($run['records']['sale'],$run['pending']);
        return array_replace($record,['status'=>'Удалена из демобазы','posted'=>false]);
    }

    private function issueUpd(array &$run): array
    {
        $sale = $this->verifiedSale($run);
        if (!$sale['Posted']) throw new \RuntimeException('ONEC_SANDBOX_UPD_REQUIRES_POSTED_SALE');
        $links = $this->client->linkedIssued($sale['Ref_Key']);
        $ownedIntent = ($run['upd_intent']??null)===$sale['Ref_Key'];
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
        $links = $this->client->linkedIssued($sale['Ref_Key']);
        if (!$links) {
            $run['pending'] = ['operation'=>'upd-issue','kind'=>'upd','id'=>$sale['Ref_Key']];
            $this->save($run);
            $this->client->setSalePosted($sale['Ref_Key'],true);
            $links = $this->client->linkedIssued($sale['Ref_Key']);
        }
        $result = $this->confirmIssued($run,$links);
        unset($run['pending']);
        return $result;
    }

    private function deleteUpd(array &$run): array
    {
        $sale = $this->verifiedSale($run);
        $links = $this->client->linkedIssued($sale['Ref_Key']);
        $record = $run['records']['upd']??null;
        if (!$record && ($run['upd_intent']??null)===$sale['Ref_Key']) {
            if (!$links) {
                $this->changeUpdFlag($run,$sale,false);
                unset($run['upd_intent']);
                return $this->receipt($sale['Ref_Key'],$run['id'],'Режим УПД снят');
            }
            $record = $this->confirmIssued($run,$links);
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
        unset($run['records']['upd'],$run['pending'],$run['upd_intent']);
        return array_replace($record,['status'=>'Удалён из демобазы']);
    }

    private function changeUpdFlag(array &$run,array $sale,bool $enabled): void
    {
        if (!is_bool($sale['ЭтоУниверсальныйДокумент']??null)) throw new \RuntimeException('ONEC_SANDBOX_UPD_FLAG_MISSING');
        if ($sale['ЭтоУниверсальныйДокумент']===$enabled) return;
        $run['pending'] = ['operation'=>'upd-flag','kind'=>'upd','id'=>$sale['Ref_Key'],'enabled'=>$enabled];
        $this->save($run);
        $this->client->setUniversal($sale['Ref_Key'],$sale['DataVersion']??'',$enabled);
        if (($this->verifiedSale($run)['ЭтоУниверсальныйДокумент']??null)!==$enabled) {
            throw new \RuntimeException('ONEC_SANDBOX_UPD_FLAG_READBACK');
        }
        if (!$enabled) {
            unset($run['pending']);
            $this->save($run);
        }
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

    private function confirmIssued(array &$run,array $links): array
    {
        $sale = $this->verifiedSale($run);
        if (!$sale['Posted'] || ($sale['ЭтоУниверсальныйДокумент']??null)!==true
            || count($links)!==1 || !YakovlevSandboxUpd::verified($run,$links[0])
            || $links[0]['Posted']!==true) throw new \RuntimeException('ONEC_SANDBOX_UPD_READBACK');
        $issued = $links[0];
        $receipt = $this->receipt($issued['Ref_Key'],$run['id'],'Оформлен в демобазе');
        $receipt['date'] = substr($issued['Date'],0,10);
        return $run['records']['upd'] = $receipt + YakovlevTestRun::TOTALS + [
            'owned'=>true,'number'=>$issued['Number'],'basis'=>$sale['Ref_Key'],'basis_number'=>$sale['Number'],
        ];
    }

    private function reconcileUpd(array &$run,array $pending): array
    {
        $sale = $this->verifiedSale($run);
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
        $links = $this->client->linkedIssued($sale['Ref_Key']);
        if (!$links && $pending['operation']==='upd-flag') {
            return $this->receipt($pending['id'],$run['id'],'Режим УПД включён. Можно завершить оформление.');
        }
        return $this->confirmIssued($run,$links);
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
        $display = $group==='contract'?'invoice':$group;
        $status = self::UNCONFIRMED;
        try {
            if ($checkAccess) $this->client->checkAccess();
            $operation = $pending['operation'];
            $isUpd = str_starts_with($operation,'upd-');
            $row = $isUpd ? null : $this->client->get($group,$pending['id']);
            if ($isUpd) {
                $result = $this->reconcileUpd($run,$pending);
                unset($run['pending']);
            } elseif ($operation==='create' && $row && ($row['DeletionMark']??null)===false
                && $this->matchesPending($pending,$row)) {
                $result = $this->confirmCreated($run,$group,$row);
                unset($run['pending']);
            } elseif (($operation==='post' || $operation==='unpost') && $row
                && ($row['Posted']??null)===($operation==='post')) {
                $result = $this->confirmCreated($run,$group,$row);
                unset($run['pending']);
            } elseif ($operation==='delete' && $row===null) {
                $prior = $run['records'][$group]??$run['results'][$display]??null;
                if ($group==='contract') unset($run['contract']);
                else unset($run['records'][$group]);
                if ($group==='upd') unset($run['upd_intent']);
                $status = 'Удаление подтверждено в 1С';
                if ($prior) $result = array_replace($prior,['status'=>$status]);
                unset($run['pending']);
            }
        } catch (\Throwable $error) {
            $status = YakovlevSandbox::accessFailure($error->getMessage())
                ?? ($error->getMessage()===YakovlevSandbox::NETWORK_TIMEOUT ? YakovlevSandbox::TIMEOUT_MESSAGE : self::UNCONFIRMED);
        }
        if (!isset($result)) {
            $receipt = $this->receipt($pending['id'],$run['id'],$status);
            $result = array_replace($run['records'][$group]??[],$receipt);
        }
        $run['results'][$display] = $result;
        return $display;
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
        if (isset($run['pending'])) return self::UNCONFIRMED;
        if (!$add && $group==='party' && isset($run['contract'])) return 'Сначала удалите счёт и его учебный договор.';
        if (!$add && $group==='invoice' && isset($run['records']['sale'])) return 'К счёту привязана реализация.';
        if (!$add && $group==='invoice' && isset($run['contract']) && !isset($run['records']['invoice'])) return null;
        if (!$add && isset($run['records'][$group]) && empty($run['records'][$group]['owned'])) {
            return 'Используется существующая карточка. Удаление недоступно.';
        }
        return YakovlevTestRun::problem($run,$group,$add);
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
                || bccomp((string)($invoice['СуммаДокумента']??'0'),$run['records']['invoice']['gross'],2)!==0
                || bccomp((string)($invoice['Товары'][0]['СуммаНДС']??'0'),$run['records']['invoice']['vat'],2)!==0) {
                throw new \RuntimeException('ONEC_SANDBOX_SALE_INVOICE_CHANGED');
            }
            $sample = $this->client->get('sale',$this->client->saleSample);
            $body = YakovlevSandboxSale::build($invoice,$sample??[],$this->client->item,Support::uuid(),date('Y-m-d'));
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
        if (!$post && $this->client->linkedIssued($id)) throw new \RuntimeException('ONEC_SANDBOX_FOREIGN_DEPENDENCY');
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
        if ($group==='party') {
            $inn = YakovlevTestRun::PARTY['inn'];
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
            $id = Support::uuid();
            $body = OnecMapping::build('counterparty',[
                'entity_type'=>'legal_entity','name'=>'ПЛАНЭКС (тест ERP)',
                'full_name'=>'Общество с ограниченной ответственностью «ПЛАНЭКС»',
                'inn'=>$inn,'kpp'=>YakovlevTestRun::PARTY['kpp'],
            ],$id,OnecMapping::profile());
            $this->createConfirmed($run,$group,$body,['ИНН','КПП','Description'],$row);
            $this->confirmCreated($run,$group,$row);
        } else {
            $currency = $this->one('currency',"Code eq '643' and DeletionMark eq false");
            $org = $this->client->get('organization',OnecMapping::ORGANIZATION);
            $item = $this->client->get('item',$this->client->item);
            if (!$org || ($org['ИНН']??null)!=='390613939405' || ($org['DeletionMark']??null)!==false
                || !$item || ($item['Услуга']??null)!==true || ($item['DeletionMark']??null)!==false) {
                throw new \RuntimeException('ONEC_SANDBOX_REFERENCES');
            }
            $party = $this->client->get('party',$run['records']['party']['id']);
            if (!$party || ($party['ИНН']??null)!==YakovlevTestRun::PARTY['inn']
                || ($party['КПП']??null)!==YakovlevTestRun::PARTY['kpp'] || ($party['DeletionMark']??null)!==false) {
                throw new \RuntimeException('ONEC_SANDBOX_PARTY_CHANGED');
            }
            if (!isset($run['contract'])) {
                $body = [
                    'Ref_Key'=>Support::uuid(),'Description'=>'Тест ERP '.$run['id'],
                    'Owner_Key'=>$party['Ref_Key'],'Организация_Key'=>$org['Ref_Key'],
                    'ВалютаВзаиморасчетов_Key'=>$currency['Ref_Key'],'ВидДоговора'=>'СПокупателем',
                    'IsFolder'=>false,'DeletionMark'=>false,
                ];
                $this->createConfirmed($run,'contract',$body,['Owner_Key','Организация_Key','ВалютаВзаиморасчетов_Key','Description'],$contract);
                $this->confirmCreated($run,'contract',$contract);
                $this->save($run);
            } else {
                $contract = $this->client->get('contract',$run['contract']['id']);
            }
            if (!$contract || ($contract['Description']??null)!==$run['contract']['description']
                || !OnecMapping::customerContract($contract,$org['Ref_Key'],$party['Ref_Key'],$currency['Ref_Key'])) {
                throw new \RuntimeException('ONEC_SANDBOX_CONTRACT_CHANGED');
            }
            $body = OnecMapping::build('customer_invoice',[
                'organization'=>$this->reference('organization',$org),'counterparty'=>$this->reference('counterparty',$party),
                'contract'=>$this->reference('contract',$contract)+['organization_key'=>$org['Ref_Key'],'counterparty_key'=>$party['Ref_Key']],
                'currency'=>$this->reference('currency',$currency),'date'=>date('Y-m-d'),'prices_include_vat'=>true,
                'comment'=>'Тест ERP '.$run['id'],
                'lines'=>[['item'=>$this->reference('item',$item),'description'=>'Учебная услуга','quantity'=>'1',
                    'price'=>YakovlevTestRun::TOTALS['gross'],'vat_code'=>'НДС22']],
            ],Support::uuid(),OnecMapping::profile([$currency['Ref_Key']=>['rate'=>'1','multiplicity'=>'1']]));
            $this->createConfirmed($run,$group,$body,['Организация_Key','Контрагент_Key','ДоговорКонтрагента_Key','Комментарий'],$row);
            $this->confirmCreated($run,$group,$row);
        }
        unset($run['pending']);
        return $run['records'][$group];
    }

    private function confirmCreated(array &$run,string $group,array $row): array
    {
        $receipt = $this->receipt($row['Ref_Key'],$run['id'],'Создан в демобазе');
        if ($group==='party') {
            return $run['records']['party'] = $receipt + YakovlevTestRun::PARTY
                + ['owned'=>true,'name_check'=>$row['Description']];
        }
        if ($group==='contract') {
            $run['contract'] = ['id'=>$row['Ref_Key'],'description'=>$row['Description']];
            return array_replace($receipt,['status'=>'Учебный договор подтверждён. Можно создать счёт.']);
        }
        if ($group==='sale') {
            if (!YakovlevSandboxSale::verified($run,$row,$this->client->item)) {
                throw new \RuntimeException('ONEC_SANDBOX_SALE_READBACK');
            }
            $status = $row['Posted']?'Проведена в демобазе':
                (($run['records']['sale']['posted']??false)?'Проведение снято':'Создана, ожидает проведения');
            $sale = $this->receipt($row['Ref_Key'],$run['id'],$status);
            $sale['date'] = substr($row['Date'],0,10);
            return $run['records']['sale'] = $sale + YakovlevTestRun::TOTALS + [
                'owned'=>true,'posted'=>$row['Posted'],'number'=>$row['Number'],'basis'=>$row['СчетНаОплатуПокупателю_Key'],
                'basis_number'=>$run['records']['invoice']['number'],
            ];
        }
        if (trim($row['Number']??'')==='' || bccomp((string)($row['СуммаДокумента']??'0'),YakovlevTestRun::TOTALS['gross'],2)!==0
            || ($row['Posted']??null)!==false || bccomp((string)($row['Товары'][0]['СуммаНДС']??'0'),YakovlevTestRun::TOTALS['vat'],2)!==0) {
            throw new \RuntimeException('ONEC_SANDBOX_INVOICE_READBACK');
        }
        return $run['records']['invoice'] = array_replace($receipt,['status'=>'Сохранён в демобазе'])
            + YakovlevTestRun::TOTALS + ['owned'=>true,'number'=>$row['Number'],'basis'=>$row['Контрагент_Key']];
    }

    private function remove(array &$run,string $group): array
    {
        $record = $run['records'][$group]??null;
        if ($record) {
            $remote = $this->client->get($group,$record['id']);
            $field = $group==='party'?'Description':'Комментарий';
            $expected = $group==='party'?$record['name_check']:'Тест ERP '.$run['id'];
            if (!$remote || ($remote[$field]??null)!==$expected || ($remote['Posted']??false)!==false) {
                throw new \RuntimeException('ONEC_SANDBOX_UNDO_CHANGED');
            }
            $id = OnecMapping::guid($record['id']);
            $linked = $group==='invoice'
                ? $this->client->lookup('sale',"СчетНаОплатуПокупателю_Key eq guid'$id' and DeletionMark eq false",['Ref_Key'])
                : $this->client->lookup('contract',"Owner_Key eq guid'$id' and DeletionMark eq false",['Ref_Key']);
            if ($linked || ($group==='party' && $this->client->lookup(
                'invoice',"Контрагент_Key eq guid'$id' and DeletionMark eq false",['Ref_Key']
            ))) throw new \RuntimeException('ONEC_SANDBOX_FOREIGN_DEPENDENCY');
            $this->deleteConfirmed($run,$group,$remote);
            unset($run['records'][$group],$run['pending']);
            $this->save($run);
        }
        if ($group==='invoice' && isset($run['contract'])) {
            $contract = $this->client->get('contract',$run['contract']['id']);
            if (!$contract || ($contract['Description']??null)!==$run['contract']['description']) {
                throw new \RuntimeException('ONEC_SANDBOX_CONTRACT_CHANGED');
            }
            $id = OnecMapping::guid($contract['Ref_Key']);
            if ($this->client->lookup('invoice',"ДоговорКонтрагента_Key eq guid'$id' and DeletionMark eq false",['Ref_Key'])) {
                throw new \RuntimeException('ONEC_SANDBOX_FOREIGN_DEPENDENCY');
            }
            $this->deleteConfirmed($run,'contract',$contract);
            unset($run['contract'],$run['pending']);
        }
        return array_replace($record??$this->receipt('—',$run['id'],''),['status'=>'Удалён из демобазы']);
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
        if ($group==='contract') unset($run['pending']);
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

    private function load(): array
    {
        $data = file_get_contents($this->file);
        if ($data===false) throw new \RuntimeException('ONEC_SANDBOX_STATE');
        return json_decode($data,true,12,JSON_THROW_ON_ERROR);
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
