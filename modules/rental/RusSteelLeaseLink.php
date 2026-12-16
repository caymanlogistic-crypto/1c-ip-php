<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{Audit,Auth,DB,InvoiceScope,PagePolicy};
use PDO;
use RuntimeException;

/** Reconciles the signed successor and its paid December invoice against the cancelled duplicate. */
final class RusSteelLeaseLink
{
    public const ACTION='contract.correct-rus-steel-link';
    public const ID=970437;
    public const DUPLICATE=970456;
    public const PRIOR=1034;
    public const OBJECT=1101;
    public const SIGNED_SHA='6f54a662331b1d33ab14e60107bc0ea8a829e6cddd467fab86b812d27b6a59de';
    public const FACT='rusSteel163Link';
    private const INVOICE=971601;
    private const PREVIOUS_OBJECT=1073;
    private const FROM='2026-12-25';
    private const END='2027-11-24';
    private const TITLE='Исправить привязку помещения по договору №163';
    private const CANCELLED_EDO='1861463f-04ab-49e0-9f2e-b2f59de655d5';
    private const DUPLICATE_REASON='Дубль договора №163. Исходящий №184 аннулирован в Диадоке.';

    public static function corrected(array $contract): bool
    {
        return (int)$contract['id']===self::ID && $contract['status']==='active' && !empty($contract['signed'])
            && (Importer::decodeExact($contract['source_json'])[self::FACT]['signed_sha256'] ?? null)===self::SIGNED_SHA;
    }

    public static function cancelledDuplicate(array $contract): bool
    {
        return (int)$contract['id']===self::DUPLICATE && $contract['status']==='cancelled'
            && ($contract['reason'] ?? '')===self::DUPLICATE_REASON;
    }

    public static function canCorrect(array $contract): bool
    {
        return (int)$contract['id']===self::ID && $contract['status']==='active'
            && empty(Importer::decodeExact($contract['source_json'])[self::FACT])
            && (Auth::user()['role'] ?? '')==='admin' && Auth::can('finance.write');
    }

    public static function card(array $contract): string
    {
        if ((int)$contract['id']!==self::ID) return '';
        $basis=Importer::decodeExact($contract['source_json'])[self::FACT] ?? [];
        if ($basis) return RentalUI::pairs([['Помещение по подписанному договору','264Н/22'],
            ['Площадь по подписанному договору','83,3 м²']]);
        return self::canCorrect($contract) ? '<div class="demo-row">'.RentalUI::button(self::TITLE,
            '/rental/action-form?id='.self::ID.'&action='.self::ACTION).'</div>' : '';
    }

    public static function form(array $contract): string
    {
        self::authorize($contract);
        $duplicate=Access::contract(self::DUPLICATE);
        $file=self::signed(DB::pdo());
        $fields=RentalUI::pairs([['Договор','№163 от 10.11.2026'],['Помещение','264Н/22'],
            ['Срок аренды','25.12.2026 — 24.11.2027'],['Оплаченный счёт','АЯИП-001297 · 58 709,68 ₽']])
            .'<div class="demo-row">'.Controller::link('/rental/download?id='.$file['id'],$file['filename']).'</div>'
            .'<p class="registry-ui-modal-help">В ERP исправится помещение в договоре и покрытие оплаченного счёта. История карточки №184 и суммы оплаты сохранятся.</p>'
            .PremisesActsCard::hidden('duplicate_version',(string)$duplicate['version'])
            .'<label class="registry-ui-checkbox"><input type="checkbox" name="confirmed" value="1" required><span>Сверил подписанный №163 и аннулирование №184 в Диадоке</span></label>';
        return RentalUI::modal(self::TITLE,Controller::form(self::ACTION,self::ID,(int)$contract['version'],$fields,'Исправить привязку'),
            '', 'contracts-active');
    }

    public static function execute(PDO $db,array $actor,array $input): array
    {
        $contract=Access::contract((int)($input['id'] ?? 0),2);
        self::authorize($contract);
        if (($input['confirmed'] ?? null)!=='1' || InvoiceScope::enabled())
            throw new RuntimeException('Подтвердите сверку договора и проверьте режим учёта счетов.',409);
        Access::contract(self::DUPLICATE,2);
        $target=Service::get($db,'contracts',self::ID);
        $duplicate=Service::get($db,'contracts',self::DUPLICATE);
        Service::version($target,$input);
        Service::version($duplicate,['version'=>$input['duplicate_version'] ?? null]);
        $party=Service::get($db,'parties',(int)$target['party_id']);
        $place=Service::get($db,'rental_objects',self::OBJECT);
        $cadastre=Service::get($db,'cadastre',(int)$place['cadastre_id']);
        if ($target['number']!=='163' || $duplicate['number']!=='184' || $duplicate['status']!=='active' || $duplicate['signed']
            || $target['party_id']!==$duplicate['party_id'] || $party['inn']!=='7743321060'
            || $target['document_date']!=='2026-11-10' || $duplicate['document_date']!==$target['document_date']
            || $target['start_date']!==self::FROM || $duplicate['start_date']!==self::FROM || $duplicate['end_date']!==self::END
            || $target['amount']!=='260000.00' || $duplicate['amount']!==$target['amount']
            || $place['name']!=='264Н/22' || $cadastre['number']!=='77:07:0013001:4984') {
            throw new RuntimeException('Договоры или помещение изменились. Сверьте их с подписанным №163.',409);
        }
        $file=self::signed($db);
        self::assertDuplicateUnused($db);
        $objectRows=$db->prepare('SELECT object_id FROM contract_objects WHERE contract_id=? FOR UPDATE');
        foreach ([self::ID=>self::PREVIOUS_OBJECT,self::DUPLICATE=>self::OBJECT] as $lease=>$object) {
            $objectRows->execute([$lease]);
            if (array_map('intval',$objectRows->fetchAll(PDO::FETCH_COLUMN))!==[$object])
                throw new RuntimeException('Закреплённые за договорами помещения изменились.',409);
        }
        $terms=$db->prepare('SELECT * FROM contract_terms WHERE contract_id=? FOR UPDATE');
        $terms->execute([self::ID]);
        $term=$terms->fetch();
        if (!$term || $terms->fetch() || (int)$term['object_id']!==self::PREVIOUS_OBJECT
            || $term['start_date']!==self::FROM || $term['superseded_on']!==null || $term['amount']!==$target['amount'])
            throw new RuntimeException('Текущее условие аренды №163 требует отдельной сверки.',409);
        $invoice=Service::get($db,'invoices',self::INVOICE);
        $invoiceSource=Importer::decodeExact($invoice['source_json']);
        self::assertInvoice($db,$invoice);
        $basis=['source_file_id'=>$file['id'],'signed_sha256'=>$file['sha256'],'object_id'=>self::OBJECT,
            'previous_object_id'=>self::PREVIOUS_OBJECT,'contractual_area'=>'83.30','duplicate_contract'=>self::DUPLICATE,
            'duplicate_edo_document'=>self::CANCELLED_EDO,'invoice_id'=>self::INVOICE];
        foreach ([$target,$duplicate] as $lease) ContractHistory::remember($db,$lease,$actor,$input['command_key'],$basis);
        $q=$db->prepare("UPDATE contracts SET status='cancelled',reason=?,version=version+1 WHERE id=?");
        $q->execute([self::DUPLICATE_REASON,self::DUPLICATE]);
        Service::available($db,[self::OBJECT],self::FROM,self::END,self::ID,(int)$party['id']);
        $db->prepare('UPDATE contract_objects SET object_id=? WHERE contract_id=? AND object_id=?')
            ->execute([self::OBJECT,self::ID,self::PREVIOUS_OBJECT]);
        $db->prepare('UPDATE contract_terms SET object_id=?,end_date=? WHERE id=?')->execute([self::OBJECT,self::END,$term['id']]);
        LeasePaymentTerms::contractSigned($db,$actor,$target,$file,'2026-11-13');
        $source=Importer::decodeExact($target['source_json']);
        $source[self::FACT]=$basis;
        $db->prepare('UPDATE contracts SET end_date=?,signed=1,source_json=?,version=version+1 WHERE id=?')
            ->execute([self::END,Importer::json($source),self::ID]);
        FinanceService::remember($db,$invoice,(int)$actor['id']);
        foreach (['invoice_objects','invoice_coverage'] as $table) {
            $db->prepare("UPDATE $table SET object_id=? WHERE invoice_id=? AND object_id=?")
                ->execute([self::OBJECT,self::INVOICE,self::PREVIOUS_OBJECT]);
        }
        $invoiceSource[self::FACT]=$basis;
        $db->prepare('UPDATE invoices SET source_json=?,version=version+1 WHERE id=?')
            ->execute([Importer::json($invoiceSource),self::INVOICE]);
        Audit::record(self::ACTION,'contract',self::DUPLICATE,['status'=>'active'],['status'=>'cancelled']+$basis);
        Audit::record(self::ACTION,'contract',self::ID,['object_id'=>self::PREVIOUS_OBJECT],$basis);
        Audit::record(self::ACTION,'invoice',self::INVOICE,['object_id'=>self::PREVIOUS_OBJECT],$basis);
        return ['id'=>self::ID,'message'=>'Помещение 264Н/22 и оплаченный счёт привязаны к договору №163.'];
    }

    public static function signed(PDO $db): array
    {
        $file=Evidence::latest($db,'contract',self::ID,'signed-contract');
        if (!hash_equals(self::SIGNED_SHA,$file['sha256']))
            throw new RuntimeException('Нужен проверенный PDF договора №163, подписанный обеими сторонами в Диадоке.',409);
        return $file;
    }

    private static function authorize(array $contract): void
    {
        if (!self::canCorrect($contract)) throw new RuntimeException('Уточнение договора недоступно.',403);
        PagePolicy::requireCommand(self::ACTION);
    }

    private static function assertDuplicateUnused(PDO $db): void
    {
        foreach ([
            'SELECT 1 FROM invoices WHERE contract_id=?',
            'SELECT 1 FROM rental_documents WHERE contract_id=?',
            'SELECT 1 FROM rental_object_holds WHERE contract_id=?',
            "SELECT 1 FROM rental_files WHERE entity_type='contract' AND entity_id=? AND kind='signed-contract'",
            "SELECT 1 FROM rental_delivery_intents WHERE entity_type='contract' AND entity_id=? AND status IN ('prepared','claimed','pending','running','uncertain','unknown')",
            "SELECT 1 FROM rental_source_bindings WHERE entity_type='contract' AND entity_id=? AND relation_kind='rental_contract'",
        ] as $sql) {
            $q=$db->prepare($sql.' LIMIT 1');
            $q->execute([self::DUPLICATE]);
            if ($q->fetchColumn()) throw new RuntimeException('У №184 есть связанные документы или незавершённые операции. Требуется отдельная сверка.',409);
        }
    }

    private static function assertInvoice(PDO $db,array $invoice): void
    {
        $coverage=$db->prepare('SELECT object_id,start_date,end_date FROM invoice_coverage WHERE invoice_id=? FOR UPDATE');
        $coverage->execute([self::INVOICE]);
        $segment=$coverage->fetch();
        $objects=$db->prepare('SELECT object_id FROM invoice_objects WHERE invoice_id=? FOR UPDATE');
        $objects->execute([self::INVOICE]);
        if ((int)$invoice['contract_id']!==self::ID || $invoice['number']!=='АЯИП-001297' || $invoice['kind']!=='Аренда'
            || $invoice['issued']!=='2026-11-16' || $invoice['period']!=='2026-12' || $invoice['status']!=='active'
            || $invoice['amount']!=='58709.68' || $invoice['paid']!==$invoice['amount']
            || !$segment || $coverage->fetch() || (int)$segment['object_id']!==self::PREVIOUS_OBJECT
            || $segment['start_date']!==self::FROM || $segment['end_date']!=='2026-12-31'
            || array_map('intval',$objects->fetchAll(PDO::FETCH_COLUMN))!==[self::PREVIOUS_OBJECT])
            throw new RuntimeException('Исходные суммы, оплата или покрытие счёта АЯИП-001297 отличаются от проверенных.',409);
    }
}
