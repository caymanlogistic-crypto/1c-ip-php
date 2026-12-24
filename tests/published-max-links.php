<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Integrations\{ContractWorkflowReceiver, ContractWorkflowRelay, CurrentContractMaxProof, PublishedSiteLinks, ServerFeedbackTicketMax};
use Modules\Rental\{InitialInvoice, OnecRequest};

function verifyLinks(bool $condition, string $test): void
{
    if (!$condition) throw new RuntimeException($test);
}

$event = ['contract_id'=>17, 'contract_number'=>'17', 'entity_kind'=>'contract', 'action'=>OnecRequest::SUBMIT,
    'actor_id'=>21, 'actor_name'=>'Тестовый менеджер', 'actor_role'=>'manager',
    'staff_handoff'=>['task'=>'Проверьте заявку', 'targets'=>[]]];

putenv('APP_STAND=ui');
putenv('IPPHP_PUBLIC_ORIGIN');
$ticket = ServerFeedbackTicketMax::text(42);
verifyLinks(str_contains($ticket, PublishedSiteLinks::DEFAULT_ORIGIN), 'Ticket link preserves the default site');
verifyLinks(str_ends_with(CurrentContractMaxProof::staffValues($event)['text'],
    PublishedSiteLinks::DEFAULT_ORIGIN.OnecRequest::route(17)), '1C request keeps the default link');
$signedLink = ContractWorkflowRelay::contractLink(17);

putenv('IPPHP_PUBLIC_ORIGIN=https://ERP.example.invalid:443/');
$origin = 'https://erp.example.invalid';
verifyLinks(PublishedSiteLinks::contract(17) === $origin.'/rental/contract?id=17', 'Contract link uses the configured origin');
verifyLinks(ServerFeedbackTicketMax::text(42) === str_replace(PublishedSiteLinks::DEFAULT_ORIGIN, $origin, $ticket),
    'Ticket notification changes only the link origin');
verifyLinks(str_ends_with(CurrentContractMaxProof::staffValues($event)['text'], $origin.OnecRequest::route(17)),
    '1C request link uses the configured origin');
verifyLinks(ContractWorkflowRelay::contractLink(17) === $signedLink, 'Existing signed relay payload link is unchanged');

$now = time();
$scope = ['key'=>str_repeat('x',32), 'source'=>'fixture', 'source_epoch'=>'test-epoch', 'event_floor'=>1,
    'valid_from'=>$now-1, 'expires_at'=>$now+10, 'actor_map'=>[21=>21], 'contract_ids'=>[17], 'future_after'=>0,
    'catalog_versions'=>['firstInvoice'=>1]];
$plan = ['source'=>'fixture', 'epoch'=>'test-epoch', 'event_id'=>2, 'recorded_at'=>$now, 'contract_id'=>17,
    'actor_id'=>21, 'action'=>InitialInvoice::ISSUE, 'kind'=>'firstInvoice', 'version'=>1,
    'values'=>['number'=>'17', 'party'=>'Фикстура', 'contractStart'=>'', 'contractEnd'=>'', 'contractObjectLines'=>'[]',
        'invoiceSummary'=>'Счёт 1', 'actor'=>'Сотрудник', 'recordUrl'=>$signedLink]];
$body = json_encode($plan, JSON_THROW_ON_ERROR);
verifyLinks(ContractWorkflowRelay::verify($body,(string)$now,ContractWorkflowRelay::signature($body,$now,$scope['key']),$scope,$now)
    === $plan, 'Receiver continues accepting the existing signed payload');

$template = file_get_contents(APP_ROOT.'/modules/integrations/defaults/first-invoice-max.json');
$fields = json_decode($template, true, flags: JSON_THROW_ON_ERROR);
$catalog = ['version'=>1, 'source_key'=>'firstInvoice', 'format'=>$fields['format'], 'body_text'=>$fields['body'],
    'source_sha256'=>hash('sha256',$template), 'recipients_policy'=>$fields['recipientsPolicy'],
    'attachment_policy'=>$fields['attachmentPolicy']];
$db = new class($catalog) extends PDO {
    public function __construct(private array $catalog) {}
    public function prepare(string $query, array $options=[]): PDOStatement|false
    {
        return new class($this->catalog) extends PDOStatement {
            public function __construct(private array $catalog) {}
            public function execute(?array $params=null): bool { return true; }
            public function fetch(int $mode=PDO::FETCH_DEFAULT, int $cursorOrientation=PDO::FETCH_ORI_NEXT,
                int $cursorOffset=0): mixed { return $this->catalog; }
        };
    }
};
$receiver = new ContractWorkflowReceiver($db);
$message = new ReflectionMethod($receiver, 'message');
$currentText = $message->invoke($receiver, $scope, $plan);
$originalText = $message->invoke($receiver, $scope, $plan, false);
verifyLinks(str_contains($originalText, $signedLink)
    && $currentText === str_replace($signedLink, $origin.'/rental/contract?id=17', $originalText),
    'Receiver can update the published link while retaining original text for previous attempts');

foreach (['http://erp.example.invalid','https://user@erp.example.invalid','https://erp.example.invalid/admin',
          'https://erp.example.invalid?query','https://erp.example.invalid#fragment','https://erp.example.invalid:65536',
          'https://1234'] as $invalid) {
    putenv('IPPHP_PUBLIC_ORIGIN='.$invalid);
    try {
        PublishedSiteLinks::origin();
        throw new LogicException('Invalid origin was accepted');
    } catch (RuntimeException $error) {
        verifyLinks($error->getMessage()==='IPPHP_PUBLIC_ORIGIN_INVALID', 'Unexpected refusal');
    }
}
echo "Published MAX links and signed relay compatibility OK\n";
