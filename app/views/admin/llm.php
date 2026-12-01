<?php
$site = rtrim(abs_url('/'), '/');
$base = $site . '/api/llm/v1';
$online = array_filter($nodes, 'llm_node_online');
$agentVersion = llm_agent_manifest()['version'];
?>
<div class="head">
    <h1>Computadores IA</h1>
    <div class="actions"><a class="btn primary" href="/admin/llm/chat">Conversas</a> <a class="btn" href="/admin/api">Chaves da API</a></div>
</div>
<p class="muted">Computadores com modelos a correr no <a href="https://ollama.com" target="_blank" rel="noopener">Ollama</a>, ligados ao site
    por um pequeno agente em Python. O agente liga <strong>ele</strong> ao site (por HTTPS): o Ollama nunca fica exposto à internet
    e funciona atrás de qualquer router. Os pedidos ficam numa fila e vão para um computador ligado que tenha o modelo.</p>

<?php if ($pair): $pn = array_values(array_filter($nodes, fn($n) => (int) $n['id'] === (int) $pair['id']))[0] ?? null; ?>
    <section class="card api-new-key" id="ligar">
        <h2>Ligar «<?= e($pn['name'] ?? 'computador') ?>»</h2>
        <p>Código de emparelhamento (válido 30 minutos, serve uma vez):</p>
        <p><code class="api-key" style="font-size:1.4rem;letter-spacing:.1em"><?= e($pair['code']) ?></code>
            <button type="button" class="btn small" data-copy="<?= e($pair['code']) ?>">Copiar</button></p>
        <ol class="steps">
            <li>No computador, instale o <a href="https://ollama.com/download" target="_blank" rel="noopener">Ollama</a> e pelo menos um modelo
                (ex.: <code>ollama pull llama3.2</code>), e o <a href="https://www.python.org/downloads/" target="_blank" rel="noopener">Python 3.9+</a>.</li>
            <li>Descarregue o agente: <a class="btn small" href="/admin/llm/agente.py">ollama_agente.py</a> (não precisa de instalar mais nada).
                Da primeira vez ele vai buscar ao site o resto do código e, daí em diante, atualiza-se sozinho.</li>
            <li>Na pasta onde o guardou, corra uma vez:<br>
                <?php $cmd = 'python ollama_agente.py --site ' . $site . ' --codigo ' . $pair['code']; ?>
                <code class="copy-line"><?= e($cmd) ?></code> <button type="button" class="btn small" data-copy="<?= e($cmd) ?>">Copiar</button></li>
            <li>Depois disso basta <code>python ollama_agente.py</code> (a chave fica guardada no computador; se repetir o comando
                com o código, o agente usa a chave guardada e ignora o código).
                Para arrancar sozinho com o Windows: <code>python ollama_agente.py --instalar</code>.</li>
        </ol>
    </section>
<?php endif; ?>

<section class="card">
    <h2>Computadores <span class="muted small"><?= count($online) ?> ligado(s) de <?= count($nodes) ?></span></h2>
    <?php if (!$nodes): ?>
        <p class="muted">Ainda não ligou nenhum computador.</p>
    <?php else: ?>
        <table class="table">
            <thead><tr><th>Computador</th><th>Estado</th><th>Modelos</th><th>Pedidos (30 dias)</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($nodes as $n):
                $id = (int) $n['id'];
                $info = llm_json($n['info']);
                $loaded = array_column(llm_json($n['loaded']), 'name');
                $isOn = llm_node_online($n); ?>
                <tr class="<?= $n['enabled'] ? '' : 'is-hidden' ?>">
                    <td>
                        <strong><?= e($n['name']) ?></strong>
                        <div class="muted small">
                            <?= e(implode(' · ', array_filter([$info['hostname'] ?? '', $info['os'] ?? '',
                                isset($info['ram_gb']) ? $info['ram_gb'] . ' GB RAM' : '', $info['gpu'] ?? '',
                                isset($info['ollama']) ? 'Ollama ' . $info['ollama'] : '']))) ?>
                        </div>
                        <?php $av = (string) ($info['agent'] ?? ''); if ($n['token_hash'] !== '' && $av !== ''): ?>
                            <div class="small">
                                <?php if ($av === $agentVersion): ?>
                                    <span class="muted">Agente <?= e($av) ?> · atualizado</span>
                                <?php elseif (preg_match('/^[0-9a-f]{10}$/', $av)): ?>
                                    <?php if (($info['update_error'] ?? '') !== ''): ?>
                                        <span class="badge draft">Agente <?= e($av) ?> · a atualização falhou</span>
                                        <div class="muted small"><?= e($info['update_error']) ?></div>
                                    <?php elseif (!$isOn): ?>
                                        <span class="badge" title="Atualiza-se sozinho quando voltar a ligar.">Agente <?= e($av) ?> · desatualizado (desligado)</span>
                                    <?php else: ?>
                                        <span class="badge draft" title="Atualiza-se sozinho quando acabar os pedidos em curso (até 30 s), a não ser que tenha as atualizações desligadas (--sem-atualizar) ou esta versão tenha falhado antes.">Agente <?= e($av) ?> · a atualizar</span>
                                    <?php endif; ?>
                                    <form method="post" action="/admin/llm/nodes/<?= $id ?>/update" class="inline"><?= csrf_field() ?>
                                        <button class="btn small">Atualizar agora</button></form>
                                <?php else: ?>
                                    <span class="badge draft" title="Versão sem atualizações automáticas: descarregue o ollama_agente.py de novo e corra-o (não precisa de código novo).">Agente <?= e($av) ?> · antigo, descarregue de novo</span>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </td>
                    <td class="nowrap">
                        <?php if ($n['token_hash'] === ''): ?>
                            <span class="badge draft">À espera do código</span>
                        <?php elseif (!$n['enabled']): ?>
                            <span class="badge">Desativado</span>
                        <?php elseif ($isOn): ?>
                            <span class="badge pub">● Ligado</span>
                        <?php else: ?>
                            <span class="badge">Desligado</span>
                        <?php endif; ?>
                        <div class="muted small">Último sinal: <?= e(llm_ago((int) $n['last_seen'])) ?></div>
                    </td>
                    <td>
                        <?php foreach (llm_json($n['models']) as $m): ?>
                            <span class="badge<?= in_array($m['name'], $loaded, true) ? ' sched' : '' ?>" title="<?= e(implode(' · ', array_filter([
                                $m['details']['parameter_size'] ?? '', $m['details']['quantization_level'] ?? '', llm_bytes((int) $m['size'])]))) ?>"><?= e($m['name']) ?></span>
                        <?php endforeach; ?>
                        <?php if ($loaded): ?><div class="muted small">A azul: carregado na memória (responde mais depressa).</div><?php endif; ?>
                    </td>
                    <td class="num"><?= (int) ($stats[$id]['n'] ?? 0) ?><?php if (!empty($stats[$id]['running'])): ?><div class="muted small"><?= (int) $stats[$id]['running'] ?> a correr</div><?php endif; ?></td>
                    <td class="nowrap">
                        <details>
                            <summary class="btn small">Gerir</summary>
                            <form method="post" action="/admin/llm/nodes/<?= $id ?>/rename" class="api-token-form">
                                <?= csrf_field() ?><input name="name" value="<?= e($n['name']) ?>" maxlength="80"><button class="btn small">Mudar nome</button>
                            </form>
                            <form method="post" action="/admin/llm/nodes/<?= $id ?>/toggle"><?= csrf_field() ?>
                                <button class="btn small"><?= $n['enabled'] ? 'Desativar' : 'Ativar' ?></button></form>
                            <form method="post" action="/admin/llm/nodes/<?= $id ?>/code"><?= csrf_field() ?>
                                <button class="btn small" data-confirm="Gerar um código novo? Ao usá-lo, a chave atual deste computador deixa de funcionar.">Novo código</button></form>
                            <form method="post" action="/admin/llm/nodes/<?= $id ?>/delete"><?= csrf_field() ?>
                                <button class="btn small danger-text" data-confirm="Remover «<?= e($n['name']) ?>»? A chave dele deixa de funcionar.">Remover</button></form>
                        </details>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
    <h3>Sinal de vida</h3>
    <form method="post" action="/admin/llm/settings" class="api-token-form">
        <?= csrf_field() ?>
        <label>A cada <input type="number" name="heartbeat" value="<?= llm_heartbeat_every() ?>" min="<?= LLM_HEARTBEAT_MIN ?>"
            max="<?= LLM_HEARTBEAT_MAX ?>" step="1" style="width:6em" required> segundos</label>
        <button class="btn small">Guardar</button>
    </form>
    <p class="hint">De quanto em quanto tempo cada agente diz ao site que está ligado, envia os modelos e vê se há atualizações
        ou pedidos do backoffice (como «Atualizar agora»). Menos segundos: reage mais depressa, mas faz mais pedidos ao alojamento.
        Os agentes antigos (antes das atualizações automáticas) usam sempre 30 s.</p>
    <h3>Ligar um computador</h3>
    <form method="post" action="/admin/llm/nodes" class="api-token-form">
        <?= csrf_field() ?>
        <input name="name" placeholder="Nome, ex.: PC do laboratório" maxlength="80" required>
        <button class="btn primary">Criar código de ligação</button>
    </form>
</section>

<section class="card">
    <h2>Experimentar</h2>
    <p class="hint">Pergunta única. Para conversar com histórico e memória, use as <a href="/admin/llm/chat">Conversas</a>.</p>
    <?php if (!$models): ?>
        <p class="muted">Nenhum modelo disponível: ligue um computador com o agente a correr.</p>
    <?php else: ?>
        <form method="post" action="/admin/llm/test">
            <?= csrf_field() ?>
            <label>Modelo
                <select name="model">
                    <?php foreach ($models as $m): ?>
                        <option value="<?= e($m['name']) ?>"><?= e($m['name']) ?> — <?= e(implode(', ', $m['nodes'])) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <details><summary>Instruções de sistema (opcional)</summary>
                <label><textarea name="system" rows="2" placeholder="Ex.: Responde em português de Portugal, de forma breve."></textarea></label>
            </details>
            <label>Pergunta <textarea name="prompt" rows="4" required></textarea></label>
            <button class="btn primary">Enviar</button>
        </form>
    <?php endif; ?>
</section>

<section class="card">
    <h2>Pedidos recentes <?php if ($queued): ?><span class="badge draft"><?= $queued ?> na fila</span><?php endif; ?></h2>
    <?php if (!$jobs): ?>
        <p class="muted">Ainda não houve pedidos.</p>
    <?php else: ?>
        <table class="table">
            <thead><tr><th>Quando</th><th>Modelo</th><th>Origem</th><th>Computador</th><th>Estado</th><th class="num">Duração</th><th class="num">Tokens</th></tr></thead>
            <tbody>
            <?php foreach ($jobs as $j):
                $dur = $j['finished_at'] && $j['started_at'] ? (int) $j['finished_at'] - (int) $j['started_at'] : null; ?>
                <tr>
                    <td class="nowrap"><a href="/admin/llm/jobs/<?= e($j['uid']) ?>"><?= e(date('Y-m-d H:i', (int) $j['created_at'])) ?></a></td>
                    <td><?= e($j['model']) ?><?= $j['kind'] !== 'chat' ? ' <span class="muted small">(' . e($j['kind']) . ')</span>' : '' ?></td>
                    <td class="small"><?= e($j['source']) ?></td>
                    <td class="small"><?= e($j['node_name'] ?? '—') ?></td>
                    <td><span class="badge<?= ['done' => ' pub', 'running' => ' sched', 'queued' => ' draft'][$j['status']] ?? '' ?>"
                              title="<?= e($j['error']) ?>"><?= e(LLM_STATUS[$j['status']] ?? $j['status']) ?></span></td>
                    <td class="num"><?= $dur !== null ? $dur . ' s' : '' ?></td>
                    <td class="num"><?= $j['completion_tokens'] ? (int) $j['prompt_tokens'] . ' + ' . (int) $j['completion_tokens'] : '' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<section class="card">
    <h2>Usar a partir de outros programas</h2>
    <p>O site fala o formato da <strong>API da OpenAI</strong>: qualquer biblioteca ou ferramenta compatível usa os seus computadores
        mudando só o endereço e a chave. A chave é uma das <a href="/admin/api">chaves da API</a>.</p>
    <p>Endereço base: <code class="copy-line"><?= e($base) ?></code> <button type="button" class="btn small" data-copy="<?= e($base) ?>">Copiar</button></p>
    <?php $py = "from openai import OpenAI\n\nclient = OpenAI(base_url=\"$base\", api_key=\"fbn_…\")\nr = client.chat.completions.create(\n    model=\"" . (array_key_first($models) ?? 'llama3.2:latest') . "\",\n    messages=[{\"role\": \"user\", \"content\": \"Olá!\"}],\n)\nprint(r.choices[0].message.content)"; ?>
    <pre class="deploy-log"><?= e($py) ?></pre>
    <ul class="steps">
        <li><code>GET /models</code> — modelos disponíveis agora (só de computadores ligados).</li>
        <li><code>POST /chat/completions</code> — conversa, com ou sem <code>"stream": true</code>; espera até <?= LLM_SYNC_WAIT ?> s.</li>
        <li><code>POST /embeddings</code> — vetores para pesquisa semântica.</li>
        <li><code>GET <?= e($site) ?>/api/llm/nodes</code> — computadores, estado e modelos.</li>
        <li><code>POST <?= e($site) ?>/api/llm/jobs</code> — pedido assíncrono para respostas longas: devolve um <code>id</code>;
            consulte com <code>GET /api/llm/jobs/{id}?wait=20</code> ou cancele com <code>DELETE</code>.</li>
    </ul>
</section>
