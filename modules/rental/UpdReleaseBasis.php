<?php
declare(strict_types=1);

namespace Modules\Rental;

use DomainException;
use Modules\Integrations\{Config, OnecMapping, Support, YakovlevImport};
use PDO;
use RuntimeException;

/** Basis of a closing UPD for fixed rent, taken from an exact 1C invoice original. */
final class UpdReleaseBasis
{
    public static function inspect(PDO $db,array $invoice,array $check,array $decision,string $month,
        ?string $shortfallChoice=null,bool $issueWithoutPayment=false): array
    {
        $id = (int)$invoice['id'];
        $bills = array_values(array_filter($check['bills'] ?? [], static fn(array $bill): bool => (int)$bill['invoice_id'] === $id));
        $amount = count($bills) === 1 ? UpdEvidence::money($bills[0]['amount']) : null;
        if (isset($check['rent_supplement'])) $amount=$check['billed'];
        $payer=Importer::decodeExact(($invoice['payer_snapshot'] ?? null) ?: '{}');
        $reason = match (true) {
            $invoice['status'] !== 'active' => 'Уточните, действует ли этот счёт.',
            ($check['party_type'] ?? null) !== 'company' || ($payer['party_type'] ?? null)==='person'
                => 'Подтвердите тип арендатора по карточке 1С.',
            count($bills) !== 1 => 'Уточните связь счёта ERP с одним оригиналом 1С.',
            default => self::comparison($check,$decision,$shortfallChoice!==null,$issueWithoutPayment),
        };
        if ($reason !== null) return compact('amount','reason');
        $payments=UpdReconciliation::payments($db,$invoice);
        if (isset($payments['payment_question'])) {
            return ['amount'=>$amount, 'reason'=>'Сверьте распределение банковских поступлений по счёту ERP.'];
        }
        try {
            $basis=self::archive($db, $invoice, $bills[0], $month);
            if (isset($check['rent_supplement'])) return self::withSupplement($db,$invoice,$check,$basis,$month);
            if ($shortfallChoice===null) {
                if (($decision['source'] ?? null)!=='erp') {
                    return $issueWithoutPayment ? $basis+['received_amount'=>'0.00'] : $basis;
                }
                $reduction=RentReturnAdjustment::forMonth($db,Access::contract((int)$invoice['contract_id']),$month);
                if ($reduction && ($reduction['invoice_id']!==$id || $reduction['invoice_number']!==$invoice['number'])) {
                    throw new DomainException('Сверьте перерасчёт по ДС с исходным счётом.');
                }
                $basis=self::onErpAmount($basis,$decision['amount'],$reduction);
                return $issueWithoutPayment ? $basis+['received_amount'=>'0.00'] : $basis;
            }
            $received=$check['received'];
            if (count($check['bills'])!==1 || $payments['allocated_paid']!==$received
                || UpdEvidence::money($invoice['amount'])!==$basis['amount']) {
                throw new DomainException('Уточните оплату по одному счёту за этот месяц.');
            }
            $store=Config::store();
            $originals=array_column((new MonthlyInvoiceArchive($db,$store))->rows(),null,'reference');
            $target=$originals[$basis['ref']] ?? null;
            if (!$target || array_keys($target['periods'] ?? [])!==[$month]
                || ((new MonthlyBankEvidence($db,$store))->settled(
                    [$basis['ref']=>$target],$originals,date('Y-m-d'))[$basis['ref']] ?? null)!==$received) {
                throw new DomainException('Подтвердите частичную оплату по выписке 1С.');
            }
            return $shortfallChoice===UpdAmountDecision::BILLED_AMOUNT
                ? $basis+['received_amount'=>$received]
                : self::onPayment($basis,$received);
        } catch (DomainException $error) {
            return ['amount'=>$amount, 'reason'=>$error->getMessage()];
        } catch (\InvalidArgumentException) {
            return ['amount'=>$amount, 'reason'=>'Сверьте точные реквизиты и значения строк в оригинале счёта 1С.'];
        } catch (RuntimeException $error) {
            if ($error instanceof \PDOException || $error->getCode()!==409) throw $error;
            return ['amount'=>$amount,'reason'=>$error->getMessage()];
        }
    }

    public static function forDecision(PDO $db,array $invoice,array $check,array $amountDecision,string $month,array $paymentDecision): array
    {
        $choice=UpdAmountDecision::releaseChoice($paymentDecision);
        $issueWithoutPayment=($paymentDecision['source'] ?? null)==='issue'
            && ($paymentDecision['invoice_id'] ?? null)===(int)$invoice['id']
            && ($paymentDecision['received'] ?? null)==='0.00'
            && self::isUnpaidInvoice($check);
        $basis=self::inspect($db,$invoice,$check,$amountDecision,$month,$choice,$issueWithoutPayment);
        if ($choice!==null && !isset($basis['reason']) && $basis['amount']!==($paymentDecision['amount'] ?? null)) {
            return ['amount'=>$basis['amount'],'reason'=>'Сумма изменилась. Выберите сумму выпуска заново.'];
        }
        return $basis;
    }

    /** Both 1C originals stay independently verifiable. Only the main ERP invoice owns the UPD. */
    private static function withSupplement(PDO $db,array $invoice,array $check,array $base,string $month): array
    {
        $charge=$check['rent_supplement'];
        $extra=array_values(array_filter($check['bills'],static fn(array $bill): bool=>$bill['invoice_id']===null));
        if (count($check['bills'])!==2 || count($extra)!==1 || $charge['month']!==$month
            || $charge['invoice_id']!==(int)$invoice['id'] || $charge['base_hash']!==$base['archive_sha256']
            || $charge['base_ref']!==$base['ref'] || $charge['base_amount']!==$base['amount']
            || $extra[0]['reference']!==$charge['reference'] || $extra[0]['amount']!==$charge['amount']
            || empty($extra[0]['bank_confirmed']) || $extra[0]['paid_from_1c']!==$charge['amount']
            || empty($check['matched']) || $check['billed']!==RentSupplement::charge($base['amount'],$charge)) {
            throw new DomainException('Проверьте оба счёта аренды и оплату доплаты по ДС.');
        }
        $supplement=self::archive($db,self::supplementInvoice($charge),$extra[0]+['archive_hash'=>$charge['archive_hash']],$month);
        return self::combine($base,$supplement,$charge);
    }

    private static function supplementInvoice(array $charge): array
    {
        return ['id'=>null,'number'=>$charge['number'],'issued'=>$charge['issued'],'amount'=>$charge['amount']];
    }

    private static function combine(array $base,array $supplement,array $charge): array
    {
        foreach (['party','contract','month','includesTax'] as $field) {
            if ($base[$field]!==$supplement[$field]) throw new DomainException('Реквизиты счетов по ДС расходятся.');
        }
        if ($base['ref']===$supplement['ref'] || count($supplement['lines'])!==1
            || $supplement['amount']!==$charge['amount'] || $base['amount']!==$charge['base_amount']
            || !str_contains($supplement['lines'][0]['description'],$charge['agreement'])) {
            throw new DomainException('Оригинал доплаты изменился. Сверьте строки ДС.');
        }
        $base['amount']=RentSupplement::charge($base['amount'],$charge);
        $base['tax']=bcadd($base['tax'],$supplement['tax'],2);
        $base['lines'][]=$supplement['lines'][0]+['invoice_ref'=>$supplement['ref']];
        $base['rent_supplement']=$charge;
        return $base;
    }

    public static function assertInvoiceUnchanged(array $source,array $basis,array $invoice,string $month,?array $additionalSource=null): void
    {
        $fresh=self::fromInvoice($source,$basis['ref'],$invoice,
            ['reference'=>$basis['ref'],'invoice_id'=>$invoice['id'],
                'amount'=>$basis['rent_supplement']['base_amount'] ?? $basis['erp_amount']['original'] ?? $basis['billed_amount'] ?? $basis['amount']],$month);
        if (isset($basis['rent_supplement'])) {
            $charge=$basis['rent_supplement'];
            if (!$additionalSource || ($additionalSource['ВалютаДокумента_Key'] ?? null)!==($source['ВалютаДокумента_Key'] ?? null)) {
                throw new RuntimeException('Сверьте валюту обоих счетов по ДС в 1С.',409);
            }
            $extra=self::fromInvoice($additionalSource,$charge['reference'],self::supplementInvoice($charge),
                ['reference'=>$charge['reference'],'invoice_id'=>null,'amount'=>$charge['amount']],$month);
            $fresh=self::combine($fresh,$extra,$charge);
        }
        if (isset($basis['erp_amount'])) {
            $fresh=self::onErpAmount($fresh,$basis['amount'],$basis['erp_amount']['reduction']);
        } elseif (isset($basis['billed_amount'])) {
            $fresh=self::onPayment($fresh,$basis['amount']);
        }
        // The invoice confirms its own lines. The worker has already verified the bank allocation separately.
        if (Importer::canonicalJson($fresh)!==Importer::canonicalJson(array_diff_key($basis,
            ['archive_sha256'=>true,'received_amount'=>true]))) {
            throw new RuntimeException('Счёт в 1С изменился после сверки ERP.',409);
        }
    }

    public static function comparison(array $check,array $decision,bool $withShortfall=false,bool $issueWithoutPayment=false): ?string
    {
        if (isset($check['supplement'])) {
            return 'Сверьте начисление по ДС. Выпуск по одному основному счёту пропустит доплату.';
        }
        if (empty($check['all_linked']) || empty($check['bills'])) {
            return 'Свяжите все счета по договору за месяц с оригиналами 1С.';
        }
        if (!empty($check['payment_purpose_issue'])) return UpdPaymentPurpose::ISSUE;
        if ($withShortfall && UpdAmountDecision::shortfall($check)===null) {
            return 'Подтвердите частичную оплату по выписке 1С.';
        }
        $unpaid=$issueWithoutPayment && self::isUnpaidInvoice($check);
        if (!$withShortfall && !$unpaid && (empty($check['bank_confirmed']) || UpdAmountDecision::paymentIssue($check)!==null)) {
            return 'Подтвердите полную оплату по выписке 1С.';
        }
        if (!empty($check['matched']) || (($withShortfall || $unpaid) && $check['calculated']===$check['billed'])) return null;
        $billed = UpdEvidence::money($check['billed'] ?? null);
        if ($billed !== null && bccomp($billed, '0', 2) > 0
            && ($decision['source'] ?? null) === 'onec' && ($decision['amount'] ?? null) === $billed) {
            return null;
        }
        $calculated=UpdEvidence::money($check['calculated'] ?? null);
        if (!$withShortfall && $calculated!==null && bccomp($calculated,'0',2)>0 && count($check['bills'])===1
            && ($decision['source'] ?? null)==='erp' && ($decision['amount'] ?? null)===$calculated) {
            return null;
        }
        return 'Согласуйте сумму выпуска со строками выставленных счетов 1С.';
    }

    public static function isUnpaidInvoice(array $check): bool
    {
        return ($check['received'] ?? null)==='0.00' && !empty($check['all_linked']) && count($check['bills'] ?? [])===1;
    }

    private static function onErpAmount(array $basis,string $amount,?array $reduction): array
    {
        $original=$basis['amount'];
        if ($reduction!==null) {
            $basis=RentReturnAdjustment::applyToBasis($basis,$reduction);
            if ($basis['amount']!==$amount) throw new DomainException('Принятая сумма ERP расходится с перерасчётом по ДС.');
        } elseif (count($basis['lines'])===1) {
            $line=self::atGross($basis['lines'][0],$amount,$basis['includesTax']);
            $basis=array_replace($basis,['amount'=>$amount,'tax'=>$line['tax'],'lines'=>[$line]]);
        } else {
            throw new DomainException('Сверьте разбивку принятой суммы ERP по строкам счёта.');
        }
        return $basis+['erp_amount'=>compact('original','reduction')];
    }

    public static function onPayment(array $basis,string $amount): array
    {
        $original=$basis['amount'];
        if (bccomp($amount,'0',2)<=0 || bccomp($amount,$original,2)>=0) {
            throw new DomainException('Сумма оплаты должна быть больше нуля и меньше суммы счёта.');
        }
        $referenceTotal='0.00';
        $releasedTotal='0.00';
        $taxTotal='0.00';
        foreach ($basis['lines'] as &$line) {
            $referenceTotal=bcadd($referenceTotal,$line['gross'],2);
            $boundary=bcadd(bcdiv(bcmul($referenceTotal,$amount,4),$original,8),'0.005',2);
            $line=self::atGross($line,bcsub($boundary,$releasedTotal,2),$basis['includesTax']);
            $releasedTotal=$boundary;
            $taxTotal=bcadd($taxTotal,$line['tax'],2);
        }
        unset($line);
        if ($referenceTotal!==$original || $releasedTotal!==$amount) {
            throw new DomainException('Суммы строк счёта расходятся с итогом УПД.');
        }
        return array_replace($basis,['billed_amount'=>$original,'amount'=>$amount,'tax'=>$taxTotal]);
    }

    private static function atGross(array $line,string $gross,bool $includesTax): array
    {
        $tax=bcadd(bcdiv(bcmul($gross,'5',2),'105',8),'0.005',2);
        $net=bcsub($gross,$tax,2);
        if (bccomp($net,'0',2)<=0) throw new DomainException('Уточните разбивку суммы выпуска по строкам счёта.');
        $priceBase=$includesTax ? $gross : $net;
        $price=bcadd(bcdiv($priceBase,$line['quantity'],9),'0.000000005',8);
        if (bcadd(bcmul($price,$line['quantity'],8),'0.005',2)!==$priceBase) {
            throw new DomainException('Сверьте количество и цену строки для согласованной суммы выпуска.');
        }
        return array_replace($line,compact('gross','tax','net','price'));
    }

    public static function archive(PDO $db, array $invoice, array $bill, string $month): array
    {
        $ref = OnecMapping::guid($bill['reference'] ?? null);
        $query = $db->prepare("SELECT number,amount,document_date,raw_path,raw_sha256 FROM external_documents
            WHERE provider=? AND account_id='invoices' AND source_id=?");
        $query->execute([YakovlevImport::PROVIDER, 'invoices:'.$ref]);
        $original = $query->fetch();
        if (!$original || $query->fetch() || !MonthlyInvoiceArchive::matchesInvoice($original, $invoice)) {
            throw new DomainException('Сохранённый оригинал расходится с карточкой счёта ERP.');
        }

        try {
            $source = Support::decode(Config::store()->read($original['raw_path'], $original['raw_sha256']));
        } catch (RuntimeException $error) {
            if (!in_array($error->getMessage(), ['PRIVATE_FILE_MISSING', 'PRIVATE_FILE_CORRUPT'], true)) throw $error;
            throw new DomainException('Оригинал счёта 1С недоступен или повреждён.', previous:$error);
        }
        $record = $source['fields']['record'] ?? [];
        $basis = self::fromInvoice($record, $ref, $invoice, $bill, $month);
        if (isset($bill['archive_hash']) && $bill['archive_hash']!==$original['raw_sha256']) {
            throw new DomainException('Оригинал доплаты изменился.');
        }
        return $basis + ['archive_sha256'=>$original['raw_sha256']];
    }

    public static function fromInvoice(array $record, string $ref, array $invoice, array $bill, string $month): array
    {
        if (($record['Ref_Key'] ?? null) !== $ref || ($record['Организация_Key'] ?? null) !== OnecMapping::ORGANIZATION
            || ($record['Posted'] ?? null) !== true || ($record['DeletionMark'] ?? null) !== false
            || ($record['Number'] ?? null) !== $invoice['number'] || substr($record['Date'] ?? '', 0, 10) !== $invoice['issued']
            || (int)($bill['invoice_id'] ?? 0) !== (int)$invoice['id'] || ($bill['reference'] ?? null) !== $ref
            || self::cents($record['СуммаДокумента'] ?? null) !== UpdEvidence::money($invoice['amount'] ?? null)) {
            throw new DomainException('Сверьте номер, дату, сумму и проведение счёта в 1С.');
        }
        $eligible = PhysicalRentScope::lines($record);
        try {
            $periods = MonthlyRentReconciliation::sourceMonths($record, $invoice['amount'], $invoice['issued'], $eligible);
        } catch (DomainException $error) {
            throw new DomainException('Сверьте разбивку оригинала счёта по месяцам и итог с НДС.', previous:$error);
        }
        $amount = $periods[$month] ?? null;
        if ($amount === null || $amount !== UpdEvidence::money($bill['amount'] ?? null) || bccomp($amount, '0', 2) <= 0) {
            throw new DomainException('Сумма аренды за месяц в оригинале счёта расходится со сверкой.');
        }

        $includesTax = $record['СуммаВключаетНДС'];
        $lines = [];
        foreach ($eligible as $line) {
            $description = trim((string)$line['Содержание']);
            if (YakovlevInvoiceCoverage::period($description, $invoice['issued'])[0] !== $month) continue;
            if (($line['СтавкаНДС'] ?? null) !== 'НДС5') {
                throw new DomainException('Сверьте ставку НДС в строке аренды с оригиналом счёта.');
            }
            $tax = self::cents($line['СуммаНДС'] ?? null);
            $sum = self::cents($line['Сумма'] ?? null);
            $net = $includesTax ? bcsub($sum, $tax, 2) : $sum;
            $quantity = Support::money($line['Количество'] ?? null);
            $price = Support::money($line['Цена'] ?? null);
            if ($quantity === null || bccomp($quantity, '0', 8) <= 0 || $price === null
                || bccomp($price, '0', 8) <= 0 || bccomp($net, '0', 2) <= 0) {
                throw new DomainException('Сверьте количество, цену и суммы в строках счёта 1С.');
            }
            $lines[] = [
                'description'=>$description, 'item'=>OnecMapping::guid($line['Номенклатура'] ?? null),
                'quantity'=>$quantity, 'price'=>$price, 'net'=>$net, 'tax'=>$tax, 'gross'=>bcadd($net, $tax, 2),
            ];
        }
        $tax = array_reduce($lines, static fn(string $sum, array $line): string=>bcadd($sum, $line['tax'], 2), '0.00');
        $party = OnecMapping::guid($record['Контрагент_Key'] ?? null);
        $contract = OnecMapping::guid($record['ДоговорКонтрагента_Key'] ?? null);
        return compact('ref','party','contract','month','amount','tax','lines','includesTax');
    }

    private static function cents(mixed $amount): string
    {
        try {
            return YakovlevRentalSync::cents($amount, true);
        } catch (DomainException $error) {
            throw new DomainException('В оригинале счёта нет точной суммы строки или НДС.', previous:$error);
        }
    }
}
