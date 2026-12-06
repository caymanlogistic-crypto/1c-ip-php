<?php
use App\{FeedbackTicketPage, FeedbackTickets, FeedbackTicketWorkflow, Http, View};

$e = View::e(...);
$url = static fn(array $query = []): string => $e(FeedbackTicketPage::url($query));
?>
<?php if ($ticket !== null): ?>
    <?= View::heading('Тикет №'.$ticket['id'], '', 'document',
        '<a class="btn btn-secondary" href="'.$url($page).'">'.($authorId === null ? 'К очереди тикетов' : 'К тикетам автора').'</a>') ?>
    <section class="registry-ui-card registry-ui-badges feedback-card">
        <p><a href="<?= $url(['author'=>$ticket['author']['author_id']]) ?>"><?= $e(FeedbackTicketPage::authorLabel($ticket['author'])) ?></a>
           · <?= $e($ticket['created']) ?> МСК
           · <span class="sub-count is-<?= $e($ticket['tone']) ?>"><?= $e($ticket['label']) ?></span></p>
        <?php if ($ticket['description'] !== ''): ?>
            <p class="feedback-text"><?= $e($ticket['description']) ?></p>
        <?php endif ?>
        <?php if ($ticket['files'] !== []): ?>
            <h2 class="section-title">Вложения</h2>
            <ul class="feedback-files">
                <?php foreach ($ticket['files'] as $file): ?>
                    <li><a href="<?= $e($file['url']) ?>"><?= $e($file['name']) ?></a></li>
                <?php endforeach ?>
            </ul>
        <?php endif ?>
        <?php if ($ticket['events'] !== []): ?>
            <h2 class="section-title">История</h2>
            <ol class="feedback-history">
                <?php foreach ($ticket['events'] as $event): ?>
                    <li><strong><?= $e($event['label']) ?></strong>
                        <small><?= $e($event['author']) ?> · <?= $e($event['time']) ?> МСК</small>
                        <?php if ($event['message'] !== ''): ?><p class="feedback-text"><?= $e($event['message']) ?></p><?php endif ?>
                    </li>
                <?php endforeach ?>
            </ol>
        <?php endif ?>
        <?php if ($ticket['context'] !== ''): ?>
            <details><summary>Технический контекст</summary><p>Раздел <code><?= $e($ticket['context']) ?></code></p></details>
        <?php endif ?>
        <div class="inline-actions" data-feedback-admin
             data-feedback-id="<?= $e($ticket['id']) ?>" data-feedback-revision="<?= $e($ticket['revision']) ?>"
             data-feedback-actions="<?= $e(json_encode($ticket['actions'], JSON_THROW_ON_ERROR)) ?>"
             data-feedback-csrf="<?= $e(Http::csrf()) ?>" data-feedback-account="<?= $e($user['id']) ?>"></div>
    </section>
<?php else: ?>
    <?= View::heading($author === null ? 'Тикеты' : 'Тикеты автора · '.FeedbackTicketPage::authorLabel($author), '', 'document',
        $author === null ? '' : '<a class="btn btn-secondary" href="'.$url().'">К общей очереди</a>') ?>
    <form class="registry-ui-tabs" method="get" action="<?= FeedbackTicketPage::URL ?>" aria-label="Статус тикетов">
        <?php if ($authorId !== null): ?><input type="hidden" name="author" value="<?= $e($authorId) ?>"><?php endif ?>
        <?php foreach ($groups as $value => [$label,$states]):
            $count = array_sum($states === [] ? $counts : array_intersect_key($counts, array_flip($states))); ?>
            <button type="submit" name="status" value="<?= $e($value) ?>"<?= $status === $value ? ' aria-current="true" class="is-active"' : '' ?>>
                <?= $e($label) ?><?php if ($count): ?><b><?= $e($count) ?></b><?php endif ?>
            </button>
        <?php endforeach ?>
    </form>
    <section class="registry-ui-card registry-ui-badges">
        <?php if ($rows === []): ?>
            <p class="empty-state">В этом списке пока нет тикетов.</p>
        <?php else: ?>
            <div class="table-scroll" tabindex="0" role="region" aria-label="Очередь тикетов">
                <table class="registry-ui-data">
                    <thead><tr><th>Тикет</th><th>Описание</th><th>Статус</th><th>Автор</th><th>Файлы</th><th>Изменён, МСК</th></tr></thead>
                    <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td><a href="<?= $url($page + ['ticket'=>$row['id']]) ?>">№<?= $e($row['id']) ?></a></td>
                                <td><?= $e($row['preview'] !== '' ? $row['preview'] : 'Файлы к тикету') ?>
                                    <?php if ($row['latest_message'] && in_array($row['status'], ['answered','rework'], true)): ?>
                                        <div class="registry-ui-secondary"><?= $e($row['latest_message']) ?></div>
                                    <?php endif ?>
                                </td>
                                <td><span class="sub-count is-<?= $e(FeedbackTicketWorkflow::tone($row['status'])) ?>"><?= $e(FeedbackTicketWorkflow::label($row['status'], true)) ?></span></td>
                                <td><a href="<?= $url(['author'=>$row['author_id']]) ?>"><?= $e(FeedbackTicketPage::authorLabel($row)) ?></a></td>
                                <td><?= $e($row['file_count'] ?: '—') ?></td>
                                <td><?= $e(FeedbackTickets::displayTime($row['updated_at'])) ?></td>
                            </tr>
                        <?php endforeach ?>
                    </tbody>
                </table>
            </div>
            <?php if ($next !== null): ?><div class="table-footer"><a class="btn btn-secondary" href="<?= $url($next) ?>">Более ранние тикеты</a></div><?php endif ?>
        <?php endif ?>
    </section>
<?php endif ?>
