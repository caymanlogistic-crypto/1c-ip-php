<?php
declare(strict_types=1);

namespace Modules\Integrations;

use Modules\Rental\PartySupplementMapping;
use PDO;
use RuntimeException;

final class YakovlevPartyRequisites
{
    public static function apply(PDO $db,array $documents,array $addressKinds,string $batch,int $actor): array
    {
        $summary=['linked'=>0,'updated'=>0,'review'=>0];
        $matched=[];
        $rows=$db->query("SELECT id,inn,kpp,legal_address,postal_address,version,source_json FROM parties
            WHERE JSON_CONTAINS_PATH(source_json,'one','$.source_party_guid','$.Ref_Key') ORDER BY id FOR UPDATE");
        foreach ($rows->fetchAll() as $party) {
            $source=Support::decode($party['source_json']);
            $refs=array_unique(array_filter([$source['source_party_guid'] ?? null,$source['Ref_Key'] ?? null], 'is_string'));
            foreach ($refs as $ref) {
                if (isset($documents['parties:'.$ref])) $matched[$ref][]=[$party,count($refs)===1];
            }
        }
        $audit=$db->prepare("INSERT INTO audit_log(user_id,action,entity_type,entity_id,before_json,after_json)
            VALUES(?,'onec-yakovlev.party-requisites','party',?,?,?)");
        foreach ($matched as $ref=>$matches) {
            $record=$documents['parties:'.$ref]['raw']['fields']['record'];
            if (($record['DeletionMark'] ?? null)!==false || ($record['IsFolder'] ?? null)!==false
                || ($record['ЮридическоеФизическоеЛицо'] ?? null)!=='ЮридическоеЛицо') continue;
            $summary['linked']++;
            [[$party,$identityConfirmed]]=$matches;
            $inn=trim((string)($record['ИНН'] ?? ''));
            $kpp=trim((string)($record['КПП'] ?? ''));
            $version=trim((string)($record['DataVersion'] ?? ''));
            if (count($matches)!==1 || !$identityConfirmed || $version==='' || !preg_match('/^\d{10}$/D',$inn)
                || trim((string)$party['inn'])!==$inn || !preg_match('/^\d{9}$/D',$kpp)
                || (trim((string)$party['kpp'])!=='' && trim((string)$party['kpp'])!==$kpp)) {
                $summary['review']++;
                continue;
            }
            $fields=['kpp'=>$kpp]+PartySupplementMapping::addresses($record,$addressKinds);
            $review=$fields['legal_address']===null || trim((string)($record['НаименованиеПолное'] ?? ''))==='';
            $before=[];
            $after=[];
            foreach ($fields as $field=>$value) {
                if ($value===null) continue;
                $existing=trim((string)$party[$field]);
                if ($existing==='') {
                    $before[$field]=$party[$field];
                    $after[$field]=$value;
                } elseif ($existing!==$value) {
                    $review=true;
                }
            }
            if ($review) $summary['review']++;
            if (!$after) continue;

            $columns=implode(',',array_map(static fn(string $field): string=>$field.'=?',array_keys($after)));
            $update=$db->prepare('UPDATE parties SET '.$columns.',version=version+1 WHERE id=? AND version=?');
            $update->execute([...array_values($after),$party['id'],$party['version']]);
            if ($update->rowCount()!==1) throw new RuntimeException('PARTY_REQUISITES_VERSION_CHANGED');
            $audit->execute([$actor,$party['id'],Support::json($before),Support::json($after+[
                'source_ref'=>$ref,'source_version'=>$version,'archive_batch'=>$batch,
            ])]);
            $summary['updated']++;
        }
        return $summary;
    }
}
