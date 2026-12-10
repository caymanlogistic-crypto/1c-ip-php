<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

use Modules\Rental\{FrozenPacketWire, PacketInvoiceSelection};

function assertSelection(bool $ok, string $message): void
{
    if (!$ok) throw new LogicException($message);
}

function rejectSelection(callable $run): void
{
    try {
        $run();
    } catch (RuntimeException $error) {
        assertSelection($error->getCode() === 409, 'Expected a conflict');
        return;
    }
    throw new LogicException('A stale or invalid selection was accepted');
}

$sha = str_repeat('a',64);
$packet = [
    'b_packet'=>['sha256'=>$sha], 'file'=>['id'=>'document'],
    'invoice_ids'=>[31, 32, 33], 'invoices'=>[['id'=>31], ['id'=>32], ['id'=>33]],
];
$input = ['send_packet_sha'=>$sha];
$all = PacketInvoiceSelection::forCommand($packet, $input+['send_invoice_ids'=>['33', '32', '31']]);
assertSelection($all === $packet, 'The full selection keeps the original B packet');
$some = PacketInvoiceSelection::forCommand($packet, $input+['send_invoice_ids'=>['33', '31']]);
assertSelection($some['invoice_ids'] === [31, 33] && array_column($some['invoices'],'id') === [31, 33]
    && $some['b_packet'] === $packet['b_packet'] && $some['file'] === $packet['file'], 'The wire contains only approved choices in approval order');
$docOnly = PacketInvoiceSelection::forCommand($packet, $input);
assertSelection($docOnly['invoice_ids'] === [] && $docOnly['invoices'] === [] && $docOnly['invoice_selection'], 'Unchecked invoices leave a document-only selection');
assertSelection(PacketInvoiceSelection::forStored($packet,$some) === $some, 'The worker replays the frozen selection exactly');
assertSelection(PacketInvoiceSelection::forStored($packet,['invoice_ids'=>[31,32,33]]) === $packet, 'Legacy outgoing packets keep their approved membership');

foreach ([[], ['send_packet_sha'=>str_repeat('b',64)]] as $bad) {
    rejectSelection(fn()=>PacketInvoiceSelection::forCommand($packet,$bad));
}
foreach ([31, ['31', '31'], ['99'], ['31'=>31], [[31]], ['18446744073709551631']] as $bad) {
    rejectSelection(fn()=>PacketInvoiceSelection::forCommand($packet,$input+['send_invoice_ids'=>$bad]));
}
foreach ([['invoice_ids'=>[31]], ['invoice_ids'=>[33,31],'invoice_selection'=>true],
    ['invoice_ids'=>[31,32,33],'invoice_selection'=>true]] as $bad) {
    rejectSelection(fn()=>PacketInvoiceSelection::forStored($packet,$bad));
}

$wire = array_fill_keys(['recipients','attachments','catalog_binding','catalog_values','recipient_context','packet_record',
    'actor_context','b_binding','legal_file','invoice_ids','invoice_versions'],[])
    +['policy'=>'rental-approved-addendum-packet-v1','subject'=>'Документы','text'=>'Пакет','contract_number'=>'35'];
$selectedWire = $wire + ['invoice_selection'=>true];
assertSelection(FrozenPacketWire::digest($wire) !== FrozenPacketWire::digest($selectedWire)
    && FrozenPacketWire::digest($selectedWire) === FrozenPacketWire::digest($selectedWire+['delivery_order'=>2]), 'The selected scope is part of the frozen wire and survives retries');

echo "PASS: exact selection, document only, unchanged legacy packets, stale or invalid choices, and frozen retry scope.\n";
