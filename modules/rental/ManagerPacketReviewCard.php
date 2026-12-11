<?php
declare(strict_types=1);
namespace Modules\Rental;

use App\{Auth, BillableTerms, DB, Http, View};
use RuntimeException;

final class ManagerPacketReviewCard
{
    public static function option(): string
    {
        return '<label class="registry-ui-checkbox"><input type="checkbox" name="review_by_manager" value="1">'
            .'<span>Сначала направить менеджеру на проверку</span></label>';
    }

    public static function render(string $kind,array $record,bool $return=false): string
    {
        $db=DB::pdo();
        $id=(int)$record['id'];
        $user=Auth::user();
        $can=ManagerPacketReview::can($user);
        if ($return && !$can) throw new RuntimeException('Действие доступно менеджеру.',403);
        if (!ManagerPacketReview::pending($record)) throw new RuntimeException('Документ уже на другом этапе согласования.',409);
        $title=($kind==='contract'?'Договор №':'Допсоглашение №').$record['number'];
        $form='manager-packet-'.($return?'return':'review').'-'.$kind.'-'.$id;
        $hidden=PremisesActsCard::hidden('_csrf',Http::csrf())
            .PremisesActsCard::hidden('id',$id)
            .PremisesActsCard::hidden('version',$record['version'])
            .PremisesActsCard::hidden('command_key',bin2hex(random_bytes(16)));
        if ($return) {
            $body='<form id="'.$form.'" class="registry-ui-form-section" method="post" action="/rental/action">'
                .$hidden.PremisesActsCard::hidden('action',$kind.'.manager-return')
                .'<label class="field"><span class="field-label">Замечание для юриста</span>'
                .'<textarea class="field-input" name="reason" rows="3" maxlength="1000" required></textarea></label></form>';
            $actions='<button type="submit" form="'.$form.'" class="btn btn-danger">Вернуть юристу</button>';
            return RentalUI::modal($title.' · вернуть юристу',$body,$actions,'approvals',closeLabel:'Вернуться',confirmation:true);
        }
        $terms=$kind==='document'?BillableTerms::forDocument($db,$id):BillableTerms::forContract($db,$id);
        $lease=$kind==='document'?Service::get($db,'contracts',(int)$record['contract_id']):$record;
        $party=Service::get($db,'parties',(int)$lease['party_id']);
        $dates=RentalUI::pairs([
            ['Контрагент',$party['name']],
            ['Дата документа',RegistryState::date($record['document_date'])],
            ['Период аренды',RegistryState::date($record['start_date']).' — '.RegistryState::date($record['end_date'])],
            ...($kind==='document'?[['Действуют с',RegistryState::date($record['effective_date'])]]:[]),
        ]);
        $body=RentalUI::notice().RentalUI::reviewSection('Условия аренды',$dates.RentalUI::reviewTermsTable($terms,$record['amount']));
        try {
            $packet=ManagerPacketReview::packet($db,$kind,$record);
        } catch (RuntimeException $error) {
            if ($error instanceof \PDOException) throw $error;
            $body.=RentalUI::alert('Комплект нужно проверить заново',$error->getMessage(),'warning');
            $packet=null;
        }
        if ($packet!==null) {
            $links='';
            foreach ($packet['files'] as $file) {
                $links.='<p class="registry-ui-modal-text">'.Controller::link('/rental/download?id='.$file['id'],$file['filename']).'</p>';
            }
            $body.=RentalUI::reviewSection('Редакция юриста',$links);
        }
        $actions='';
        if ($can) {
            $route=$kind==='document'?'/rental/addendum-action':'/rental/action-form';
            $actions=RentalUI::button('Вернуть юристу',$route.'?id='.$id.'&action='.$kind.'.manager-return',danger:true);
            if ($packet!==null) {
                $body.='<form id="'.$form.'" method="post" action="/rental/action">'
                    .$hidden.PremisesActsCard::hidden('action',$kind.'.manager-review')
                    .PremisesActsCard::hidden('approval_file_id',$packet['primary']['id'])
                    .'<label class="registry-ui-checkbox"><input type="checkbox" name="review_confirmed" value="1" required>'
                    .'<span>Проверил данные по аренде и редакцию юриста</span></label></form>';
                $actions.='<button type="submit" form="'.$form.'" class="btn btn-primary">Передать бухгалтеру</button>';
            }
        }
        return RentalUI::modal($title.' · проверка менеджером',$body,$actions,'approvals',wide:true);
    }
}
