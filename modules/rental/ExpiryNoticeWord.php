<?php
declare(strict_types=1);

namespace Modules\Rental;

use PDO;
use RuntimeException;

final class ExpiryNoticeWord
{
    public const DIRECTOR_TITLE='Генеральному директору';

    private const TEMPLATES=[
        'D26'=>['expiry-d26.docx','d67660ccebb6e6378c56838b1dd229908b34a1d9d27e78031ae472296001ec43'],
        'D27'=>['expiry-d27.docx','61c7c3b66667b11f6eafd038ccfb28aeebca4f540ae04d44ef010d429151e18c'],
    ];

    public static function build(PDO $db,array $offer,string $target): void
    {
        [$name,$sha]=self::TEMPLATES[$offer['template']] ?? throw new RuntimeException('Неизвестный шаблон уведомления.',422);
        $path=__DIR__.'/templates/'.$name;
        if (!is_file($path) || !hash_equals($sha,hash_file('sha256',$path))) {
            throw new RuntimeException('Исходник уведомления изменился.',409);
        }
        $sender=$db->query('SELECT vat,ogrnip FROM organization WHERE id=1')->fetch() ?: [];
        $vat=$offer['vat'] ?? $sender['vat'] ?? null;
        $vat=$vat===null?'':rtrim(rtrim(bcadd((string)$vat,'0',4),'0'),'.');
        $reference=match ($vat) {
            '5','7'=>'п. 8 ст. 164 НК',
            '22'=>'п. 3 ст. 164 НК',
            default=>'',
        };
        $values=array_intersect_key($offer,array_flip(DocxTemplate::fields($path)));
        $values['landlord']=preg_replace('/^ИП\s+/u','Индивидуальный предприниматель ',$offer['landlord']);
        $ids=trim($offer['landlord_ids'] ?? '');
        if (!empty($sender['ogrnip']) && !str_contains($ids,'ОГРНИП')) $ids=trim('ОГРНИП '.$sender['ogrnip'].' '.$ids);
        $values['landlord_ids']=$ids;
        $values['party']=$offer['party_document_name'] ?? $offer['party'];
        // The channel recipient is retained for delivery, but the letter uses the party and its confirmed signer.
        $values['recipient_name']=$offer['recipient_name'] ?? '';
        $indexed=$offer['template']==='D27';
        foreach (['notice_date','contract_date'] as $field) {
            $values[$field]=Documents::dateText($offer[$field]);
            if ($indexed) $values[$field].=' г.';
        }
        foreach (['old_end','new_start','new_end','response_due'] as $field) {
            $values[$field]=$indexed ? WordGenerationData::dateWords($offer[$field]) : Documents::dateText($offer[$field]);
        }
        $vatClause=$reference==='' ? '' : ' (в т. ч. НДС '.$vat.' % ('.$reference.'))';
        // The approved letter prints these clauses in full. Saved review notes stay in the notice record.
        $values=array_replace($values,[
            'renewal_basis'=>'В соответствии с п. 2.3 указанного Договора, Арендатор обладает преимущественным правом на заключение договора аренды на новый срок на условиях, соответствующих сложившейся рыночной ситуации.',
            'notice_basis'=>'Пунктом '.($offer['notice_clause']??ExpiryNotice::DEFAULT_CLAUSE).'. Договора установлено, что за месяц до истечения срока действия Договора Арендатор обязан письменно уведомить Арендодателя о желании заключить Договор на новый срок, в случае наличия такого желания.',
            'utilities_terms'=>'Порядок оплаты коммунальных и эксплуатационных услуг: пропорционально занимаемой площади Помещения, оплата коммунальных платежей в размере, указанном в Счете Арендодателя'.$vatClause.', в срок, не позднее 5 (пяти) банковских дней с момента их получения.',
            'index_terms'=>'Индексация арендной платы не чаще одного раза в год, и не более чем на 10 (десять) %, установленной за предыдущий период.',
        ]);
        $title=trim($values['recipient_title'] ?? '');
        if (!$indexed) {
            $values['recipient_title']=$title==='' ? 'Руководителю' : $title;
            $values['unchanged_terms']='Размер постоянной арендной платы и обеспечительного платежа остаются без изменения.';
        } else {
            $values['recipient_title']=self::indexedRecipientTitle($title);
            $values['new_amount']=self::amount($offer['new_amount'],$vat,$reference);
            $payment=self::term($offer['payment_terms'] ?? '');
            $values['payment_terms']=$payment===''
                ? 'Порядок оплаты: Арендная плата вносится ежемесячно, не позднее 25-го числа текущего месяца за следующий месяц.'
                : self::labelled('Порядок оплаты',$payment);
            $amount=$offer['security_amount'] ?? null;
            $security=$amount===null ? self::term($offer['security_terms'] ?? '') : self::amount($amount,$vat,$reference);
            $values['security_terms']=self::labelled('Обеспечительный платеж',
                $security==='' ? 'размер будет указан в проекте нового договора' : $security);
        }
        DocxTemplate::build($path,$values,'expiry',$target,[
            'landlord','number','notice_date','party','contract_number','contract_date','old_end','new_start','new_end','response_due','signer',
        ]);
    }

    public static function indexedRecipientTitle(string $title): string
    {
        $title=trim($title);
        return match (mb_strtolower($title)) {
            '', 'руководитель', 'руководителю', 'генеральный директор', 'генеральному директору'=>self::DIRECTOR_TITLE,
            default=>$title,
        };
    }

    private static function term(string $value): string
    {
        $value=trim($value);
        return preg_match('/^в\s+(?:новом\s+)?договоре(?:\s+аренды)?\.?$/iu',$value)?'':$value;
    }

    private static function labelled(string $label,string $value): string
    {
        return str_starts_with(mb_strtolower($value),mb_strtolower($label))
            ? $value
            : $label.': '.rtrim($value,'.').'.';
    }

    private static function amount(string $gross,string $vat,string $reference): string
    {
        if ($reference==='' || bccomp($gross,'0',2)===0) return Documents::amountText($gross).' руб.';
        $split=WordGenerationData::moneyFields($gross,$vat,'amount');
        return explode(',',Documents::amountText($split['amount_net']))[0].' ('.$split['amount_net_words'].') руб. '
            .$split['amount_net_kopecks'].' коп., кроме того НДС по ставке '.$vat.'% в размере '.$split['amount_vat'].' руб. ('.$reference.')';
    }
}
