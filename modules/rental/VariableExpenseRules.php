<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\RoleService;
use Modules\Integrations\Config;
use PDO;
use RuntimeException;

final class VariableExpenseRules
{
    public const PREVIEW='invoice.variable-rule-preview';
    public const SAVE='invoice.variable-rule-save';
    public const SAVE_ACTIONS=[self::SAVE,VariableExpensePrimary::SAVE];
    private const FACT='rental_variable_expense_part_two_rules';
    public const MODES=['direct'=>'Целиком на один офис','area'=>'По площади','excluded'=>'Исключение'];
    public const KINDS=['main'=>'Основной ПИК','corridor'=>'Общий расход ПИК','water'=>'Вода и водоотведение',
        'electricity'=>'Электроэнергия','waste'=>'ТКО'];
    public const SERVICES=[''=>'Все услуги компонента','maintenance'=>'Содержание помещения','sewer'=>'Водоотведение',
        'cold_water'=>'Холодное водоснабжение','common_electricity'=>'Электроэнергия на общие нужды','hot_water'=>'Горячее водоснабжение',
        'waste'=>'ТКО','heating'=>'Отопление','electricity'=>'Электроэнергия','windows'=>'Мытьё окон',
        'security'=>'Охранные услуги','territory'=>'Содержание территории','cable'=>'Кабельное вещание'];

    public static function requireManage(?array $actor): void
    {
        if (!RoleService::canAdmin($actor)) {
            throw new RuntimeException('Настройки расчёта доступны только системному администратору.',403);
        }
    }

    public static function read(PDO $db,string $month): array
    {
        $state=UpdEvidence::fact($db,self::FACT,$month);
        return self::state($state);
    }

    private static function state(array $saved): array
    {
        return [
            'version'=>$saved['version'] ?? 0,
            'rules'=>array_replace(self::defaults(),$saved['rules'] ?? []),
            'changed'=>$saved['changed'] ?? [],
        ];
    }

    public static function defaults(): array
    {
        $rules=[];
        foreach (VariableExpensePartTwo::offices() as $office) foreach ($office['rules'] as $entry) {
            $mode=$entry['mode'] ?? (($entry['denominator']==='1')?'direct':'area');
            $base=$entry['denominator'];
            $id=substr(hash('sha256',implode(':',[$entry['provider'],$entry['key'],$entry['kind'],$mode,$base])),0,20);
            $rules[$id] ??= array_intersect_key($entry,array_flip(['provider','key','kind']))
                +['mode'=>$mode,'base'=>$base,'service'=>'','areas'=>[],'offices'=>[],
                    'reference'=>$entry['reference'] ?? 'СогласованиеFINAL.xlsx, строки 67–88','revision'=>0];
            $rules[$id]['offices'][]=$office['name'];
        }
        return $rules;
    }

    public static function validate(PDO $db,string $month,array $input,array $current): array
    {
        if ($month!==VariableExpenses::MONTH || ($input['type'] ?? null)!==VariableExpenseScope::Second->value) {
            throw new RuntimeException('Настройки доступны для ноября 2026 года, часть 2.',422);
        }
        $id=(string)($input['rule'] ?? '');
        $old=$current['rules'][$id] ?? null;
        if (!$old || (string)$current['version']!==($input['version'] ?? null)) {
            throw new RuntimeException('Правила изменились. Откройте настройки заново.',409);
        }
        $provider=DirectoryDetails::text($input,'provider',32);
        $kind=DirectoryDetails::text($input,'kind',32);
        $key=DirectoryDetails::text($input,'account',100);
        $mode=DirectoryDetails::text($input,'mode',32);
        $service=DirectoryDetails::text($input,'service',32);
        $reason=DirectoryDetails::text($input,'reason',600) ?: 'Изменение правила в настройках расчёта';
        $reference=DirectoryDetails::text($input,'reference',600) ?: $old['reference'];
        if (!isset(self::MODES[$mode],self::KINDS[$kind],self::SERVICES[$service],VariableExpensePartTwo::PROVIDERS[$provider])
            || !$key) {
            throw new RuntimeException('Укажите источник и способ распределения.',422);
        }
        self::validateSource($db,$provider,$key,$kind,$service);
        $names=VariableExpensePartTwo::offices();
        $offices=$input['offices'] ?? [];
        if (!is_array($offices) || !$offices || count($offices)>count($names) || ($mode==='direct' && count($offices)!==1)) {
            throw new RuntimeException('Выберите обслуживаемые офисы. Прямой расход относится к одному офису.',422);
        }
        foreach ($offices as $office) {
            if (!is_string($office) || !isset($names[$office])) throw new RuntimeException('Выберите офис из списка.',422);
        }
        $offices=array_values(array_unique($offices));
        $base=$mode==='area'?self::area(DirectoryDetails::text($input,'base',24)):'1';
        $areas=$old['areas'];
        $areaRoom=DirectoryDetails::text($input,'area_office',32);
        $area=DirectoryDetails::text($input,'area',24);
        if ($areaRoom!=='') {
            if ($mode!=='area' || !in_array($areaRoom,$offices,true)) {
                throw new RuntimeException('Расчётную площадь можно указать для офиса из долевого правила.',422);
            }
            if ($area==='') unset($areas[$areaRoom]);
            else $areas[$areaRoom]=self::area($area);
        } elseif ($area!=='') throw new RuntimeException('Выберите офис, к которому относится площадь.',422);
        $areas=$mode==='area'?array_intersect_key($areas,array_fill_keys($offices,true)):[];
        $percentages=$mode==='area'?self::percentages($input['percentages'] ?? [],$offices,$old['percentages'] ?? []):[];
        $next=compact('provider','key','kind','service','mode','base','offices','areas','percentages','reference','reason')
            +['revision'=>$current['version']+1];
        foreach ($current['rules'] as $otherId=>$other) {
            if ($id===$otherId || $provider!==$other['provider'] || $key!==$other['key']
                || !array_intersect($offices,$other['offices'])) continue;
            $sameComponent=($kind==='water')===($other['kind']==='water');
            $overlap=$service==='' || $other['service']==='' || $service===$other['service'];
            if ($sameComponent && $overlap) throw new RuntimeException('Эта строка поставщика уже распределяется на выбранный офис.',422);
        }
        return [$id,$old,$next,self::affectedOffices($old,$next,array_column($names,'area','name'))];
    }

    private static function affectedOffices(array $before,array $after,array $areas): array
    {
        $offices=array_values(array_unique([...($before['offices'] ?? []),...($after['offices'] ?? [])]));
        return array_values(array_filter($offices,static fn(string $office): bool=>
            self::officeTerms($before,$office,$areas[$office])!==self::officeTerms($after,$office,$areas[$office])));
    }

    private static function officeTerms(array $rule,string $office,string $defaultArea): ?array
    {
        if (!in_array($office,$rule['offices'] ?? [],true)) return null;
        $terms=array_intersect_key($rule,array_flip(['provider','key','kind','service','mode']));
        if ($rule['mode']==='area') {
            [$numerator,$denominator]=self::shareTerms($rule,$office,$rule['areas'][$office] ?? $defaultArea);
            $terms['share']=bcdiv($numerator,$denominator,30);
        }
        ksort($terms);
        return $terms;
    }

    /** Recover the affected offices without rewriting the existing rule history. */
    public static function affectedRevisions(PDO $db,string $month,array $state,array $positions): array
    {
        $affected=$latest=[];
        $areas=array_column($positions,'area','name');
        $q=$db->prepare('SELECT fact_json FROM rental_facts WHERE namespace=? AND operative=1 AND source_key LIKE ? ORDER BY id');
        $q->execute([self::FACT.'_history',$month.':%']);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $entry=Importer::decodeExact($json);
            $id=$entry['rule'];
            $revision=$entry['after']['revision'];
            if ($revision>($state['rules'][$id]['revision'] ?? 0)) continue;
            $latest[$id]=$entry['after'];
            foreach (self::affectedOffices($entry['before'],$entry['after'],$areas) as $office) {
                $affected[$office]=max($affected[$office] ?? 0,$revision);
            }
        }
        $defaults=self::defaults();
        // A preview can contain a proposed revision that has not been saved in history yet.
        foreach ($state['rules'] as $id=>$rule) {
            if ($rule['revision']<=($latest[$id]['revision'] ?? 0)) continue;
            $offices=$rule['revision']<=($state['version'] ?? 0)
                ? ($state['changed'][$id] ?? $rule['offices'])
                : self::affectedOffices($latest[$id] ?? $defaults[$id] ?? [],$rule,$areas);
            foreach ($offices as $office) {
                $affected[$office]=max($affected[$office] ?? 0,$rule['revision']);
            }
        }
        return $affected;
    }

    private static function percentages(mixed $input,array $offices,array $previous): array
    {
        if (!is_array($input)) throw new RuntimeException('Укажите долю для выбранного офиса.',422);
        $selected=array_fill_keys($offices,true);
        $percentages=array_intersect_key($previous,$selected);
        foreach ($input as $office=>$value) {
            if (!isset($selected[$office]) || !is_string($value)) {
                throw new RuntimeException('Укажите долю для выбранного офиса.',422);
            }
            $value=str_replace(',','.',trim($value));
            if ($value==='') {
                unset($percentages[$office]);
                continue;
            }
            if (!preg_match('/^\d{1,6}(?:\.\d{1,4})?$/D',$value)) {
                throw new RuntimeException('Укажите долю офиса '.$office.' числом от нуля, до четырёх знаков после запятой.',422);
            }
            $percentages[$office]=rtrim(rtrim(bcadd($value,'0',4),'0'),'.');
        }
        return $percentages;
    }

    /** Keep the rule denominator so the same share also feeds the office and supplier totals. */
    public static function shareTerms(array $rule,string $office,string $area): array
    {
        if ($rule['mode']==='direct') return ['1','1'];
        $override=$rule['percentages'][$office] ?? null;
        $numerator=$override===null?$area:bcdiv(bcmul($rule['base'],$override,12),'100',12);
        return [$numerator,$rule['base']];
    }

    private static function validateSource(PDO $db,string $provider,string $key,string $kind,string $service): void
    {
        $validKind=match($provider) {
            'pik'=>in_array($kind,['main','corridor','water'],true),
            'mosvodokanal'=>$kind==='water',
            'mosenergo'=>$kind==='electricity',
            'ecotechprom'=>$kind==='waste',
        };
        $validService=$service==='' || (match($kind) {
            'water'=>in_array($service,VariableExpensePartTwo::WATER_SERVICES,true),
            'electricity'=>$service==='electricity',
            'waste'=>$service==='waste',
            default=>!in_array($service,VariableExpensePartTwo::WATER_SERVICES,true),
        });
        if (!$validKind || !$validService) throw new RuntimeException('Услуга или компонент не соответствует поставщику.',422);
        foreach (self::defaults() as $rule) {
            if ($rule['provider']===$provider && $rule['key']===$key) return;
        }
        if ($provider==='ecotechprom') throw new RuntimeException('Для ТКО выберите подтверждённое основание в архиве.',422);
        $q=$db->prepare("SELECT 1 FROM external_documents d JOIN external_document_details x ON x.document_id=d.id
            WHERE d.provider=? AND ".($provider==='mosvodokanal'?'d.number':'x.account_display')."=? LIMIT 1");
        $q->execute([$provider,$key]);
        if (!$q->fetchColumn()) throw new RuntimeException('Лицевой счёт или документ не найден в архиве поставщика.',422);
    }

    private static function area(string $value): string
    {
        $value=str_replace(',','.',$value);
        if (!preg_match('/^\d{1,6}(?:\.\d{1,4})?$/D',$value) || bccomp($value,'0',4)<=0) {
            throw new RuntimeException('Укажите положительную площадь и базу распределения.',422);
        }
        return rtrim(rtrim(bcadd($value,'0',4),'0'),'.');
    }

    public static function draft(PDO $db,string $month,array $input): array
    {
        $current=self::read($db,$month);
        [$id,$old,$next,$offices]=self::validate($db,$month,$input,$current);
        $proposed=$current;
        $proposed['rules'][$id]=$next;
        $proposed['changed'][$id]=$offices;
        $oldRegistry=VariableExpenses::registry($db,$month,VariableExpenseScope::Second,$current);
        $newRegistry=VariableExpenses::registry($db,$month,VariableExpenseScope::Second,$proposed);
        return compact('id','old','next','offices','oldRegistry','newRegistry','current');
    }

    public static function signature(string $month,string $id,array $new): string
    {
        return hash_hmac('sha256',Importer::canonicalJson([$month,$id,$new]),Config::key());
    }

    public static function save(PDO $db,array $actor,array $input): array
    {
        self::requireManage($actor);
        $month=(string)($input['month'] ?? '');
        if ($month!==VariableExpenses::MONTH) throw new RuntimeException('Расчёт за этот месяц не настроен.',422);
        $db->prepare("INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,'{}',1)
            ON DUPLICATE KEY UPDATE source_key=VALUES(source_key)")->execute([self::FACT,$month]);
        $q=$db->prepare('SELECT fact_json FROM rental_facts WHERE namespace=? AND source_key=? FOR UPDATE');
        $q->execute([self::FACT,$month]);
        $saved=Importer::decodeExact($q->fetchColumn());
        [$id,$old,$next,$offices]=self::validate($db,$month,$input,self::state($saved));
        if (!hash_equals(self::signature($month,$id,$next),(string)($input['preview'] ?? ''))) {
            throw new RuntimeException('Сначала проверьте изменения правила.',422);
        }
        $saved['version']=$next['revision'];
        $saved['rules'][$id]=$next;
        $saved['changed'][$id]=array_values(array_unique([...($saved['changed'][$id] ?? []),...$offices]));
        $db->prepare('UPDATE rental_facts SET fact_json=? WHERE namespace=? AND source_key=?')
            ->execute([Importer::json($saved),self::FACT,$month]);
        $db->prepare('INSERT INTO rental_facts(namespace,source_key,fact_json,operative) VALUES(?,?,?,1)')
            ->execute([self::FACT.'_history',$month.':'.$next['revision'],Importer::json([
                'month'=>$month,'rule'=>$id,'before'=>$old,'after'=>$next,'offices'=>$offices,
                'actor'=>(int)$actor['id'],'saved_at'=>date(DATE_ATOM),
            ])]);
        $message='Редакция правила сохранена. Проверьте изменившиеся расчёты.';
        Service::event($db,$actor,self::SAVE,$message,metadata:['month'=>$month,'rule'=>$id,'revision'=>$next['revision']]);
        return ['message'=>$message];
    }

    public static function history(PDO $db,string $month,string $id): array
    {
        $q=$db->prepare("SELECT f.fact_json,u.name FROM rental_facts f LEFT JOIN users u ON u.id=JSON_EXTRACT(f.fact_json,'$.actor')
            WHERE f.namespace=? AND f.operative=1 AND f.source_key LIKE ?
            AND JSON_UNQUOTE(JSON_EXTRACT(f.fact_json,'$.rule'))=? ORDER BY f.id DESC");
        $q->execute([self::FACT.'_history',$month.':%',$id]);
        return array_map(static fn(array $row): array => Importer::decodeExact($row['fact_json'])+['author'=>$row['name']],$q->fetchAll());
    }

    public static function sourceLabel(array $rule): string
    {
        return VariableExpensePartTwo::PROVIDERS[$rule['provider']].' · '.$rule['key'];
    }
}
