<?php
$current = $chat ? llm_model_name($chat['model']) : '';
$pending = array_values(array_filter($messages, fn($m) => $m['status'] === 'pending'));
$modelSelect = function (string $selected) use ($models): string {
    $h = '<select name="model" required>';
    if ($selected !== '' && !isset($models[$selected])) {
        $h .= '<option value="' . e($selected) . '" selected disabled>' . e($selected) . ' — indisponível</option>';
    }
    foreach ($models as $m) {
        $h .= '<option value="' . e($m['name']) . '"' . ($m['name'] === $selected ? ' selected' : '') . '>'
            . e($m['name']) . ' — ' . e(implode(', ', $m['nodes'])) . '</option>';
    }
    return $h . '</select>';
};
?>
<div class="head">
    <h1><?= e($chat ? $chat['title'] : 'Conversas') ?></h1>
    <div class="actions">
        <?php if ($chat): ?><a class="btn" href="/admin/llm/chat">+ Nova conversa</a><?php endif; ?>
        <a class="btn" href="/admin/llm">Computadores IA</a>
    </div>
</div>

<div class="chat-layout">
    <aside class="chat-side">
        <section class="card">
            <h2>Conversas</h2>
            <?php if (!$chats): ?>
                <p class="muted small">Ainda não há conversas.</p>
            <?php else: ?>
                <ul class="chat-list">
                    <?php foreach ($chats as $c): ?>
                        <li<?= $chat && (int) $c['id'] === (int) $chat['id'] ? ' class="active"' : '' ?>>
                            <a href="/admin/llm/chat/<?= (int) $c['id'] ?>"><?= e($c['title'] ?: 'Sem título') ?></a>
                            <span class="muted small"><?= e($c['model']) ?> · <?= e(date('d/m H:i', strtotime($c['updated_at']))) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="card">
            <h2>Memória permanente</h2>
            <p class="hint">Factos e preferências que o modelo recebe em todas as conversas com a memória ligada
                (ex.: «Sou investigador em robótica agrícola», «Responde em português de Portugal»). Também pode usar
                <b>Lembrar</b> numa mensagem.</p>
            <form method="post" action="/admin/llm/memory">
                <?= csrf_field() ?>
                <input type="hidden" name="chat" value="<?= (int) ($chat['id'] ?? 0) ?>">
                <textarea name="memory" rows="8" maxlength="<?= LLM_MEMORY_MAX ?>"><?= e($memory) ?></textarea>
                <button class="btn small">Guardar memória</button>
            </form>
        </section>
    </aside>

    <section class="card chat-main">
        <?php if (!$models): ?>
            <p class="notice error">Nenhum modelo disponível agora: ligue um computador com o agente a correr
                (<a href="/admin/llm">Computadores IA</a>). Pode ler as conversas, mas não enviar mensagens.</p>
        <?php endif; ?>

        <?php if (!$chat): ?>
            <form method="post" action="/admin/llm/chat" class="chat-form">
                <?= csrf_field() ?>
                <label>Modelo <?= $modelSelect((string) array_key_first($models)) ?></label>
                <details><summary>Instruções para esta conversa (opcional)</summary>
                    <label><textarea name="system" rows="3" placeholder="Ex.: És um revisor de artigos científicos. Sê crítico e concreto."></textarea></label>
                </details>
                <label class="check"><input type="checkbox" name="use_memory" checked> Usar a memória permanente</label>
                <label>Mensagem <textarea name="message" rows="4" required data-send></textarea></label>
                <button class="btn primary"<?= $models ? '' : ' disabled' ?>>Começar conversa</button>
                <span class="hint">Ctrl+Enter envia.</span>
            </form>
        <?php else: ?>
            <div class="chat-log">
                <?php foreach ($messages as $m): ?>
                    <div class="chat-msg <?= e($m['role']) ?> <?= e($m['status']) ?>">
                        <div class="chat-meta">
                            <?= $m['role'] === 'user' ? 'Eu' : e($m['model'] ?: 'Modelo') ?> · <?= e(date('H:i', strtotime($m['created_at']))) ?>
                            <?php if ($m['status'] === 'done' && $m['content'] !== ''): ?>
                                <form method="post" action="/admin/llm/chat/<?= (int) $chat['id'] ?>/remember" class="inline">
                                    <?= csrf_field() ?><input type="hidden" name="message_id" value="<?= (int) $m['id'] ?>">
                                    <button class="link" title="Acrescentar este texto à memória permanente">Lembrar</button>
                                </form>
                                <button type="button" class="link" data-copy="<?= e($m['content']) ?>">Copiar</button>
                            <?php endif; ?>
                        </div>
                        <?php $isPending = $m['status'] === 'pending'; ?>
                        <?php if ($isPending || $m['thinking'] !== ''): ?>
                            <details class="chat-think"<?= $isPending ? ' open hidden' : '' ?>>
                                <summary>Raciocínio do modelo</summary>
                                <div class="chat-think-text"><?= e($m['thinking']) ?></div>
                            </details>
                        <?php endif; ?>
                        <?php if ($isPending): ?>
                            <div class="chat-text" data-job="<?= e($m['job_uid']) ?>" data-age="<?= max(0, time() - strtotime($m['created_at'])) ?>"><span class="muted">A enviar…</span></div>
                        <?php else: ?>
                            <div class="chat-text"<?= $m['role'] === 'assistant' && $m['status'] === 'done' ? ' data-md' : '' ?>><?= e($m['content']) ?></div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
                <div id="fim"></div>
            </div>

            <?php if ($pending): ?>
                <form method="post" action="/admin/llm/chat/<?= (int) $chat['id'] ?>/forget" class="chat-stop">
                    <?= csrf_field() ?><button class="btn small">Parar resposta</button>
                </form>
            <?php endif; ?>

            <form method="post" action="/admin/llm/chat/<?= (int) $chat['id'] ?>/send" class="chat-form">
                <?= csrf_field() ?>
                <textarea name="message" rows="3" placeholder="Escreva a mensagem…" required data-send<?= $pending ? ' disabled' : '' ?>></textarea>
                <div class="chat-send">
                    <?= $modelSelect($current) ?>
                    <button class="btn primary"<?= $pending || !$models ? ' disabled' : '' ?>>Enviar</button>
                    <span class="hint">Ctrl+Enter envia · <?= $chat['use_memory'] ? 'memória ligada' : 'memória desligada' ?></span>
                </div>
            </form>

            <details class="chat-settings">
                <summary>Definições da conversa</summary>
                <form method="post" action="/admin/llm/chat/<?= (int) $chat['id'] ?>/settings">
                    <?= csrf_field() ?>
                    <label>Título <input name="title" value="<?= e($chat['title']) ?>" maxlength="120"></label>
                    <label>Instruções <textarea name="system" rows="3"><?= e($chat['system']) ?></textarea></label>
                    <label class="check"><input type="checkbox" name="use_memory"<?= $chat['use_memory'] ? ' checked' : '' ?>> Usar a memória permanente</label>
                    <button class="btn small">Guardar</button>
                </form>
                <form method="post" action="/admin/llm/chat/<?= (int) $chat['id'] ?>/delete">
                    <?= csrf_field() ?><button class="btn small danger-text" data-confirm="Apagar esta conversa?">Apagar conversa</button>
                </form>
                <p class="hint">Modelos que «pensam» antes de responder (qwen3, deepseek-r1, gpt-oss…) mostram o raciocínio à parte; ele não entra no histórico.
                    O modelo recebe as mensagens anteriores desta conversa (até ~<?= number_format(LLM_CHAT_BUDGET / 1000) ?> mil caracteres;
                    as mais antigas ficam de fora) e, se ligada, a memória permanente.</p>
            </details>
        <?php endif; ?>
    </section>
</div>

<script src="/assets/chat-md.js?v=<?= filemtime(ROOT . '/assets/chat-md.js') ?>"></script>
<script>
(() => {
    // Ctrl/Cmd+Enter envia.
    document.querySelectorAll('textarea[data-send]').forEach((t) => t.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); t.form.requestSubmit(); }
    }));
    document.getElementById('fim')?.scrollIntoView({ block: 'end' });
    document.querySelector('.chat-form textarea:not([disabled])')?.focus();

    // Resposta ao vivo: vai buscando o raciocínio e o texto do pedido; quando acaba, recarrega para o guardar na conversa.
    const box = document.querySelector('.chat-text[data-job]');
    if (!box) return;
    const think = box.parentNode.querySelector('.chat-think');
    const thinkText = think.querySelector('.chat-think-text');
    const thinkSum = think.querySelector('summary');
    const url = '/admin/llm/jobs/' + box.dataset.job + '.json';
    const t0 = Date.now() - (+box.dataset.age || 0) * 1000;
    let text = '', thought = '', status = 'queued', node = '';
    const secs = () => Math.round((Date.now() - t0) / 1000) + ' s';
    const showStatus = () => {
        if (text) return;
        let msg;
        if (status === 'queued') msg = 'Na fila, à espera de um computador…';
        else if (thought) msg = 'A pensar…';
        else msg = 'A preparar a resposta' + (node ? ' em ' + node : '') + ' (se o modelo não estava carregado, pode demorar)…';
        box.innerHTML = '<span class="muted"></span>';
        box.firstChild.textContent = msg + ' ' + secs();
        if (thought) thinkSum.textContent = 'Raciocínio do modelo · ' + secs();
    };
    const timer = setInterval(showStatus, 1000);
    const near = () => innerHeight + scrollY > document.body.scrollHeight - 200;
    const poll = async () => {
        try {
            const r = await fetch(url + '?since=' + (new Blob([text]).size + new Blob([thought]).size), { headers: { Accept: 'application/json' } });
            const j = await r.json();
            const follow = near();
            status = j.status; node = j.node || '';
            if (j.thinking && j.thinking !== thought) {
                thought = j.thinking;
                think.hidden = false;
                thinkText.textContent = thought;
                thinkText.scrollTop = thinkText.scrollHeight;
            }
            if (j.output && j.output !== text) {
                if (!text && thought) { think.open = false; thinkSum.textContent = 'Raciocínio do modelo · ' + secs(); }
                text = j.output;
                box.innerHTML = window.chatMarkdown ? chatMarkdown(text) : '';
                if (!window.chatMarkdown) box.textContent = text;
                box.classList.add('chat-md');
            }
            showStatus();
            if (follow) document.getElementById('fim').scrollIntoView({ block: 'end' });
            if (['done', 'error', 'cancelled'].includes(j.status)) { clearInterval(timer); location.reload(); return; }
        } catch (_) { await new Promise((ok) => setTimeout(ok, 3000)); }
        poll();
    };
    showStatus();
    poll();
})();
</script>
