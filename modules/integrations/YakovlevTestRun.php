<?php
declare(strict_types=1);

namespace Modules\Integrations;

/** Local, session-scoped model. This class has no access to the ERP registry or provider credentials. */
final class YakovlevTestRun
{
    public const PARTY = ['name'=>'ООО «ПЛАНЭКС»','inn'=>'5406854242','kpp'=>'540601001'];
    private const TEST_MAILBOX = 'demo-planex';
    public const TOTALS = ['net'=>'1220.00','vat'=>'268.40','gross'=>'1488.40'];
    public const GROUPS = [
        'party'=>['Контрагент 1С','Создать контрагента ПЛАНЭКС','Удалить контрагента ПЛАНЭКС','Удалён'],
        'contract'=>['Договор с контрагентом','Создать договор ПЛАНЭКС','Удалить договор ПЛАНЭКС','Удалён'],
        'invoice'=>['Счёт покупателю','Создать счёт ПЛАНЭКС','Удалить счёт ПЛАНЭКС','Удалён'],
        'sale'=>['Реализация','Создать и провести реализацию на основании счёта','Снять проведение реализации','Проведение снято'],
        'upd'=>['УПД','Выставить УПД','Убрать УПД','Удалён'],
        'invitation'=>['Приглашение Диадока','Послать приглашение в Диадок','Отозвать приглашение','Отозвано'],
        'draft'=>['Черновик Диадока','Сохранить комплект в черновиках','Удалить комплект из черновиков','Удалён'],
    ];
    private const PARENTS = [
        'party'=>[], 'contract'=>['party'], 'invoice'=>['party','contract'], 'sale'=>['invoice'], 'upd'=>['sale'],
        'invitation'=>[], 'draft'=>['invoice','upd'],
    ];

    public static function start(): array
    {
        return ['id'=>Support::uuid(), 'revision'=>0, 'records'=>[], 'results'=>[]];
    }

    public static function problem(array $run, string $slot, bool $add): ?string
    {
        if (!isset(self::GROUPS[$slot])) throw new \RuntimeException('Неизвестная операция.',400);
        $record = $run['records'][$slot] ?? null;
        $name = self::GROUPS[$slot][0];
        if ($add) {
            if (in_array($slot,['contract','invoice'],true) && isset($run['records']['party'])
                && array_diff_assoc(self::PARTY,$run['records']['party'])) {
                return 'Сверьте ИНН, КПП и наименование контрагента.';
            }
            if ($record && ($slot !== 'sale' || $record['posted'])) return 'Операция уже выполнена.';
            if ($record && $record['run'] !== $run['id']) return 'Запись существовала до прогона.';
            foreach (self::PARENTS[$slot] as $parent) {
                $source = $run['records'][$parent] ?? null;
                if (!$source || ($parent === 'sale' && !$source['posted'])) {
                    return 'Сначала выполните шаг «'.self::GROUPS[$parent][0].'».';
                }
            }
            return null;
        }
        if (!$record || ($slot === 'sale' && !$record['posted'])) return 'Шаг «'.$name.'» ещё недоступен для отмены.';
        if ($record['run'] !== $run['id']) return 'Запись существовала до прогона.';
        foreach (self::PARENTS as $dependent=>$parents) {
            if ($dependent !== 'sale' && isset($run['records'][$dependent]) && in_array($slot,$parents,true)) {
                return 'Сначала отмените шаг «'.self::GROUPS[$dependent][0].'».';
            }
        }
        if ($slot === 'invoice' && isset($run['records']['sale'])) {
            if ($run['records']['sale']['posted']) return 'Сначала снимите проведение реализации.';
            if ($run['records']['sale']['run'] !== $run['id']) return 'Связанная реализация существовала до прогона.';
        }
        return null;
    }

    public static function apply(array $run, string $slot, bool $add, string $id, int $revision): array
    {
        // PHP holds the session lock. An old button cannot act on any newer version of the run.
        if ($id !== $run['id'] || $revision !== $run['revision']) {
            throw new \RuntimeException('Состояние прогона изменилось. Обновите страницу.',409);
        }
        if ($problem = self::problem($run,$slot,$add)) throw new \RuntimeException($problem,409);

        if ($add) {
            $record = self::create($run,$slot);
            $run['records'][$slot] = $record;
        } else {
            $record = $run['records'][$slot];
            $record['status'] = self::GROUPS[$slot][3];
            if ($slot === 'sale') {
                $record['posted'] = false;
                $run['records'][$slot] = $record;
            } else {
                unset($run['records'][$slot]);
                if ($slot === 'invoice') unset($run['records']['sale']);
            }
        }
        $run['results'][$slot] = array_diff_key($record,['xml'=>true,'content'=>true]);
        $run['revision']++;
        return $run;
    }

    public static function clean(array $run,string $id,int $revision,bool $saleOnly=false,?YakovlevTestProgress $progress=null): array
    {
        if ($run['id']!==$id || $run['revision']!==$revision || !$run['records']) {
            throw new \RuntimeException('Состояние прогона изменилось. Обновите страницу.',409);
        }
        if ($saleOnly && (!isset($run['records']['sale']) || isset($run['records']['upd']))) {
            throw new \RuntimeException('Реализация недоступна для удаления.',409);
        }
        $groups = $saleOnly ? ['sale'] : ['draft','invitation','upd','sale','invoice','contract','party'];
        foreach ($groups as $group) {
            if (!isset($run['records'][$group])) continue;
            $undo = static function () use (&$run,$group): void {
                if ($group!=='sale' || $run['records']['sale']['posted']) {
                    $run = self::apply($run,$group,false,$run['id'],$run['revision']);
                }
                if ($group==='sale') {
                    $run['results']['sale'] = array_replace($run['results']['sale'],['status'=>'Удалена']);
                    unset($run['records']['sale']);
                    $run['revision']++;
                }
            };
            if ($progress) $progress->measure('Очистка — '.self::GROUPS[$group][0],$undo);
            else $undo();
        }
        if (!$saleOnly) $run['id'] = Support::uuid();
        return $run;
    }

    private static function create(array $run, string $slot): array
    {
        $records = $run['records'];
        $date = date('Y-m-d');
        $base = ['id'=>Support::uuid(), 'date'=>$date, 'run'=>$run['id'], 'status'=>'Создан'];
        $number = str_pad((string)($run['revision']+1),4,'0',STR_PAD_LEFT);
        $document = $base + self::TOTALS;
        return match ($slot) {
            'party' => self::PARTY + $base,
            'contract' => $base + ['basis'=>$records['party']['id']],
            'invoice' => $document + ['number'=>'Т-СЧ-'.$number, 'basis'=>$records['contract']['id']],
            'sale' => array_replace(
                $records['sale'] ?? ($document + ['number'=>'Т-РЛ-'.$number, 'basis'=>$records['invoice']['id']]),
                ['posted'=>true, 'status'=>'Проведена']
            ),
            'upd' => self::upd($document + ['number'=>'Т-УПД-'.$number, 'basis'=>$records['sale']['id'], 'basis_number'=>$records['sale']['number']]),
            'invitation' => ['status'=>'Ожидает ответа', 'recipient'=>'Тестовый ящик ПЛАНЭКС', 'mailbox'=>self::TEST_MAILBOX] + $base,
            'draft' => self::draft($base,$records['invoice'],$records['upd']),
        };
    }

    private static function draft(array $base,array $invoice,array $upd): array
    {
        $xmlHash = hash('sha256',$upd['xml']);
        if (!hash_equals($upd['sha256'],$xmlHash) || array_intersect_key($upd,self::TOTALS) !== array_intersect_key($invoice,self::TOTALS)) {
            throw new \RuntimeException('Состав или суммы учебного комплекта изменились.',409);
        }
        $pdf = \Modules\Rental\Documents::renderPdf(
            '<h1>Учебный счёт № '.Support::e($invoice['number']).'</h1><p>Дата '.Support::e($invoice['date']).'</p>'
            .'<p>Покупатель '.Support::e(self::PARTY['name']).'</p><p>Учебная услуга</p>'
            .'<p>К оплате '.Support::e($invoice['gross']).' руб. В том числе НДС '.Support::e($invoice['vat']).' руб.</p>'
        );
        if (!str_starts_with($pdf,'%PDF-')) throw new \RuntimeException('Не сформирован файл учебного счёта.');
        $files = ['Учебный-счёт-'.$invoice['number'].'.pdf'=>$pdf, $upd['filename']=>$upd['xml']];
        return [
            'status'=>'Сохранён в черновиках',
            'recipient'=>'Тестовый ящик ПЛАНЭКС',
            'mailbox'=>self::TEST_MAILBOX,
            'files'=>array_map(static fn(string $bytes): string=>hash('sha256',$bytes),$files),
            'content'=>$files,
        ] + $base;
    }

    private static function upd(array $record): array
    {
        $file = YakovlevTestUpd::build($record);
        return $record + ['filename'=>$file['name'], 'xml'=>$file['xml'], 'sha256'=>hash('sha256',$file['xml'])];
    }
}
