<?php
declare(strict_types=1);

namespace Modules\Integrations;

use DateTimeImmutable;
use NativeOnec\Reader;
use PDO;
use RuntimeException;

/** Snapshot of the invoice payment register and source contract directory. */
final class YakovlevReportEvidence
{
    private const OPERATION = 'yakovlev-report-evidence';
    private const PAGE = 500;

    public static function refresh(PDO $db, PrivateStore $store, Reader $reader, string $cycle, string $today): array
    {
        $scope = ['kind'=>self::OPERATION,'organization'=>YakovlevImport::ORGANIZATION,
            'from'=>YakovlevImport::FIRST_DAY,'to'=>$today];
        $id = Support::uuid();
        $key = $cycle.':report-evidence';
        $fingerprint = hash('sha256',Support::json($scope));
        $query = $db->prepare("INSERT INTO integration_runs(id,provider,operation,request_key,actor_id,revision,fingerprint,status,coverage_json)
            VALUES(?,?,?,?,0,1,?,'pending',?)");
        $query->execute([$id,YakovlevImport::PROVIDER,self::OPERATION,$key,$fingerprint,Support::json(['scope'=>$scope])]);
        $locked = false;
        try {
            $locked = (int)$db->query("SELECT GET_LOCK('ipphp:onec-yakovlev-import',0)")->fetchColumn() === 1;
            if (!$locked) throw new RuntimeException('IMPORT_BUSY');
            $snapshot = self::collect($reader->yakovlevReportPage(...),$today);
            $coverage = self::record($store,$snapshot) + ['scope'=>$scope];
            $db->prepare("UPDATE integration_runs SET status='success',result_code='IMPORTED',coverage_json=?,finished_at=NOW(6)
                WHERE id=? AND status='pending'")->execute([Support::json($coverage),$id]);
            return ['status'=>'success','payment_records'=>$coverage['payment_records'],'contracts'=>$coverage['contracts'],
                'closing_documents'=>$coverage['closing_documents']];
        } catch (\Throwable $error) {
            $db->prepare("UPDATE integration_runs SET status='failed',result_code='REPORT_EVIDENCE_LOAD_FAILED',finished_at=NOW(6)
                WHERE id=? AND status='pending'")->execute([$id]);
            throw $error;
        } finally {
            if ($locked) $db->query("SELECT RELEASE_LOCK('ipphp:onec-yakovlev-import')");
        }
    }

    public static function collect(callable $read, string $today): array
    {
        if (Support::day($today)!==$today) throw new RuntimeException('INVALID_REPORT_DAY');
        $until = (new DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d');
        $org = YakovlevImport::ORGANIZATION;
        $filter = "Организация_Key eq guid'$org'";
        $payments = self::pages($read,'invoice_payments',[
            '$filter'=>$filter." and Period lt datetime'".$until."T00:00:00'",
            '$select'=>'Recorder,Period,LineNumber,Active,СчетНаОплату,СчетНаОплату_Type,Сумма,СуммаНДС,Валюта_Key,Организация_Key,Recorder_Type',
            '$orderby'=>'Period asc,Recorder_Type asc,Recorder asc,LineNumber asc',
        ],static fn(array $row): string=>Support::identity($row['Recorder_Type']).':'.Support::identity($row['Recorder']).':'.Support::identity($row['LineNumber']));
        $contracts = self::pages($read,'contracts',[
            '$filter'=>$filter.' and DeletionMark eq false and IsFolder eq false',
            '$select'=>'Ref_Key,Номер,Организация_Key,УстановленСрокОплаты,СрокОплаты,ДатаОплаты,СрокДействия',
            '$orderby'=>'Ref_Key',
        ],static fn(array $row): string=>OnecMapping::guid($row['Ref_Key']));
        foreach (array_merge($payments,$contracts) as $row) {
            if (($row['Организация_Key'] ?? null)!==$org) throw new RuntimeException('REPORT_ORGANIZATION_MISMATCH');
        }
        foreach ($payments as $row) {
            if (!is_bool($row['Active'] ?? null) || Support::day($row['Period'] ?? null)>$today
                || !is_string($row['СчетНаОплату_Type'] ?? null)) {
                throw new RuntimeException('REPORT_SOURCE_INCOMPLETE');
            }
            if ($row['СчетНаОплату_Type']==='StandardODATA.Document_СчетНаОплатуПокупателю') {
                OnecMapping::guid($row['СчетНаОплату'] ?? '');
                OnecMapping::guid($row['Валюта_Key'] ?? '');
            }
        }
        $closing=null;
        try {
            $closing=self::collectClosing($read,$today,$until,$filter);
        } catch (RuntimeException|\InvalidArgumentException $error) {
            // Payment evidence remains complete even if the closing documents cannot be fetched.
        }
        return ['organization'=>$org,'as_of'=>$today,'payments'=>$payments,'contracts'=>$contracts,'closing'=>$closing];
    }

    private static function collectClosing(callable $read,string $today,string $until,string $filter): array
    {
        $from=YakovlevImport::DEFAULT_FROM;
        $filter.=" and Date ge datetime'".$from."T00:00:00' and Date lt datetime'".$until."T00:00:00'";
        $fields='Ref_Key,Number,Date,Posted,DeletionMark,Организация_Key,СуммаДокумента,Контрагент_Key,ДоговорКонтрагента_Key,ВалютаДокумента_Key';
        $identify=static fn(array $row): string=>OnecMapping::guid($row['Ref_Key']);
        $sales=self::pages($read,'sales',['$filter'=>$filter,'$orderby'=>'Date asc,Ref_Key asc',
            '$select'=>$fields.',СчетНаОплатуПокупателю_Key'],$identify);
        $issued=self::pages($read,'issued_invoices',['$filter'=>$filter,'$orderby'=>'Date asc,Ref_Key asc',
            '$select'=>$fields.',ДокументОснование,ДокументОснование_Type,ВидСчетаФактуры,Выставлен,СуммаНДСДокумента,ДокументыОснования'],$identify);
        foreach (array_merge($sales,$issued) as $row) {
            $date=Support::day($row['Date']??null);
            if (($row['Организация_Key']??null)!==YakovlevImport::ORGANIZATION || $date<$from || $date>$today
                || !is_bool($row['Posted']??null) || !is_bool($row['DeletionMark']??null)) {
                throw new RuntimeException('REPORT_CLOSING_SOURCE_INCOMPLETE');
            }
        }
        foreach ($issued as $row) {
            if (!is_bool($row['Выставлен']??null) || !is_array($row['ДокументыОснования']??null)) {
                throw new RuntimeException('REPORT_CLOSING_SOURCE_INCOMPLETE');
            }
        }
        return ['first_date'=>$from,'last_date'=>$today,'sales'=>$sales,'issued_invoices'=>$issued];
    }

    private static function pages(callable $read,string $kind,array $query,callable $identity): array
    {
        $rows=[]; $count=null;
        for ($offset=0;$offset<=20000;$offset+=self::PAGE) {
            $body=Support::decode($read($kind,$query+[
                '$top'=>(string)self::PAGE,'$skip'=>(string)$offset,'$inlinecount'=>'allpages','$format'=>'json',
            ]));
            $total=$body['odata.count'] ?? null;
            $page=$body['value'] ?? null;
            if (!is_scalar($total) || !preg_match('/^\d{1,5}$/D',(string)$total) || (int)$total>20000
                || !is_array($page) || !array_is_list($page)) throw new RuntimeException('REPORT_SOURCE_INCOMPLETE');
            $count??=(int)$total;
            if ($count!==(int)$total || count($page)!==min(self::PAGE,$count-$offset))
                throw new RuntimeException('REPORT_SOURCE_INCOMPLETE');
            foreach ($page as $row) {
                if (!is_array($row)) throw new RuntimeException('REPORT_SOURCE_INCOMPLETE');
                $key=$identity($row);
                if (isset($rows[$key])) throw new RuntimeException('REPORT_SOURCE_DUPLICATE');
                $rows[$key]=$row;
            }
            if (count($rows)===$count) return array_values($rows);
        }
        throw new RuntimeException('REPORT_SOURCE_INCOMPLETE');
    }

    public static function record(PrivateStore $store,array $snapshot): array
    {
        $path=$store->put('report-evidence',Support::json($snapshot));
        $closing=$snapshot['closing']??null;
        return ['original_path'=>$path,'last_date'=>$snapshot['as_of'],
            'payment_records'=>count($snapshot['payments']),'contracts'=>count($snapshot['contracts']),
            'closing_documents'=>$closing!==null?['first_date'=>$closing['first_date'],'last_date'=>$closing['last_date'],
                'sales'=>count($closing['sales']),'issued_invoices'=>count($closing['issued_invoices'])]:null];
    }

    public static function latest(PDO $db,PrivateStore $store): ?array
    {
        $query=$db->prepare("SELECT coverage_json,finished_at FROM integration_runs WHERE provider=? AND operation=? AND status='success'
            ORDER BY finished_at DESC,id DESC LIMIT 1");
        $query->execute([YakovlevImport::PROVIDER,self::OPERATION]);
        $row=$query->fetch();
        if (!$row) return null;
        $coverage=Support::decode($row['coverage_json']);
        $snapshot=Support::decodeValidatedSnapshot($store->read($coverage['original_path']));
        if (($snapshot['organization'] ?? null)!==YakovlevImport::ORGANIZATION
            || ($snapshot['as_of'] ?? null)!==($coverage['last_date'] ?? null)
            || count($snapshot['payments'] ?? [])!==(int)($coverage['payment_records']??-1)
            || count($snapshot['contracts'] ?? [])!==(int)($coverage['contracts']??-1)) {
            throw new RuntimeException('REPORT_SOURCE_INCOMPLETE');
        }
        $closing=$snapshot['closing']??null;
        if ($closing!==null) {
            $proof=$coverage['closing_documents']??[];
            if (($closing['first_date']??null)!==($proof['first_date']??null)
                || ($closing['last_date']??null)!==$snapshot['as_of'] || $closing['last_date']!==($proof['last_date']??null)
                || count($closing['sales']??[])!==(int)($proof['sales']??-1)
                || count($closing['issued_invoices']??[])!==(int)($proof['issued_invoices']??-1)) {
                throw new RuntimeException('REPORT_CLOSING_SOURCE_INCOMPLETE');
            }
        }
        return $snapshot+['finished_at'=>$row['finished_at']];
    }
}
