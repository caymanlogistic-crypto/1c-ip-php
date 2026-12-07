<?php
declare(strict_types=1);

namespace App;

final class FeedbackTicketWorkflow
{
    public const GROUPS = [
        'triage' => ['К разбору', ['new', 'answered', 'rework']],
        'work' => ['В работе', ['in_progress']],
        'reply' => ['Ждём ответ', ['awaiting_reply']],
        'review' => ['Ждём подтверждения', ['review']],
        'closed' => ['Закрытые', ['closed', 'accepted']],
    ];

    public const ACTIONS = [
        'take' => ['admin'=>true, 'from'=>['new','answered','rework'], 'to'=>'in_progress',
            'label'=>'Взять в работу', 'event'=>'Взято в работу'],
        'ask' => ['admin'=>true, 'from'=>['new','in_progress','answered','rework'], 'to'=>'awaiting_reply',
            'label'=>'Написать вопрос', 'event'=>'Уточняющий вопрос', 'prompt'=>'Что нужно уточнить?',
            'submitLabel'=>'Отправить вопрос'],
        'resume' => ['admin'=>true, 'from'=>['awaiting_reply'], 'to'=>'in_progress',
            'label'=>'Вернуть в работу', 'event'=>'Уточнение отозвано. Возвращено в работу'],
        'reply' => ['admin'=>false, 'from'=>['awaiting_reply'], 'to'=>'answered',
            'label'=>'Написать ответ', 'event'=>'Ответ на уточнение', 'prompt'=>'Ваш ответ',
            'submitLabel'=>'Отправить ответ'],
        'deliver' => ['admin'=>true, 'from'=>['in_progress','answered','rework'], 'to'=>'review',
            'label'=>'Запросить подтверждение с сообщением', 'event'=>'Запрошено подтверждение',
            'prompt'=>'Что сделано и где проверить?', 'submitLabel'=>'Отправить на подтверждение'],
        'accept' => ['admin'=>false, 'from'=>['review'], 'to'=>'accepted',
            'label'=>'Подтвердить выполнение', 'event'=>'Выполнение подтверждено'],
        'return' => ['admin'=>false, 'from'=>['review'], 'to'=>'rework',
            'label'=>'Написать замечания', 'event'=>'Запрошена доработка', 'prompt'=>'Что нужно доработать?',
            'submitLabel'=>'Отправить на доработку'],
        'close' => ['admin'=>true, 'from'=>['new','in_progress','awaiting_reply','answered','review','rework'], 'to'=>'closed',
            'label'=>'Закрыть с ответом или без', 'event'=>'Закрыто администратором',
            'prompt'=>'Сообщение автору (необязательно)', 'messageOptional'=>true,
            'submitLabel'=>'Отправить ответ и закрыть', 'emptySubmitLabel'=>'Закрыть без ответа'],
        'reopen' => ['admin'=>true, 'from'=>['closed','accepted'], 'to'=>'in_progress',
            'label'=>'Вернуть в работу', 'event'=>'Возвращено в работу'],
    ];

    public static function notifiesReply(string $operation, string $message): bool
    {
        return $message !== '' && in_array($operation, ['ask','reply','deliver','return','close'], true);
    }

    public static function actions(string $status, bool $admin): array
    {
        $actions = [];
        foreach (self::ACTIONS as $code => $action) {
            if ($action['admin'] === $admin && in_array($status, $action['from'], true)) {
                $actions[] = ['code'=>$code, 'label'=>$action['label'], 'prompt'=>$action['prompt'] ?? null,
                    'messageOptional'=>$action['messageOptional'] ?? false, 'submitLabel'=>$action['submitLabel'] ?? null,
                    'emptySubmitLabel'=>$action['emptySubmitLabel'] ?? null];
            }
        }
        return $actions;
    }

    public static function label(string $status, bool $admin): string
    {
        return match ($status) {
            'new' => 'Новый',
            'in_progress' => 'В работе',
            'awaiting_reply' => $admin ? 'Ждём ответ' : 'Нужен ваш ответ',
            'answered' => $admin ? 'Ответ получен' : 'В работе',
            'review' => $admin ? 'Ждём подтверждения' : 'Сделано. Подтвердите результат',
            'rework' => 'На доработке',
            'closed' => 'Сделано',
            'accepted' => 'Принято',
        };
    }

    public static function tone(string $status): string
    {
        return match ($status) {
            'new' => 'alert',
            'awaiting_reply','in_progress','answered','rework' => 'warning',
            'review','closed','accepted' => 'success',
        };
    }
}
