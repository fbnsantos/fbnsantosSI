<?php
/*
 * Computadores com modelos LLM (Ollama) ligados ao site.
 *
 * O site está num alojamento partilhado: não consegue ligar aos PCs (estão atrás de routers) nem manter
 * ligações abertas. Por isso cada PC corre um agente em Python (app/agent/ollama_agente.py) que liga ELE ao
 * site por HTTPS: dá sinal de vida com os modelos instalados, pergunta se há pedidos, corre-os no Ollama
 * local (que nunca fica exposto à internet) e devolve a resposta aos bocados.
 *
 * Agentes (chave própria de cada PC, obtida com um código de emparelhamento criado no backoffice):
 *   POST /api/nodes/pair              {code, info}            → {token}
 *   POST /api/nodes/heartbeat         {info, models, loaded, max_jobs}
 *   GET  /api/nodes/jobs/next?wait=20                         → {job} ou {job: null}
 *   POST /api/nodes/jobs/{id}         {append, done, error, result, prompt_tokens, completion_tokens} → {cancelled}
 *
 * Programas (chaves da API criadas em "API / IA"):
 *   GET  /api/llm/v1/models                    lista no formato OpenAI (só modelos de PCs ligados)
 *   POST /api/llm/v1/chat/completions          formato OpenAI, com ou sem "stream"
 *   POST /api/llm/v1/embeddings                formato OpenAI
 *   GET  /api/llm/nodes                        PCs e o seu estado
 *   POST /api/llm/jobs                         pedido assíncrono → {id}; GET /api/llm/jobs/{id}; DELETE cancela
 */
declare(strict_types=1);

const LLM_ONLINE_SECONDS = 75;      // sem sinal há mais tempo = desligado (com o sinal de vida por omissão)
const LLM_HEARTBEAT_DEFAULT = 30;   // segundos entre sinais de vida dos agentes (configurável em Computadores IA)
const LLM_HEARTBEAT_MIN = 5;
const LLM_HEARTBEAT_MAX = 300;

/** Segundos entre sinais de vida pedidos aos agentes (é também o tempo máximo até um agente ver uma atualização). */
function llm_heartbeat_every(): int
{
    $s = (int) setting('llm_heartbeat', (string) LLM_HEARTBEAT_DEFAULT);
    return max(LLM_HEARTBEAT_MIN, min(LLM_HEARTBEAT_MAX, $s ?: LLM_HEARTBEAT_DEFAULT));
}
const LLM_JOB_STALE = 120;          // pedido a correr sem notícias do PC → volta à fila (ou erro)
const LLM_QUEUE_TIMEOUT = 600;      // pedido na fila sem PC que o aceite → erro
const LLM_SYNC_WAIT = 110;          // segundos que /chat/completions espera pela resposta
const LLM_MAX_REQUEST = 1_000_000;  // bytes do pedido (mensagens)
const LLM_MAX_OUTPUT = 2_000_000;   // bytes da resposta
const LLM_MAX_QUEUED_PER_KEY = 20;
const LLM_KEEP_DAYS = 30;

/* ---------- PCs ---------- */

function llm_nodes(): array
{
    return db()->query('SELECT * FROM llm_nodes ORDER BY name')->fetchAll();
}

function llm_node_online(array $n): bool
{
    return $n['token_hash'] !== '' && (int) $n['enabled'] === 1 && (int) $n['last_seen'] >= time() - max(LLM_ONLINE_SECONDS, 2 * llm_heartbeat_every() + 15);
}

function llm_json(string $s): array
{
    $v = json_decode($s, true);
    return is_array($v) ? $v : [];
}

/** "llama3.2" e "llama3.2:latest" são o mesmo modelo no Ollama. */
function llm_model_name(string $m): string
{
    $m = strtolower(trim($m));
    return $m === '' || str_contains($m, ':') ? $m : "$m:latest";
}

/** Nomes dos modelos de um PC. */
function llm_node_models(array $n): array
{
    return array_values(array_filter(array_map(
        fn($m) => llm_model_name((string) (is_array($m) ? ($m['name'] ?? '') : $m)),
        llm_json($n['models'])
    )));
}

/** Modelos disponíveis agora: nome → [PCs, tamanho, detalhes]. */
function llm_available_models(): array
{
    $out = [];
    foreach (llm_nodes() as $n) {
        if (!llm_node_online($n)) {
            continue;
        }
        foreach (llm_json($n['models']) as $m) {
            $name = llm_model_name((string) ($m['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $out[$name] ??= ['name' => $name, 'nodes' => [], 'size' => (int) ($m['size'] ?? 0), 'details' => $m['details'] ?? []];
            $out[$name]['nodes'][] = $n['name'];
        }
    }
    ksort($out);
    return $out;
}

function llm_pair_code(): string
{
    $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // sem 0/O, 1/I
    $c = '';
    for ($i = 0; $i < 8; $i++) {
        $c .= $abc[random_int(0, strlen($abc) - 1)];
    }
    return substr($c, 0, 4) . '-' . substr($c, 4);
}

function llm_pair_hash(string $code): string
{
    return hash('sha256', strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code)));
}

/** Gera um código de emparelhamento novo (válido 30 min) para o PC; devolve-o em claro. */
function llm_node_new_code(int $id): string
{
    $code = llm_pair_code();
    db()->prepare('UPDATE llm_nodes SET pair_hash = ?, pair_expires = ? WHERE id = ?')
        ->execute([llm_pair_hash($code), time() + 1800, $id]);
    return $code;
}

/* ---------- Pedidos ---------- */

/**
 * Cria um pedido. $request: chat → {messages, options, format}; generate → {prompt, system, options};
 * embed → {input}. Devolve a linha criada.
 */
function llm_job_create(string $kind, string $model, array $request, string $source, ?int $tokenId = null): array
{
    $json = json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || strlen($json) > LLM_MAX_REQUEST) {
        throw new InvalidArgumentException('Pedido demasiado grande.');
    }
    $uid = bin2hex(random_bytes(12));
    db()->prepare('INSERT INTO llm_jobs (uid, kind, model, request, source, token_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$uid, $kind, llm_model_name($model), $json, $source, $tokenId, time()]);
    return llm_job((string) $uid);
}

function llm_job(string $uid): ?array
{
    $st = db()->prepare('SELECT * FROM llm_jobs WHERE uid = ?');
    $st->execute([$uid]);
    return $st->fetch() ?: null;
}

function llm_job_finished(array $j): bool
{
    return in_array($j['status'], ['done', 'error', 'cancelled'], true);
}

/** Pedidos parados ou esquecidos; corre sempre que um agente ou um cliente fala com o site. */
function llm_housekeeping(): void
{
    $now = time();
    db()->prepare("UPDATE llm_jobs SET status = 'queued', node_id = NULL, output = '', thinking = '', started_at = NULL
        WHERE status = 'running' AND heartbeat_at < ? AND attempts < 2")->execute([$now - LLM_JOB_STALE]);
    db()->prepare("UPDATE llm_jobs SET status = 'error', error = 'O computador deixou de responder.', finished_at = ?
        WHERE status = 'running' AND heartbeat_at < ?")->execute([$now, $now - LLM_JOB_STALE]);
    db()->prepare("UPDATE llm_jobs SET status = 'error', error = 'Nenhum computador ligado aceitou o pedido a tempo.', finished_at = ?
        WHERE status = 'queued' AND created_at < ?")->execute([$now, $now - LLM_QUEUE_TIMEOUT]);
    if (random_int(1, 50) === 1) {
        db()->prepare('DELETE FROM llm_jobs WHERE finished_at IS NOT NULL AND finished_at < ?')->execute([$now - LLM_KEEP_DAYS * 86400]);
    }
}

/** Há algum PC ligado com este modelo? */
function llm_model_ready(string $model): bool
{
    return isset(llm_available_models()[llm_model_name($model)]);
}

/** O próximo pedido que este PC pode fazer (fica marcado como dele), ou null. */
function llm_claim_job(array $node): ?array
{
    $models = llm_node_models($node);
    if (!$models) {
        return null;
    }
    $pdo = db();
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM llm_jobs WHERE node_id = ? AND status = 'running'");
        $st->execute([$node['id']]);
        if ((int) $st->fetchColumn() >= max(1, (int) $node['max_jobs'])) {
            $pdo->exec('COMMIT');
            return null;
        }
        $marks = implode(',', array_fill(0, count($models), '?'));
        $st = $pdo->prepare("SELECT * FROM llm_jobs WHERE status = 'queued' AND model IN ($marks) ORDER BY id LIMIT 1");
        $st->execute($models);
        $job = $st->fetch();
        if ($job) {
            $now = time();
            $pdo->prepare("UPDATE llm_jobs SET status = 'running', node_id = ?, started_at = ?, heartbeat_at = ?, attempts = attempts + 1 WHERE id = ?")
                ->execute([$node['id'], $now, $now, $job['id']]);
        }
        $pdo->exec('COMMIT');
        return $job ?: null;
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
}

/** Espera até o pedido acabar ou ter texto novo (resposta + raciocínio, em bytes); devolve a linha atualizada. */
function llm_job_wait(string $uid, int $seconds, int $sinceBytes = -1): array
{
    $end = microtime(true) + $seconds;
    do {
        $j = llm_job($uid);
        if (!$j || llm_job_finished($j) || ($sinceBytes >= 0 && strlen($j['output']) + strlen($j['thinking']) > $sinceBytes)) {
            return $j ?? [];
        }
        usleep(400_000);
        if (connection_aborted()) {
            break;
        }
    } while (microtime(true) < $end);
    llm_housekeeping();
    return llm_job($uid) ?? [];
}

/** Para uso no próprio site: corre um pedido de conversa e espera pela resposta. */
function llm_chat(string $model, array $messages, array $options = [], int $wait = LLM_SYNC_WAIT): array
{
    $job = llm_job_create('chat', $model, ['messages' => $messages, 'options' => (object) $options], 'backoffice');
    return llm_job_wait($job['uid'], $wait);
}

function llm_job_out(array $j, bool $full = true): array
{
    $node = null;
    if ($j['node_id']) {
        $st = db()->prepare('SELECT name FROM llm_nodes WHERE id = ?');
        $st->execute([$j['node_id']]);
        $node = $st->fetchColumn() ?: null;
    }
    $out = [
        'id' => $j['uid'],
        'kind' => $j['kind'],
        'model' => $j['model'],
        'status' => $j['status'],
        'node' => $node,
        'created_at' => date('c', (int) $j['created_at']),
        'started_at' => $j['started_at'] ? date('c', (int) $j['started_at']) : null,
        'finished_at' => $j['finished_at'] ? date('c', (int) $j['finished_at']) : null,
        'usage' => ['prompt_tokens' => (int) $j['prompt_tokens'], 'completion_tokens' => (int) $j['completion_tokens']],
    ];
    if ($full) {
        $out['output'] = $j['output'];
        if ($j['thinking'] !== '') {
            $out['thinking'] = $j['thinking'];
        }
        if ($j['result'] !== '') {
            $out['result'] = llm_json($j['result']);
        }
    }
    if ($j['error'] !== '') {
        $out['error'] = $j['error'];
    }
    return $out;
}

/* ---------- API dos agentes ---------- */

/** Ficheiros do agente que os computadores descarregam e mantêm atualizados (estão em app/agent/). */
const LLM_AGENT_FILES = ['ollama_agente.py', 'agente_core.py'];

/** Impressão digital de cada ficheiro e uma versão curta que muda sempre que algum muda (basta publicar o código). */
function llm_agent_manifest(): array
{
    static $manifest = null;
    if ($manifest === null) {
        $files = [];
        foreach (LLM_AGENT_FILES as $name) {
            $path = __DIR__ . '/agent/' . $name;
            if (is_file($path)) {
                $files[$name] = hash_file('sha256', $path);
            }
        }
        $manifest = ['version' => substr(hash('sha256', json_encode($files)), 0, 10), 'files' => $files];
    }
    return $manifest;
}

function llm_node_auth(): array
{
    if (too_many_attempts()) {
        api_error(429, 'Demasiadas tentativas falhadas. Tente de novo dentro de 15 minutos.');
    }
    $token = api_token_from_request();
    $node = false;
    if (str_starts_with($token, 'fbnode_')) {
        $st = db()->prepare("SELECT * FROM llm_nodes WHERE token_hash = ? AND token_hash <> ''");
        $st->execute([hash('sha256', $token)]);
        $node = $st->fetch();
    }
    if (!$node) {
        if ($token !== '') {
            record_failed_attempt();
        }
        api_error(401, 'Chave do computador inválida ou retirada. Emparelhe de novo com um código do backoffice.');
    }
    if (!(int) $node['enabled']) {
        api_error(403, 'Este computador está desativado no backoffice.');
    }
    return $node;
}

function llm_node_touch(array $node): void
{
    db()->prepare('UPDATE llm_nodes SET last_seen = ?, last_ip = ? WHERE id = ?')->execute([time(), client_ip(), $node['id']]);
}

/** Limita o que vem do agente a campos simples, para não guardar lixo. */
function llm_clean_models(mixed $list): array
{
    $out = [];
    foreach (is_array($list) ? array_slice($list, 0, 200) : [] as $m) {
        if (!is_array($m) || !is_string($m['name'] ?? null) || !preg_match('#^[\w.:/@-]{1,200}$#', $m['name'])) {
            continue;
        }
        $d = is_array($m['details'] ?? null) ? $m['details'] : [];
        $out[] = [
            'name' => $m['name'],
            'size' => (int) ($m['size'] ?? 0),
            'details' => array_filter([
                'family' => mb_substr((string) ($d['family'] ?? ''), 0, 40),
                'parameter_size' => mb_substr((string) ($d['parameter_size'] ?? ''), 0, 20),
                'quantization_level' => mb_substr((string) ($d['quantization_level'] ?? ''), 0, 20),
            ]),
        ];
    }
    return $out;
}

function llm_clean_info(mixed $info): array
{
    $out = [];
    foreach (['hostname', 'os', 'cpu', 'ram_gb', 'gpu', 'ollama', 'agent', 'python', 'update_error'] as $k) {
        if (isset($info[$k]) && is_scalar($info[$k])) {
            $out[$k] = mb_substr((string) $info[$k], 0, 200);
        }
    }
    return $out;
}

function route_api_nodes(string $sub, string $method): never
{
    if ($sub === '/pair' && $method === 'POST') {
        if (too_many_attempts()) {
            api_error(429, 'Demasiadas tentativas falhadas. Tente de novo dentro de 15 minutos.');
        }
        $b = api_body();
        $st = db()->prepare("SELECT * FROM llm_nodes WHERE pair_hash = ? AND pair_hash <> '' AND pair_expires > ?");
        $st->execute([llm_pair_hash((string) ($b['code'] ?? '')), time()]);
        $node = $st->fetch();
        if (!$node) {
            record_failed_attempt();
            api_error(401, 'Código inválido ou expirado. Gere um novo no backoffice (Computadores IA).');
        }
        $token = 'fbnode_' . bin2hex(random_bytes(24));
        db()->prepare("UPDATE llm_nodes SET token_hash = ?, token_prefix = ?, pair_hash = '', pair_expires = 0, info = ?, last_seen = ?, last_ip = ? WHERE id = ?")
            ->execute([hash('sha256', $token), substr($token, 0, 12), json_encode(llm_clean_info($b['info'] ?? [])), time(), client_ip(), $node['id']]);
        api_send(['token' => $token, 'node' => ['id' => (int) $node['id'], 'name' => $node['name']]]);
    }

    $node = llm_node_auth();
    llm_housekeeping();

    if ($sub === '/heartbeat' && $method === 'POST') {
        $b = api_body();
        db()->prepare('UPDATE llm_nodes SET info = ?, models = ?, loaded = ?, max_jobs = ?, last_seen = ?, last_ip = ? WHERE id = ?')->execute([
            json_encode(llm_clean_info($b['info'] ?? []), JSON_UNESCAPED_UNICODE),
            json_encode(llm_clean_models($b['models'] ?? [])),
            json_encode(llm_clean_models($b['loaded'] ?? [])),
            max(1, min(8, (int) ($b['max_jobs'] ?? 1))),
            time(), client_ip(), $node['id'],
        ]);
        if ($forced = (int) ($node['update_req'] ?? 0)) {
            db()->prepare('UPDATE llm_nodes SET update_req = 0 WHERE id = ?')->execute([$node['id']]);
        }
        api_send(['ok' => true, 'name' => $node['name'], 'heartbeat_every' => llm_heartbeat_every(),
            'agent_version' => llm_agent_manifest()['version'], 'update_now' => (bool) $forced]);
    }

    if ($sub === '/agent' && $method === 'GET') {
        api_send(llm_agent_manifest());
    }

    if (preg_match('#^/agent/([a-z_]+\.py)$#', $sub, $m) && $method === 'GET' && in_array($m[1], LLM_AGENT_FILES, true)) {
        $path = __DIR__ . '/agent/' . $m[1];
        if (!is_file($path)) {
            api_error(404, 'Ficheiro não encontrado.');
        }
        header('Content-Type: text/x-python; charset=utf-8');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: no-store');
        readfile($path);
        exit;
    }

    if ($sub === '/jobs/next' && in_array($method, ['GET', 'POST'], true)) {
        $wait = max(0, min(25, (int) ($_GET['wait'] ?? 20)));
        @set_time_limit($wait + 20);
        ignore_user_abort(false);
        $end = time() + $wait;
        do {
            llm_node_touch($node);
            if ($job = llm_claim_job($node)) {
                api_send(['job' => [
                    'id' => $job['uid'], 'kind' => $job['kind'], 'model' => $job['model'],
                    'request' => llm_json($job['request']),
                ]]);
            }
            if (time() >= $end) {
                break;
            }
            sleep(1);
        } while (!connection_aborted());
        api_send(['job' => null]);
    }

    if (preg_match('#^/jobs/([a-f0-9]{24})$#', $sub, $m) && $method === 'POST') {
        $st = db()->prepare('SELECT * FROM llm_jobs WHERE uid = ? AND node_id = ?');
        $st->execute([$m[1], $node['id']]);
        $job = $st->fetch();
        if (!$job) {
            api_error(404, 'Pedido não encontrado.');
        }
        if ($job['status'] !== 'running') {
            api_send(['ok' => false, 'cancelled' => true]); // cancelado, expirou ou entregue a outro PC
        }
        $b = api_body();
        // append: resposta; think: raciocínio. Um envio vazio serve só para dizer «ainda estou a trabalhar».
        $append = is_string($b['append'] ?? null) ? $b['append'] : '';
        $think = is_string($b['think'] ?? null) ? $b['think'] : '';
        if (strlen($job['output']) + strlen($job['thinking']) + strlen($append) + strlen($think) > LLM_MAX_OUTPUT) {
            $append = $think = '';
            $b['done'] = true;
            $b['error'] = 'Resposta demasiado grande.';
        }
        $now = time();
        db()->prepare('UPDATE llm_jobs SET output = output || ?, thinking = thinking || ?, heartbeat_at = ? WHERE id = ?')
            ->execute([$append, $think, $now, $job['id']]);
        if (!empty($b['done'])) {
            $error = mb_substr(trim((string) ($b['error'] ?? '')), 0, 1000);
            $result = is_array($b['result'] ?? null) ? json_encode($b['result'], JSON_UNESCAPED_UNICODE) : '';
            db()->prepare('UPDATE llm_jobs SET status = ?, error = ?, result = ?, prompt_tokens = ?, completion_tokens = ?, finished_at = ? WHERE id = ?')
                ->execute([$error !== '' ? 'error' : 'done', $error, $result ?: '',
                    (int) ($b['prompt_tokens'] ?? 0), (int) ($b['completion_tokens'] ?? 0), $now, $job['id']]);
        }
        llm_node_touch($node);
        api_send(['ok' => true, 'cancelled' => false]);
    }

    api_error(404, 'Endpoint não encontrado.');
}

/* ---------- API para programas (formato OpenAI) ---------- */

/** Erro no formato que as bibliotecas da OpenAI esperam. */
function llm_error(int $code, string $message, string $type = 'invalid_request_error'): never
{
    api_send(['error' => ['message' => $message, 'type' => $type, 'code' => $code]], $code);
}

/** Opções OpenAI → opções do Ollama. */
function llm_options(array $b): array
{
    $o = [];
    foreach (['temperature' => 'temperature', 'top_p' => 'top_p', 'seed' => 'seed', 'max_tokens' => 'num_predict',
                 'max_completion_tokens' => 'num_predict', 'presence_penalty' => 'presence_penalty',
                 'frequency_penalty' => 'frequency_penalty'] as $from => $to) {
        if (isset($b[$from]) && is_numeric($b[$from])) {
            $o[$to] = $b[$from] + 0;
        }
    }
    if (isset($b['stop'])) {
        $o['stop'] = array_values(array_filter((array) $b['stop'], 'is_string'));
    }
    if (is_array($b['options'] ?? null)) { // opções do Ollama diretamente (num_ctx, …)
        foreach ($b['options'] as $k => $v) {
            if (is_string($k) && preg_match('/^[a-z_]{1,40}$/', $k) && (is_scalar($v) || is_array($v))) {
                $o[$k] = $v;
            }
        }
    }
    return $o;
}

function llm_clean_messages(mixed $messages): array
{
    if (!is_array($messages) || !$messages) {
        llm_error(400, '"messages" tem de ser uma lista não vazia.');
    }
    $out = [];
    foreach ($messages as $m) {
        $role = is_array($m) ? (string) ($m['role'] ?? '') : '';
        if (!in_array($role, ['system', 'user', 'assistant', 'tool'], true)) {
            llm_error(400, 'Cada mensagem precisa de "role" (system, user, assistant ou tool).');
        }
        $content = $m['content'] ?? '';
        if (is_array($content)) { // partes [{type: text, text: …}] → texto
            $content = implode("\n", array_map(fn($p) => is_array($p) ? (string) ($p['text'] ?? '') : (string) $p, $content));
        }
        $out[] = ['role' => $role, 'content' => (string) $content];
    }
    return $out;
}

function llm_new_job_or_fail(string $kind, string $model, array $request, array $token): array
{
    if ($model === '') {
        llm_error(400, 'Falta "model". Veja os modelos disponíveis em GET ' . abs_url('/api/llm/v1/models'));
    }
    if (!llm_model_ready($model)) {
        llm_error(404, "O modelo \"$model\" não está disponível agora: nenhum computador ligado o tem. Veja GET " . abs_url('/api/llm/v1/models'), 'model_not_found');
    }
    $st = db()->prepare("SELECT COUNT(*) FROM llm_jobs WHERE token_id = ? AND status IN ('queued', 'running')");
    $st->execute([$token['id']]);
    if ((int) $st->fetchColumn() >= LLM_MAX_QUEUED_PER_KEY) {
        llm_error(429, 'Demasiados pedidos em curso para esta chave.', 'rate_limit_exceeded');
    }
    try {
        return llm_job_create($kind, $model, $request, 'api: ' . $token['name'], (int) $token['id']);
    } catch (InvalidArgumentException $e) {
        llm_error(413, $e->getMessage());
    }
}

function llm_chat_completion(array $token): never
{
    $b = api_body();
    $model = trim((string) ($b['model'] ?? ''));
    $request = ['messages' => llm_clean_messages($b['messages'] ?? null), 'options' => (object) llm_options($b)];
    $rf = $b['response_format']['type'] ?? '';
    if ($rf === 'json_object') {
        $request['format'] = 'json';
    } elseif ($rf === 'json_schema' && is_array($b['response_format']['json_schema']['schema'] ?? null)) {
        $request['format'] = $b['response_format']['json_schema']['schema'];
    }
    $job = llm_new_job_or_fail('chat', $model, $request, $token);
    $id = 'chatcmpl-' . $job['uid'];
    $created = (int) $job['created_at'];
    @set_time_limit(LLM_SYNC_WAIT + 30);
    ignore_user_abort(true);

    if (!empty($b['stream'])) {
        header('Content-Type: text/event-stream; charset=utf-8');
        header('X-Accel-Buffering: no');
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        $chunk = function (array $delta, ?string $finish) use ($id, $created, $job) {
            echo 'data: ' . json_encode(['id' => $id, 'object' => 'chat.completion.chunk', 'created' => $created, 'model' => $job['model'],
                    'choices' => [['index' => 0, 'delta' => (object) $delta, 'finish_reason' => $finish]]], JSON_UNESCAPED_UNICODE) . "\n\n";
            flush();
        };
        $chunk(['role' => 'assistant', 'content' => ''], null);
        $sent = $sentThink = 0;
        $end = time() + LLM_SYNC_WAIT;
        while (true) {
            $j = llm_job_wait($job['uid'], max(1, $end - time()), $sent + $sentThink);
            if (strlen($j['thinking'] ?? '') > $sentThink) {
                // Raciocínio no campo usado pelo DeepSeek e afins; os clientes que não o conhecem ignoram-no.
                $chunk(['reasoning_content' => substr($j['thinking'], $sentThink)], null);
                $sentThink = strlen($j['thinking']);
            }
            if (strlen($j['output'] ?? '') > $sent) {
                $chunk(['content' => substr($j['output'], $sent)], null);
                $sent = strlen($j['output']);
            }
            if (!$j || llm_job_finished($j) || time() >= $end || connection_aborted()) {
                break;
            }
        }
        if ($j && $j['status'] === 'done') {
            $chunk([], 'stop');
        } else {
            $msg = $j['error'] ?? '' ?: 'Sem resposta a tempo; o pedido continua: GET ' . abs_url('/api/llm/jobs/' . $job['uid']);
            echo 'data: ' . json_encode(['error' => ['message' => $msg]], JSON_UNESCAPED_UNICODE) . "\n\n";
        }
        echo "data: [DONE]\n\n";
        flush();
        exit;
    }

    $j = llm_job_wait($job['uid'], LLM_SYNC_WAIT);
    if (($j['status'] ?? '') === 'error') {
        llm_error(502, 'O computador devolveu um erro: ' . $j['error'], 'server_error');
    }
    if (($j['status'] ?? '') !== 'done') {
        llm_error(504, 'Sem resposta em ' . LLM_SYNC_WAIT . ' s. O pedido continua; veja o resultado em GET '
            . abs_url('/api/llm/jobs/' . $job['uid']), 'timeout');
    }
    $node = llm_job_out($j, false)['node'];
    api_send([
        'id' => $id,
        'object' => 'chat.completion',
        'created' => $created,
        'model' => $j['model'],
        'system_fingerprint' => $node,
        'choices' => [['index' => 0, 'message' => array_filter(['role' => 'assistant', 'content' => $j['output'], 'reasoning_content' => $j['thinking']], fn($v) => $v !== '') + ['content' => ''], 'finish_reason' => 'stop']],
        'usage' => ['prompt_tokens' => (int) $j['prompt_tokens'], 'completion_tokens' => (int) $j['completion_tokens'],
            'total_tokens' => (int) $j['prompt_tokens'] + (int) $j['completion_tokens']],
    ]);
}

function llm_embeddings(array $token): never
{
    $b = api_body();
    $input = $b['input'] ?? null;
    $input = is_string($input) ? [$input] : $input;
    if (!is_array($input) || !$input || array_filter($input, fn($s) => !is_string($s))) {
        llm_error(400, '"input" tem de ser um texto ou uma lista de textos.');
    }
    $job = llm_new_job_or_fail('embed', trim((string) ($b['model'] ?? '')), ['input' => array_values($input)], $token);
    @set_time_limit(LLM_SYNC_WAIT + 30);
    $j = llm_job_wait($job['uid'], LLM_SYNC_WAIT);
    if (($j['status'] ?? '') !== 'done') {
        llm_error(($j['status'] ?? '') === 'error' ? 502 : 504, $j['error'] ?? '' ?: 'Sem resposta a tempo.', 'server_error');
    }
    $vectors = llm_json($j['result'])['embeddings'] ?? [];
    api_send([
        'object' => 'list',
        'model' => $j['model'],
        'data' => array_map(fn($v, $i) => ['object' => 'embedding', 'index' => $i, 'embedding' => $v], $vectors, array_keys($vectors)),
        'usage' => ['prompt_tokens' => (int) $j['prompt_tokens'], 'total_tokens' => (int) $j['prompt_tokens']],
    ]);
}

function llm_nodes_public(): array
{
    return array_map(fn($n) => [
        'name' => $n['name'],
        'online' => llm_node_online($n),
        'last_seen' => $n['last_seen'] ? date('c', (int) $n['last_seen']) : null,
        'models' => llm_node_models($n),
        'loaded' => array_column(llm_json($n['loaded']), 'name'),
        'hardware' => array_intersect_key(llm_json($n['info']), array_flip(['os', 'cpu', 'ram_gb', 'gpu', 'ollama'])),
    ], array_filter(llm_nodes(), fn($n) => $n['token_hash'] !== ''));
}

function route_api_llm(string $sub, string $method, array $token): never
{
    llm_housekeeping();
    if ($sub === '/v1/models' && $method === 'GET') {
        api_send(['object' => 'list', 'data' => array_values(array_map(fn($m) => [
            'id' => $m['name'], 'object' => 'model', 'created' => 0, 'owned_by' => implode(', ', $m['nodes']),
        ], llm_available_models()))]);
    }
    if ($sub === '/v1/chat/completions' && $method === 'POST') {
        llm_chat_completion($token);
    }
    if ($sub === '/v1/embeddings' && $method === 'POST') {
        llm_embeddings($token);
    }
    if ($sub === '/nodes' && $method === 'GET') {
        api_send(['nodes' => array_values(llm_nodes_public())]);
    }
    if ($sub === '/jobs' && $method === 'POST') {
        $b = api_body();
        $kind = in_array($b['kind'] ?? 'chat', ['chat', 'generate', 'embed'], true) ? ($b['kind'] ?? 'chat') : 'chat';
        $request = match ($kind) {
            'chat' => ['messages' => llm_clean_messages($b['messages'] ?? null), 'options' => (object) llm_options($b)],
            'generate' => ['prompt' => (string) ($b['prompt'] ?? ''), 'system' => (string) ($b['system'] ?? ''), 'options' => (object) llm_options($b)],
            'embed' => ['input' => array_values(array_filter((array) ($b['input'] ?? []), 'is_string'))],
        };
        $job = llm_new_job_or_fail($kind, trim((string) ($b['model'] ?? '')), $request, $token);
        api_send(llm_job_out($job) + ['url' => abs_url('/api/llm/jobs/' . $job['uid'])], 202);
    }
    if (preg_match('#^/jobs/([a-f0-9]{24})$#', $sub, $m)) {
        $j = llm_job($m[1]);
        if (!$j || (int) $j['token_id'] !== (int) $token['id']) {
            llm_error(404, 'Pedido não encontrado.');
        }
        if ($method === 'DELETE') {
            if (!llm_job_finished($j)) {
                db()->prepare("UPDATE llm_jobs SET status = 'cancelled', finished_at = ? WHERE id = ?")->execute([time(), $j['id']]);
            }
            api_send(llm_job_out(llm_job($m[1])));
        }
        if ($method === 'GET') {
            $wait = max(0, min(25, (int) ($_GET['wait'] ?? 0)));
            api_send(llm_job_out($wait ? llm_job_wait($m[1], $wait) : $j));
        }
    }
    llm_error(404, 'Endpoint não encontrado.');
}
