<?php
/* Backoffice: computadores com modelos LLM (Ollama) ligados ao site. Lógica e API em app/llm.php. */
declare(strict_types=1);

require_once __DIR__ . '/llm.php';

/** Devolve true se tratou o pedido. */
function route_admin_llm(string $sub, string $method): bool
{
    if ($sub === '/llm/chat' || str_starts_with($sub, '/llm/chat/') || $sub === '/llm/memory') {
        return route_admin_llm_chat($sub, $method);
    }
    if ($sub === '/llm' && $method === 'GET') {
        admin_llm();
    } elseif ($sub === '/llm/nodes' && $method === 'POST') {
        $name = mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 80);
        if ($name === '') {
            flash('Dê um nome ao computador (ex.: PC do laboratório).', 'error');
            redirect('/admin/llm');
        }
        db()->prepare('INSERT INTO llm_nodes (name, created_at) VALUES (?, ?)')->execute([$name, now()]);
        $id = (int) db()->lastInsertId();
        $_SESSION['llm_pair'] = ['id' => $id, 'code' => llm_node_new_code($id)];
        redirect('/admin/llm#ligar');
    } elseif (preg_match('#^/llm/nodes/(\d+)/(code|toggle|delete|rename|update)$#', $sub, $m) && $method === 'POST') {
        $id = (int) $m[1];
        match ($m[2]) {
            'code' => $_SESSION['llm_pair'] = ['id' => $id, 'code' => llm_node_new_code($id)],
            'toggle' => db()->prepare('UPDATE llm_nodes SET enabled = 1 - enabled WHERE id = ?')->execute([$id]),
            'rename' => db()->prepare('UPDATE llm_nodes SET name = ? WHERE id = ?')
                ->execute([mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 80) ?: 'Computador', $id]),
            'delete' => llm_node_delete($id),
            'update' => db()->prepare('UPDATE llm_nodes SET update_req = 1 WHERE id = ?')->execute([$id]),
        };
        if ($m[2] === 'delete') {
            flash('Computador removido. A chave dele deixou de funcionar.');
        } elseif ($m[2] === 'update') {
            flash('Pedido enviado: o agente atualiza-se no próximo sinal de vida (até ' . llm_heartbeat_every() . ' s), depois de acabar os pedidos em curso. '
                . 'Se o computador estiver desligado, atualiza-se quando voltar a ligar.');
        }
        redirect('/admin/llm' . ($m[2] === 'code' ? '#ligar' : ''));
    } elseif ($sub === '/llm/settings' && $method === 'POST') {
        $s = (int) ($_POST['heartbeat'] ?? 0);
        if ($s < LLM_HEARTBEAT_MIN || $s > LLM_HEARTBEAT_MAX) {
            flash('O sinal de vida tem de ser entre ' . LLM_HEARTBEAT_MIN . ' e ' . LLM_HEARTBEAT_MAX . ' segundos.', 'error');
        } else {
            setting_set('llm_heartbeat', (string) $s);
            flash("Sinal de vida a cada $s s. Os agentes passam a usá-lo no próximo sinal.");
        }
        redirect('/admin/llm');
    } elseif ($sub === '/llm/test' && $method === 'POST') {
        $model = (string) ($_POST['model'] ?? '');
        $prompt = trim((string) ($_POST['prompt'] ?? ''));
        if ($prompt === '' || !llm_model_ready($model)) {
            flash($prompt === '' ? 'Escreva uma pergunta.' : 'Esse modelo não está disponível agora.', 'error');
            redirect('/admin/llm');
        }
        $messages = [];
        if (($system = trim((string) ($_POST['system'] ?? ''))) !== '') {
            $messages[] = ['role' => 'system', 'content' => $system];
        }
        $messages[] = ['role' => 'user', 'content' => $prompt];
        $job = llm_job_create('chat', $model, ['messages' => $messages, 'options' => (object) []], 'backoffice');
        redirect('/admin/llm/jobs/' . $job['uid']);
    } elseif (preg_match('#^/llm/jobs/([a-f0-9]{24})(\.json)?$#', $sub, $m)) {
        $job = llm_job($m[1]);
        if (!$job) {
            flash('Pedido não encontrado.', 'error');
            redirect('/admin/llm');
        }
        if ($method === 'POST') { // cancelar
            if (!llm_job_finished($job)) {
                db()->prepare("UPDATE llm_jobs SET status = 'cancelled', finished_at = ? WHERE id = ?")->execute([time(), $job['id']]);
            }
            redirect('/admin/llm/jobs/' . $job['uid']);
        }
        if (!empty($m[2])) { // consultado pela página enquanto o pedido corre
            session_write_close();
            $since = (int) ($_GET['since'] ?? -1);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(llm_job_out(llm_job_finished($job) ? $job : llm_job_wait($job['uid'], 15, $since)), JSON_UNESCAPED_UNICODE);
            return true;
        }
        admin_render('llm-job', ['title' => 'Pedido ' . $job['model'], 'job' => $job, 'request' => llm_json($job['request']),
            'out' => llm_job_out($job)]);
    } elseif ($sub === '/llm/agente.py') {
        header('Content-Type: text/x-python; charset=utf-8');
        header('Content-Disposition: attachment; filename="ollama_agente.py"');
        readfile(__DIR__ . '/agent/ollama_agente.py');
    } else {
        return false;
    }
    return true;
}

function llm_node_delete(int $id): void
{
    db()->prepare("UPDATE llm_jobs SET status = 'queued', node_id = NULL, output = '', thinking = '', started_at = NULL WHERE node_id = ? AND status = 'running'")
        ->execute([$id]);
    db()->prepare('DELETE FROM llm_nodes WHERE id = ?')->execute([$id]);
}

function admin_llm(): void
{
    llm_housekeeping();
    $pair = $_SESSION['llm_pair'] ?? null;
    unset($_SESSION['llm_pair']);
    $stats = [];
    foreach (db()->query("SELECT node_id, COUNT(*) AS n, SUM(status = 'running') AS running FROM llm_jobs
        WHERE created_at > " . (time() - 30 * 86400) . ' GROUP BY node_id') as $r) {
        $stats[(int) $r['node_id']] = $r;
    }
    admin_render('llm', [
        'title' => 'Computadores IA',
        'nodes' => llm_nodes(),
        'models' => llm_available_models(),
        'pair' => $pair,
        'stats' => $stats,
        'jobs' => db()->query('SELECT j.*, n.name AS node_name FROM llm_jobs j LEFT JOIN llm_nodes n ON n.id = j.node_id
            ORDER BY j.id DESC LIMIT 30')->fetchAll(),
        'queued' => (int) db()->query("SELECT COUNT(*) FROM llm_jobs WHERE status = 'queued'")->fetchColumn(),
    ]);
}

function llm_bytes(int $b): string
{
    return $b >= 1e9 ? number_format($b / 1e9, 1, ',', ' ') . ' GB' : number_format($b / 1e6, 0, ',', ' ') . ' MB';
}

function llm_ago(int $ts): string
{
    if (!$ts) {
        return 'nunca';
    }
    $s = time() - $ts;
    return match (true) {
        $s < 60 => "há {$s} s",
        $s < 3600 => 'há ' . intdiv($s, 60) . ' min',
        $s < 86400 => 'há ' . intdiv($s, 3600) . ' h',
        default => date('Y-m-d H:i', $ts),
    };
}

/* ---------- Conversas (chat com memória) ---------- */

const LLM_CHAT_BUDGET = 16000;   // caracteres de histórico enviados ao modelo (as mensagens mais antigas ficam de fora)
const LLM_CHAT_CTX = 8192;       // janela de contexto pedida ao Ollama nas conversas (tokens)
const LLM_MEMORY_MAX = 8000;     // caracteres da memória permanente

/*
 * Duas memórias:
 *  - dentro de cada conversa, o modelo recebe as mensagens anteriores (até LLM_CHAT_BUDGET caracteres);
 *  - a "memória permanente" (setting llm_memory) são notas sobre si e as suas preferências, juntas às
 *    instruções de sistema de todas as conversas que a tenham ligada. Edita-se à mão ou com «Lembrar» numa mensagem.
 */
function route_admin_llm_chat(string $sub, string $method): bool
{
    $back = fn(int $id) => redirect($id ? "/admin/llm/chat/$id#fim" : '/admin/llm/chat');
    if ($sub === '/llm/chat' && $method === 'GET') {
        admin_llm_chat_page(null);
    } elseif ($sub === '/llm/chat' && $method === 'POST') { // conversa nova com a primeira mensagem
        $text = trim((string) ($_POST['message'] ?? ''));
        $model = (string) ($_POST['model'] ?? '');
        if ($text === '' || !llm_model_ready($model)) {
            flash($text === '' ? 'Escreva uma mensagem.' : 'Esse modelo não está disponível agora: nenhum computador ligado o tem.', 'error');
            $back(0);
        }
        db()->prepare('INSERT INTO llm_chats (title, model, system, use_memory, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([llm_chat_title($text), $model, mb_substr(trim((string) ($_POST['system'] ?? '')), 0, 4000),
                isset($_POST['use_memory']) ? 1 : 0, now(), now()]);
        $id = (int) db()->lastInsertId();
        llm_chat_send(llm_chat_or_fail($id), $text);
        $back($id);
    } elseif ($sub === '/llm/memory' && $method === 'POST') {
        setting_set('llm_memory', mb_substr(trim(str_replace("\r", '', (string) ($_POST['memory'] ?? ''))), 0, LLM_MEMORY_MAX));
        flash('Memória guardada.');
        $back((int) ($_POST['chat'] ?? 0));
    } elseif (preg_match('#^/llm/chat/(\d+)$#', $sub, $m) && $method === 'GET') {
        admin_llm_chat_page(llm_chat_or_fail((int) $m[1]));
    } elseif (preg_match('#^/llm/chat/(\d+)/(send|settings|delete|remember|forget)$#', $sub, $m) && $method === 'POST') {
        $chat = llm_chat_or_fail((int) $m[1]);
        $id = (int) $chat['id'];
        switch ($m[2]) {
            case 'send':
                $text = trim((string) ($_POST['message'] ?? ''));
                $model = (string) ($_POST['model'] ?? $chat['model']);
                if ($text === '') {
                    $back($id);
                }
                if (!llm_model_ready($model)) {
                    flash('Esse modelo não está disponível agora: nenhum computador ligado o tem.', 'error');
                    $back($id);
                }
                llm_chat_finalize($id);
                $st = db()->prepare("SELECT COUNT(*) FROM llm_chat_messages WHERE chat_id = ? AND status = 'pending'");
                $st->execute([$id]);
                if ((int) $st->fetchColumn()) {
                    flash('Espere pela resposta anterior (ou cancele-a) antes de enviar outra mensagem.', 'error');
                    $back($id);
                }
                if ($model !== $chat['model']) {
                    db()->prepare('UPDATE llm_chats SET model = ? WHERE id = ?')->execute([$model, $id]);
                    $chat['model'] = $model;
                }
                llm_chat_send($chat, $text);
                break;
            case 'settings':
                db()->prepare('UPDATE llm_chats SET title = ?, system = ?, use_memory = ? WHERE id = ?')->execute([
                    mb_substr(trim((string) ($_POST['title'] ?? '')), 0, 120) ?: $chat['title'],
                    mb_substr(trim((string) ($_POST['system'] ?? '')), 0, 4000),
                    isset($_POST['use_memory']) ? 1 : 0, $id,
                ]);
                flash('Conversa atualizada.');
                break;
            case 'delete':
                db()->prepare('DELETE FROM llm_chats WHERE id = ?')->execute([$id]);
                flash('Conversa apagada.');
                $back(0);
                // no break (redirect termina)
            case 'remember': // junta o texto de uma mensagem à memória permanente
                $st = db()->prepare('SELECT content FROM llm_chat_messages WHERE id = ? AND chat_id = ?');
                $st->execute([(int) ($_POST['message_id'] ?? 0), $id]);
                $note = trim(preg_replace('/\s+/u', ' ', (string) $st->fetchColumn()));
                if ($note !== '') {
                    $memory = trim(setting('llm_memory') . "\n- " . mb_substr($note, 0, 600));
                    setting_set('llm_memory', mb_substr($memory, -LLM_MEMORY_MAX));
                    flash('Acrescentado à memória permanente. Pode editá-la no painel ao lado.');
                }
                break;
            case 'forget': // cancela a resposta em curso
                foreach (llm_chat_messages($id) as $msg) {
                    if ($msg['status'] === 'pending' && $msg['job_uid'] !== '') {
                        db()->prepare("UPDATE llm_jobs SET status = 'cancelled', finished_at = ? WHERE uid = ? AND status IN ('queued', 'running')")
                            ->execute([time(), $msg['job_uid']]);
                    }
                }
                llm_chat_finalize($id);
                break;
        }
        $back($id);
    } else {
        return false;
    }
    return true;
}

function llm_chat_or_fail(int $id): array
{
    $st = db()->prepare('SELECT * FROM llm_chats WHERE id = ?');
    $st->execute([$id]);
    $chat = $st->fetch();
    if (!$chat) {
        flash('Conversa não encontrada.', 'error');
        redirect('/admin/llm/chat');
    }
    return $chat;
}

function llm_chat_title(string $text): string
{
    $t = trim(preg_replace('/\s+/u', ' ', $text));
    return mb_strlen($t) > 60 ? rtrim(mb_substr($t, 0, 57)) . '…' : $t;
}

function llm_chat_messages(int $chatId): array
{
    $st = db()->prepare('SELECT * FROM llm_chat_messages WHERE chat_id = ? ORDER BY id');
    $st->execute([$chatId]);
    return $st->fetchAll();
}

/** Mensagens a enviar ao modelo: instruções + memória permanente + o fim da conversa que caiba no orçamento. */
function llm_chat_context(array $chat): array
{
    $system = trim($chat['system']);
    $memory = trim(setting('llm_memory'));
    if ($chat['use_memory'] && $memory !== '') {
        $system = trim($system . "\n\nMemória sobre o utilizador (factos e preferências que deves ter em conta):\n" . $memory);
    }
    $history = [];
    $used = 0;
    foreach (array_reverse(llm_chat_messages((int) $chat['id'])) as $m) {
        if ($m['status'] !== 'done' || !in_array($m['role'], ['user', 'assistant'], true)) {
            continue;
        }
        $used += mb_strlen($m['content']);
        if ($used > LLM_CHAT_BUDGET && $history) {
            break;
        }
        array_unshift($history, ['role' => $m['role'], 'content' => $m['content']]);
    }
    return $system !== '' ? [['role' => 'system', 'content' => $system], ...$history] : $history;
}

/** Guarda a mensagem do utilizador e pede a resposta ao modelo da conversa. */
function llm_chat_send(array $chat, string $text): void
{
    $id = (int) $chat['id'];
    db()->prepare("INSERT INTO llm_chat_messages (chat_id, role, content, status, created_at) VALUES (?, 'user', ?, 'done', ?)")
        ->execute([$id, $text, now()]);
    // O Ollama corta o início da conversa (instruções e memória incluídas) se não couber na janela de contexto,
    // que por omissão é pequena; 8192 tokens chegam para o histórico (LLM_CHAT_BUDGET) e para a resposta.
    $job = llm_job_create('chat', $chat['model'], ['messages' => llm_chat_context($chat), 'options' => ['num_ctx' => LLM_CHAT_CTX]], 'conversa #' . $id);
    db()->prepare("INSERT INTO llm_chat_messages (chat_id, role, job_uid, status, model, created_at) VALUES (?, 'assistant', ?, 'pending', ?, ?)")
        ->execute([$id, $job['uid'], $job['model'], now()]);
    db()->prepare('UPDATE llm_chats SET updated_at = ? WHERE id = ?')->execute([now(), $id]);
}

/** Passa para a conversa as respostas que já terminaram. */
function llm_chat_finalize(int $chatId): void
{
    llm_housekeeping();
    foreach (llm_chat_messages($chatId) as $m) {
        if ($m['status'] !== 'pending' || !($job = llm_job($m['job_uid']))) {
            continue;
        }
        if (llm_job_finished($job)) {
            $ok = $job['status'] === 'done';
            db()->prepare('UPDATE llm_chat_messages SET content = ?, thinking = ?, status = ? WHERE id = ?')->execute([
                $ok ? $job['output'] : ($job['output'] !== '' ? $job['output'] . "\n\n" : '') . '[' . ($job['error'] ?: 'Cancelado.') . ']',
                $job['thinking'], $ok ? 'done' : 'error', $m['id'],
            ]);
        }
    }
}

function admin_llm_chat_page(?array $chat): void
{
    if ($chat) {
        llm_chat_finalize((int) $chat['id']);
    }
    admin_render('llm-chat', [
        'title' => $chat ? $chat['title'] : 'Conversas',
        'chat' => $chat,
        'messages' => $chat ? llm_chat_messages((int) $chat['id']) : [],
        'chats' => db()->query('SELECT id, title, model, updated_at FROM llm_chats ORDER BY updated_at DESC LIMIT 100')->fetchAll(),
        'models' => llm_available_models(),
        'memory' => setting('llm_memory'),
    ]);
}

const LLM_STATUS = ['queued' => 'Na fila', 'running' => 'A correr', 'done' => 'Concluído', 'error' => 'Erro', 'cancelled' => 'Cancelado'];
