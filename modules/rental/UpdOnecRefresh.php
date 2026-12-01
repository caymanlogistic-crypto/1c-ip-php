<?php
declare(strict_types=1);

namespace Modules\Rental;

use App\{Auth, DB};
use DateTimeImmutable;
use Modules\Integrations\{Config, YakovlevImport, YakovlevTestProgress};
use RuntimeException;

final class UpdOnecRefresh
{
    public const ACTION='upd.refresh-onec';

    public static function run(string $month,mixed $key,?YakovlevTestProgress $progress=null): int
    {
        RegularInvoice::requireAccess(2);
        if (!UpdAmountDecision::canDecide()) throw new RuntimeException('Обновление данных УПД недоступно.',403);
        $actor=(int)Auth::user()['id'];
        $step=static fn(string $label,callable $work): mixed => $progress ? $progress->measure($label,$work) : $work();
        if (!is_string($key) || !preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/D',$key))
            throw new RuntimeException('Откройте реестр заново и повторите обновление.',422);
        $db=DB::pdo();
        if (!YakovlevRentalSync::settings($db,manual:true)) {
            throw new RuntimeException('Загрузка счетов и оплат в ERP не настроена.',409);
        }
        $lock='ipphp:onec-yakovlev-upd-refresh';
        $acquire=$db->prepare('SELECT GET_LOCK(?,0)');
        $acquire->execute([$lock]);
        if ((int)$acquire->fetchColumn()!==1) throw new RuntimeException('Обновление данных уже выполняется.',409);
        try {
            $today=new DateTimeImmutable('today');
            $start=(new DateTimeImmutable($month.'-01'))->modify('-1 month');
            foreach (UpdRegister::invoices($db,$month) as $invoice) {
                if ($invoice['issued']) $start=min($start,new DateTimeImmutable($invoice['issued']));
            }
            if ($start>$today) throw new RuntimeException('За выбранный месяц ещё нет доступного периода загрузки.',422);
            $store=Config::store();
            $import=new YakovlevImport($db,$store);
            $accounting=new YakovlevRentalSync($db,$store);
            $review=0;
            for ($cursor=$start;$cursor<=$today;$cursor=$end->modify('+1 day')) {
                $end=min($today,$cursor->modify('+89 days'));
                $from=$cursor->format('Y-m-d');
                $until=$end->format('Y-m-d');
                $period=Documents::dateText($from).' — '.Documents::dateText($until);
                $runs=[];
                foreach (['invoices'=>['Загрузка счетов','счета'],'bank'=>['Загрузка выписки','банковские выписки']] as $tab=>[$label,$object]) {
                    $runs[$tab]=$step($label.' из 1С · '.$period,static function() use($import,$tab,$from,$until,$actor,$key,$object): string {
                        try {
                            $run=$import->import($tab,$from,$until,$actor,$key.':'.$tab.':'.$from,updRefresh:true);
                            if ($run['status']!=='success') throw new RuntimeException('IMPORT_NOT_COMPLETED');
                            return $run['id'];
                        } catch (\Exception $error) {
                            if ($error instanceof \PDOException) throw $error;
                            $message=YakovlevImport::safeCode($error)==='IMPORT_BUSY'
                                ? 'Подключение 1С занято другой загрузкой. Повторите обновление позже.'
                                : 'Не удалось обновить '.$object.' из 1С. Проверьте журнал загрузок.';
                            throw new RuntimeException($message,409,previous:$error);
                        }
                    });
                }
                $review+=$step('Сверка счетов и оплат в ERP · '.$period,static function() use($accounting,$runs,$from,$until,$actor): int {
                    $result=$accounting->afterLoads($runs['invoices'],$runs['bank'],$from,$until,refreshActor:$actor);
                    if ($result['state']!=='complete') throw new RuntimeException('Архив 1С загружен. Сверка в ERP недоступна.',409);
                    return $result['review'];
                });
            }
            return $review;
        } finally {
            $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
        }
    }
}
