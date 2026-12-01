<?php
declare(strict_types=1);

namespace Modules\Rental;

use Modules\Integrations\{YakovlevDiadocApi,YakovlevSandbox};
use PDO;
use RuntimeException;

final class UpdExchangeStatus
{
    public const BATCH_SIZE=4;

    public static function check(PDO $db,string $month,mixed $value): array
    {
        $max=self::BATCH_SIZE-1;
        if (!is_string($value) || !preg_match('/\A[1-9]\d{0,17}(?:,[1-9]\d{0,17}){0,'.$max.'}\z/D',$value)) {
            throw new RuntimeException('Укажите контрагентов для проверки обмена.',422);
        }
        $ids=array_unique(explode(',',$value));
        $allowed=array_column(UpdRegister::invoices($db,$month),null,'party_id');
        foreach ($ids as $id) {
            if (!isset($allowed[$id])) throw new RuntimeException('Контрагент недоступен для этого месяца.',404);
        }

        $query=$db->prepare('SELECT id,inn,kpp FROM parties WHERE id IN ('.implode(',',array_fill(0,count($ids),'?')).')');
        $query->execute(array_values($ids));
        $parties=[];
        $statuses=array_fill_keys($ids,'requisites');
        foreach ($query as $party) {
            $id=(string)$party['id'];
            $inn=(string)$party['inn'];
            $kpp=(string)$party['kpp'];
            if (!preg_match('/\A\d{10}\z/D',$inn) || !preg_match('/\A\d{9}\z/D',$kpp)) continue;
            $statuses[$id]='unavailable';
            $parties[$id]=[$inn,$kpp];
        }
        if (!$parties || !YakovlevSandbox::closingSettings($month)) return $statuses;

        try {
            YakovlevDiadocApi::closing($month,static function(YakovlevDiadocApi $api) use($month,$parties,&$statuses): void {
                foreach ($parties as $id=>[$inn,$kpp]) {
                    try {
                        $statuses[$id]=$api->closingExchange($inn,$kpp,$month)['status'];
                    } catch (RuntimeException $error) {
                        if ($error->getCode()===429 || str_starts_with($error->getMessage(),'DIADOC_LOCAL_SELLER')) break;
                    }
                }
            });
        } catch (RuntimeException $error) {
            if ($error->getMessage()==='DIADOC_LOCAL_BUSY') throw new RuntimeException('Диадок занят другой операцией.',409);
        }
        return $statuses;
    }
}
