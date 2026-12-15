<?php
declare(strict_types=1);

namespace Modules\Rental;

use PDO;

final class PersonalDocumentHandoff
{
    public const STAGE = 'Личная передача';
    public const FILTER = 'personal-handoff';
    public const TASK = 'Распечатать и передать документы арендатору';

    public static function forParty(PDO $db,int $partyId): bool
    {
        return $partyId > 0 && (DirectoryDetails::read($db,'parties',$partyId)['party_type'] ?? '')==='person';
    }

    public static function approvedContractFiles(PDO $db,array $contract): array
    {
        $query=$db->prepare("SELECT f.* FROM rental_packet_confirmations b
            JOIN rental_files f ON f.id=b.legal_file_id AND f.sha256=b.legal_file_sha256
            WHERE b.record_kind='contract' AND b.record_id=? AND b.record_version<=?
            AND b.workflow_epoch=(SELECT epoch FROM rental_runtime_context WHERE id=1)
            ORDER BY b.workflow_revision DESC LIMIT 1");
        $query->execute([$contract['id'],$contract['version']]);
        $file=$query->fetch();
        if (!$file && $contract['status']==='approved') {
            $query=$db->prepare("SELECT f.* FROM rental_approvals a JOIN rental_files f ON f.id=a.file_id
                WHERE a.entity_type='contract' AND a.entity_id=? AND a.role='lawyer'
                AND f.entity_type=a.entity_type AND f.entity_id=a.entity_id");
            $query->execute([$contract['id']]);
            $file=$query->fetch();
        }
        if (!$file) return [];
        try {
            Evidence::integrity($file);
            return LegalHandoff::approvedFiles($db,(int)$contract['id'],$file) ?? [$file];
        } catch (\RuntimeException $error) {
            if ($error instanceof \PDOException) throw $error;
            return [];
        }
    }

    public static function pendingContract(PDO $db,array $contract): bool
    {
        return $contract['status']==='active' && empty($contract['signed'])
            && RegistryState::managed($contract)
            && self::forParty($db,(int)$contract['party_id'])
            && WorkflowEvents::activatedByAccountant($db,$contract);
    }
}
