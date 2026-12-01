<?php
$finished = llm_job_finished($job);
$messages = $request['messages'] ?? [];
?>
<div class="head">
    <h1>Pedido · <?= e($job['model']) ?></h1>
    <div class="actions">
        <?php if (!$finished): ?>
            <form method="post" action="/admin/llm/jobs/<?= e($job['uid']) ?>"><?= csrf_field() ?><button class="btn">Cancelar</button></form>
        <?php endif; ?>
        <a class="btn" href="/admin/llm">← Computadores IA</a>
    </div>
</div>

<section class="card">
    <p class="muted small">
        <?= e(date('Y-m-d H:i:s', (int) $job['created_at'])) ?> · origem: <?= e($job['source']) ?> ·
        estado: <strong id="llm-status"><?= e(LLM_STATUS[$job['status']] ?? $job['status']) ?></strong>
        <span id="llm-node"><?= $out['node'] ? '· computador: ' . e($out['node']) : '' ?></span>
        <span id="llm-usage"></span>
    </p>
    <?php foreach ($messages as $m): ?>
        <p><span class="badge"><?= e($m['role']) ?></span></p>
        <div class="deploy-log"><?= e($m['content']) ?></div>
    <?php endforeach; ?>
    <?php if (isset($request['prompt'])): ?><div class="deploy-log"><?= e($request['prompt']) ?></div><?php endif; ?>
    <p><span class="badge pub">resposta</span></p>
    <details class="chat-think" id="llm-think-box" open<?= $job['thinking'] === '' ? ' hidden' : '' ?>>
        <summary>Raciocínio do modelo</summary>
        <div class="chat-think-text" id="llm-think"><?= e($job['thinking']) ?></div>
    </details>
    <div class="deploy-log" id="llm-output" style="max-height:none"><?= e($job['output']) ?></div>
    <p class="notice error" id="llm-error"<?= $job['error'] === '' ? ' hidden' : '' ?>><?= e($job['error']) ?></p>
</section>

<?php if (!$finished): ?>
<script>
(() => {
    const STATUS = <?= json_encode(LLM_STATUS, JSON_UNESCAPED_UNICODE) ?>;
    const out = document.getElementById('llm-output');
    const url = '/admin/llm/jobs/<?= e($job['uid']) ?>.json';
    const poll = async () => {
        try {
            const r = await fetch(url + '?since=' + (new Blob([out.textContent]).size + new Blob([document.getElementById('llm-think').textContent]).size), { headers: { Accept: 'application/json' } });
            const j = await r.json();
            out.textContent = j.output || '';
            if (j.thinking) {
                document.getElementById('llm-think-box').hidden = false;
                document.getElementById('llm-think').textContent = j.thinking;
            }
            document.getElementById('llm-status').textContent = STATUS[j.status] || j.status;
            document.getElementById('llm-node').textContent = j.node ? '· computador: ' + j.node : '';
            if (j.error) {
                const e = document.getElementById('llm-error');
                e.textContent = j.error;
                e.hidden = false;
            }
            if (['done', 'error', 'cancelled'].includes(j.status)) {
                if (j.usage && j.usage.completion_tokens) {
                    document.getElementById('llm-usage').textContent = '· ' + j.usage.prompt_tokens + ' + ' + j.usage.completion_tokens + ' tokens';
                }
                return;
            }
        } catch (_) { await new Promise((ok) => setTimeout(ok, 3000)); }
        poll();
    };
    poll();
})();
</script>
<?php endif; ?>
