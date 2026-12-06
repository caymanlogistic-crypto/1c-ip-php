<button class="btn btn-primary registry-ui-edge-trigger registry-ui-badges" type="button" aria-haspopup="dialog"
        aria-controls="feedback-tickets" data-feedback-open data-drawer-open>
    <span>Тикеты</span>
    <span class="sub-count is-success" data-feedback-count="review" aria-hidden="true" hidden></span>
    <span class="sub-count is-warning" data-feedback-count="awaiting_reply" aria-hidden="true" hidden></span>
</button>
<dialog class="modal registry-ui-modal registry-ui-modal--drawer registry-ui-badges" id="feedback-tickets"
        aria-labelledby="feedback-tickets-title" data-feedback-account="<?= $e($u['id']) ?>"
        data-feedback-csrf="<?= $e(\App\Http::csrf()) ?>">
    <header class="modal-head">
        <h2 class="modal-title" id="feedback-tickets-title">Тикеты</h2>
        <button class="modal-close" type="button" data-drawer-close aria-label="Закрыть">×</button>
    </header>
    <div class="modal-body" data-feedback-overview>
        <form class="registry-ui-modal-grid" id="feedback-create" data-feedback-create>
            <div class="field">
                <label class="field-label" for="feedback-description">Что произошло и как должно быть?</label>
                <textarea class="field-textarea" id="feedback-description" name="description"
                          rows="4" maxlength="4000" autofocus></textarea>
            </div>
            <div class="file-dropzone" data-file-dropzone>
                <label class="field-label" for="feedback-files">Прикрепить файлы или перетащить их сюда</label>
                <input class="field-input" type="file" id="feedback-files" multiple aria-describedby="feedback-files-hint"
                       accept=".png,.jpg,.jpeg,.webp,.pdf,.docx,.xlsx,.csv,.txt">
                <small class="form-hint" id="feedback-files-hint">До 3 файлов, суммарно до 1,8 МБ. Скриншот можно вставить через Ctrl+V.</small>
                <span data-feedback-files aria-live="polite"></span>
                <button class="btn btn-secondary" type="button" data-feedback-clear hidden>Убрать файлы</button>
            </div>
        </form>
        <section class="feedback-mine" aria-labelledby="feedback-mine-title">
            <h3 class="section-title" id="feedback-mine-title">Мои тикеты</h3>
            <p data-feedback-list-status role="status"></p>
            <ul class="feedback-mine-list" data-feedback-list></ul>
            <button type="button" class="btn btn-secondary" data-feedback-more hidden>Показать ещё</button>
        </section>
    </div>
    <div class="modal-body registry-ui-modal-grid" data-feedback-detail hidden></div>
    <footer class="modal-foot">
        <p data-feedback-error role="alert"></p>
        <button type="button" class="btn btn-secondary" data-feedback-back hidden>К списку</button>
        <button type="submit" class="btn btn-primary" form="feedback-create" data-feedback-send>Отправить</button>
        <div class="modal-foot-actions" data-feedback-detail-actions hidden></div>
    </footer>
</dialog>
