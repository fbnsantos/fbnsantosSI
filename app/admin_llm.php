<?php
/* Backoffice: computadores com modelos LLM (Ollama) ligados ao site. Lógica e API em app/llm.php. */
declare(strict_types=1);

require_once __DIR__ . '/llm.php';

/** Devolve true se tratou o pedido. */
function route_admin_llm(string $sub, string $method): bool
{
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
    } elseif (preg_match('#^/llm/nodes/(\d+)/(code|toggle|delete|rename)$#', $sub, $m) && $method === 'POST') {
        $id = (int) $m[1];
        match ($m[2]) {
            'code' => $_SESSION['llm_pair'] = ['id' => $id, 'code' => llm_node_new_code($id)],
            'toggle' => db()->prepare('UPDATE llm_nodes SET enabled = 1 - enabled WHERE id = ?')->execute([$id]),
            'rename' => db()->prepare('UPDATE llm_nodes SET name = ? WHERE id = ?')
                ->execute([mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 80) ?: 'Computador', $id]),
            'delete' => llm_node_delete($id),
        };
        if ($m[2] === 'delete') {
            flash('Computador removido. A chave dele deixou de funcionar.');
        }
        redirect('/admin/llm' . ($m[2] === 'code' ? '#ligar' : ''));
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
    db()->prepare("UPDATE llm_jobs SET status = 'queued', node_id = NULL, output = '', started_at = NULL WHERE node_id = ? AND status = 'running'")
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

const LLM_STATUS = ['queued' => 'Na fila', 'running' => 'A correr', 'done' => 'Concluído', 'error' => 'Erro', 'cancelled' => 'Cancelado'];
