<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\Audit;
use Modules\Integrations\{OnecMapping,Support,YakovlevSandbox};
use PDO;
use RuntimeException;

/** One-time admission for the two active January leases whose 1C cards were absent. */
final class JanuaryRentContractLink
{
    private const NS='rental_january_contract_link';

    public static function ensure(PDO $db,int $id,string $key,YakovlevSandbox $client): array
    {
        ArchivedRentCorrection::requireOperator();
        if ($client->production!==(getenv('APP_STAND')==='ui')) throw new RuntimeException('ONEC_JANUARY_CONTRACT_LINK_STAND');
        $key=OnecMapping::guid($key);
        $lock='january-contract-link:'.$id;
        $q=$db->prepare('SELECT GET_LOCK(?,0)');
        $q->execute([$lock]);
        if ((int)$q->fetchColumn()!==1) throw new RuntimeException('Связь договора уже проверяется.',409);
        try {
            $contract=Service::get($db,'contracts',$id);
            $party=self::party($db,$contract);
            $sample=JanuaryRentBilling::firstPeriodSample($db,$contract);
            if (!$sample || $sample['party_ref']!==$party['reference']) throw new RuntimeException('Нет исходного счёта аренды.',409);
            $original=$client->get('invoice',$sample['reference']);
            $buyer=$client->get('party',$party['reference']);
            $currency=$client->get('currency',OnecMapping::guid($sample['currency_ref']));
            $organization=$client->get('organization',OnecMapping::ORGANIZATION);
            $lines=PhysicalRentScope::lines($original??[]);
            $item=$lines[0]['Номенклатура']??$lines[0]['Номенклатура_Key']??null;
            if (($original['Posted']??null)!==true || ($original['DeletionMark']??null)!==false || !$lines
                || ($original['Контрагент_Key']??null)!==$party['reference'] || ($original['Организация_Key']??null)!==OnecMapping::ORGANIZATION
                || ($original['ДоговорКонтрагента_Key']??null)!==$sample['contract_ref']
                || $item!==$client->item || array_filter($lines,static fn(array $line): bool=>
                    ($line['Номенклатура']??$line['Номенклатура_Key']??null)!==$item || ($line['СтавкаНДС']??null)!=='НДС5')
                || ($buyer['ИНН']??null)!==$party['inn'] || ($buyer['КПП']??null)!==$party['kpp'] || ($buyer['DeletionMark']??null)!==false
                || ($currency['Code']??null)!=='643' || ($currency['DeletionMark']??null)!==false
                || ($organization['ИНН']??null)!=='390613939405' || ($organization['DeletionMark']??null)!==false)
                throw new RuntimeException('1С не подтвердила реквизиты клиента или образца аренды.',409);
            $body=['Ref_Key'=>$key,'Description'=>'Договор аренды нежилых помещений №'.$contract['number'].' от '.Documents::dateText($contract['document_date']),
                'Owner_Key'=>$party['reference'],'Организация_Key'=>OnecMapping::ORGANIZATION,'ВалютаВзаиморасчетов_Key'=>$currency['Ref_Key'],
                'ВидДоговора'=>'СПокупателем','IsFolder'=>false,'DeletionMark'=>false,'Номер'=>$contract['number'],
                'Дата'=>$contract['document_date'].'T00:00:00','СрокДействия'=>$contract['end_date'].'T00:00:00',
                'СтавкаНДС'=>'НДС5','СуммаВключаетНДС'=>true];
            $number=$contract['number']; $owner=$party['reference'];
            $found=$client->lookup('contract',"Owner_Key eq guid'$owner' and Номер eq '$number' and DeletionMark eq false",['Ref_Key']);
            if (!$found) {
                $date=$contract['document_date'];
                $sameDate=$client->lookup('contract',"Owner_Key eq guid'$owner' and Дата eq datetime'{$date}T00:00:00' and DeletionMark eq false",['Ref_Key']);
                if ($sameDate) throw new RuntimeException('В 1С есть другая карточка договора этого клиента с той же датой.',409);
            }
            $bindings=InvoiceContractAssignment::contractBindings($db);
            if (count($found)>1) throw new RuntimeException('В 1С найдено несколько договоров с таким номером.',409);
            $actual=$found ? $client->get('contract',OnecMapping::guid($found[0]['Ref_Key'])) : $client->get('contract',$key);
            $linked=array_filter($bindings,static fn(array $ids): bool=>in_array($id,array_map('intval',$ids),true));
            if ($linked && (!$actual || count($linked)!==1 || !isset($linked[$actual['Ref_Key']])))
                throw new RuntimeException('В ERP уже есть другая связь договора.',409);
            $journal=self::journal($db,$id);
            if (!$actual) {
                if ($journal) throw new RuntimeException('Предыдущая попытка создания договора ещё не сверена в 1С.',409);
                // Reserve the exact reference before attempting any external write.
                self::saveJournal($db,$id,['state'=>'creating','reference'=>$key,'version'=>(int)$contract['version']]);
                try { $client->create('contract',$body); }
                finally { $actual=$client->get('contract',$key); }
            }
            if (!$actual || !OnecMapping::customerContract($actual,OnecMapping::ORGANIZATION,$owner,$currency['Ref_Key'])
                || ($actual['Номер']??null)!==$number || substr((string)($actual['Дата']??''),0,10)!==$contract['document_date']
                || ($actual['DeletionMark']??null)!==false || ($actual['IsFolder']??null)!==false || empty($actual['DataVersion'])
                || ($journal && $journal['reference']!==$actual['Ref_Key'])
                || array_diff(array_map('intval',$bindings[$actual['Ref_Key']]??[]),[$id]))
                throw new RuntimeException('1С не подтвердила точную карточку договора.',409);
            $rule=['contract'=>$actual['Ref_Key'],'sample'=>$sample['reference'],'sample_contract'=>$sample['contract_ref'],'item'=>$item];
            if ($linked) return $rule;
            $proof=['state'=>'verified','reference'=>$actual['Ref_Key'],'version'=>(int)$contract['version'],'rule'=>$rule,
                'evidence'=>['number'=>$number,'date'=>$contract['document_date'],'party_ref'=>$owner,'currency'=>$currency['Ref_Key'],
                    'source_invoice'=>$sample['reference'],'source_sha256'=>$sample['raw_sha256'],'native_version'=>$actual['DataVersion']]];
            self::saveJournal($db,$id,$proof);
            Service::command(ArchivedRentCorrection::ACTION,['id'=>$id,'version'=>$contract['version'],'january_native_link'=>true,
                'command_key'=>Support::uuid()]);
            return $rule;
        } finally {
            $q=$db->prepare('SELECT RELEASE_LOCK(?)'); $q->execute([$lock]);
        }
    }

    private static function party(PDO $db,array $contract): array
    {
        if ($contract['status']!=='active' || $contract['template_type']!=='office' || substr($contract['start_date'],0,7)!=='2027-01'
            || !in_array([$contract['number'],$contract['document_date']],[['181','2026-12-07'],['185','2026-12-11']],true))
            throw new RuntimeException('Договор не относится к согласованным январским карточкам.',403);
        $q=$db->prepare('SELECT * FROM parties WHERE id=?'); $q->execute([$contract['party_id']]);
        $party=$q->fetch();
        if (!$party || $party['blocked'] || !$contract['end_date']) throw new RuntimeException('Карточка арендатора недоступна.',409);
        return $party+['reference'=>OnecMapping::guid(InvoiceContractAssignment::partyRef(['party_source'=>$party['source_json']]))];
    }

    private static function journal(PDO $db,int $id): ?array
    {
        $q=$db->prepare('SELECT fact_json FROM rental_facts WHERE namespace=? AND source_key=?');
        $q->execute([self::NS,(string)$id]); $value=$q->fetchColumn();
        return $value===false ? null : Importer::decodeExact($value);
    }

    private static function saveJournal(PDO $db,int $id,array $value): void
    {
        $db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)
            ON DUPLICATE KEY UPDATE fact_json=VALUES(fact_json)')->execute([self::NS,(string)$id,Importer::json($value)]);
    }

    public static function bind(PDO $db,array $actor,array $contract): array
    {
        ArchivedRentCorrection::requireOperator();
        $id=(int)$contract['id']; $party=self::party($db,$contract);
        $proof=self::journal($db,$id);
        if (($proof['state']??null)!=='verified' || $proof['version']!==(int)$contract['version']
            || $proof['evidence']['party_ref']!==$party['reference']) throw new RuntimeException('Нет результата контрольного чтения 1С.',409);
        $bindings=InvoiceContractAssignment::contractBindings($db);
        $ref=$proof['reference'];
        if (isset($bindings[$ref]) || array_filter($bindings,static fn(array $ids): bool=>in_array($id,array_map('intval',$ids),true)))
            throw new RuntimeException('Договор уже связан с 1С.',409);
        $evidence=Importer::canonicalJson($proof['evidence']);
        $db->prepare("INSERT INTO rental_source_bindings(namespace,collection,source_id,entity_type,entity_id,relation_kind,evidence_json,mapping_hash)
            VALUES('january-rent-link','Catalog_ДоговорыКонтрагентов',?,'contract',?,'rental_contract',?,?)")
            ->execute([$ref,$id,$evidence,hash('sha256',$evidence)]);
        Audit::record(ArchivedRentCorrection::ACTION,'contract',$id,null,$proof['evidence']);
        Service::event($db,$actor,ArchivedRentCorrection::ACTION,'Договор №'.$contract['number'].' связан с карточкой 1С по контрольному чтению.',$id,$proof['evidence']);
        return ['id'=>$id,'reference'=>$ref];
    }
}
