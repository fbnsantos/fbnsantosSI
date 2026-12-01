<?php
declare(strict_types=1);

function db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $path = (string) config('db_path', ROOT . '/data/site.sqlite');
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0775, true);
    }
    $fresh = !is_file($path);
    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA journal_mode = WAL; PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000;');
    migrate($pdo);
    if ($fresh) {
        seed($pdo);
    }
    return $pdo;
}

function migrate(PDO $pdo): void
{
    $pdo->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY,
        username TEXT NOT NULL UNIQUE,
        password_hash TEXT NOT NULL,
        created_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS settings (
        name TEXT PRIMARY KEY,
        value TEXT NOT NULL DEFAULT ''
    );
    CREATE TABLE IF NOT EXISTS pages (
        id INTEGER PRIMARY KEY,
        slug TEXT NOT NULL UNIQUE,
        title TEXT NOT NULL,
        meta_description TEXT NOT NULL DEFAULT '',
        content TEXT NOT NULL DEFAULT '',
        cover_image TEXT NOT NULL DEFAULT '',
        published INTEGER NOT NULL DEFAULT 1,
        noindex INTEGER NOT NULL DEFAULT 0,
        in_menu INTEGER NOT NULL DEFAULT 1,
        menu_order INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS posts (
        id INTEGER PRIMARY KEY,
        slug TEXT NOT NULL UNIQUE,
        title TEXT NOT NULL,
        meta_description TEXT NOT NULL DEFAULT '',
        excerpt TEXT NOT NULL DEFAULT '',
        content TEXT NOT NULL DEFAULT '',
        cover_image TEXT NOT NULL DEFAULT '',
        tags TEXT NOT NULL DEFAULT '',
        published INTEGER NOT NULL DEFAULT 1,
        noindex INTEGER NOT NULL DEFAULT 0,
        published_at TEXT NOT NULL,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS posts_published ON posts (published, published_at);
    CREATE TABLE IF NOT EXISTS media (
        id INTEGER PRIMARY KEY,
        path TEXT NOT NULL UNIQUE,
        original_name TEXT NOT NULL,
        mime TEXT NOT NULL,
        size INTEGER NOT NULL,
        width INTEGER,
        height INTEGER,
        alt TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS login_attempts (
        ip TEXT NOT NULL,
        attempted_at INTEGER NOT NULL
    );
    CREATE TABLE IF NOT EXISTS page_views (
        id INTEGER PRIMARY KEY,
        created_at TEXT NOT NULL,
        day TEXT NOT NULL,
        path TEXT NOT NULL,
        content_type TEXT NOT NULL DEFAULT '',
        content_id INTEGER,
        visitor TEXT NOT NULL,
        referrer_host TEXT NOT NULL DEFAULT '',
        source TEXT NOT NULL DEFAULT '',
        channel TEXT NOT NULL DEFAULT '',
        country TEXT NOT NULL DEFAULT '',
        language TEXT NOT NULL DEFAULT '',
        device TEXT NOT NULL DEFAULT '',
        os TEXT NOT NULL DEFAULT '',
        browser TEXT NOT NULL DEFAULT ''
    );
    CREATE INDEX IF NOT EXISTS page_views_day ON page_views (day);
    CREATE INDEX IF NOT EXISTS page_views_content ON page_views (content_type, content_id);
    CREATE TABLE IF NOT EXISTS bot_hits (
        day TEXT NOT NULL,
        bot TEXT NOT NULL,
        hits INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (day, bot)
    );
    CREATE TABLE IF NOT EXISTS api_tokens (
        id INTEGER PRIMARY KEY,
        name TEXT NOT NULL,
        token_hash TEXT NOT NULL UNIQUE,
        prefix TEXT NOT NULL,
        created_at TEXT NOT NULL,
        last_used_at TEXT
    );
    CREATE TABLE IF NOT EXISTS highlights (
        id INTEGER PRIMARY KEY,
        kind TEXT NOT NULL DEFAULT 'link',
        url TEXT NOT NULL UNIQUE,
        title TEXT NOT NULL DEFAULT '',
        description TEXT NOT NULL DEFAULT '',
        image TEXT NOT NULL DEFAULT '',
        item_date TEXT NOT NULL,
        featured INTEGER NOT NULL DEFAULT 0,
        visible INTEGER NOT NULL DEFAULT 1,
        source TEXT NOT NULL DEFAULT 'manual',
        created_at TEXT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS highlights_list ON highlights (visible, item_date);
    CREATE TABLE IF NOT EXISTS publications (
        id INTEGER PRIMARY KEY,
        title TEXT NOT NULL,
        norm TEXT NOT NULL UNIQUE,
        authors TEXT NOT NULL DEFAULT '',
        venue TEXT NOT NULL DEFAULT '',
        year INTEGER NOT NULL DEFAULT 0,
        pub_date TEXT NOT NULL DEFAULT '',
        type TEXT NOT NULL DEFAULT 'other',
        doi TEXT NOT NULL DEFAULT '',
        url TEXT NOT NULL DEFAULT '',
        indexed TEXT NOT NULL DEFAULT '',
        sources TEXT NOT NULL DEFAULT '',
        orcid_code TEXT NOT NULL DEFAULT '',
        authenticus_id TEXT NOT NULL DEFAULT '',
        featured INTEGER NOT NULL DEFAULT 0,
        visible INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS publications_list ON publications (visible, year);
    CREATE INDEX IF NOT EXISTS publications_doi ON publications (doi);
    CREATE TABLE IF NOT EXISTS projects (
        id INTEGER PRIMARY KEY,
        title TEXT NOT NULL,
        norm TEXT NOT NULL UNIQUE,
        acronym TEXT NOT NULL DEFAULT '',
        funder TEXT NOT NULL DEFAULT '',
        type TEXT NOT NULL DEFAULT '',
        start_date TEXT NOT NULL DEFAULT '',
        end_date TEXT NOT NULL DEFAULT '',
        grant_number TEXT NOT NULL DEFAULT '',
        url TEXT NOT NULL DEFAULT '',
        description TEXT NOT NULL DEFAULT '',
        role TEXT NOT NULL DEFAULT '',
        sources TEXT NOT NULL DEFAULT '',
        orcid_code TEXT NOT NULL DEFAULT '',
        featured INTEGER NOT NULL DEFAULT 0,
        visible INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS social_shares (
        id INTEGER PRIMARY KEY,
        content_type TEXT NOT NULL,
        content_id INTEGER NOT NULL,
        network TEXT NOT NULL,
        external_id TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL
    );
    SQL);

    // Aprovação do que chega pela API: review_status = 'pending' até ser aprovado no backoffice;
    // source = quem criou/alterou (ex.: "API: ChatGPT").
    // Chave da API cifrada (para a voltar a mostrar no backoffice); o hash continua a ser o que autentica.
    $cols = array_column($pdo->query('PRAGMA table_info(api_tokens)')->fetchAll(), 'name');
    if (!in_array('token_enc', $cols, true)) {
        $pdo->exec("ALTER TABLE api_tokens ADD COLUMN token_enc TEXT NOT NULL DEFAULT ''");
    }

    // Impacto das publicações (OpenAlex: citações, FWCI, percentil; revista: ISSN-L).
    $cols = array_column($pdo->query('PRAGMA table_info(publications)')->fetchAll(), 'name');
    foreach (['citations' => 'INTEGER', 'fwci' => 'REAL', 'percentile' => 'REAL', 'issn' => 'TEXT', 'openalex_id' => 'TEXT', 'metrics_at' => 'TEXT'] as $col => $type) {
        if (!in_array($col, $cols, true)) {
            $pdo->exec("ALTER TABLE publications ADD COLUMN $col $type" . ($type === 'TEXT' ? " NOT NULL DEFAULT ''" : ''));
        }
    }
    $pdo->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS journals (
        issn TEXT PRIMARY KEY,
        name TEXT NOT NULL DEFAULT '',
        kind TEXT NOT NULL DEFAULT '',
        issns TEXT NOT NULL DEFAULT '',
        openalex_id TEXT NOT NULL DEFAULT '',
        mean2y REAL,
        h_index INTEGER,
        sjr REAL,
        sjr_quartile TEXT NOT NULL DEFAULT '',
        sjr_year INTEGER,
        jif REAL,
        jif_quartile TEXT NOT NULL DEFAULT '',
        jif_year INTEGER,
        updated_at TEXT NOT NULL DEFAULT ''
    );
    CREATE TABLE IF NOT EXISTS activities (
        id INTEGER PRIMARY KEY,
        kind TEXT NOT NULL DEFAULT 'talk',
        title TEXT NOT NULL,
        event TEXT NOT NULL DEFAULT '',
        location TEXT NOT NULL DEFAULT '',
        item_date TEXT NOT NULL DEFAULT '',
        url TEXT NOT NULL DEFAULT '',
        description TEXT NOT NULL DEFAULT '',
        image TEXT NOT NULL DEFAULT '',
        video_url TEXT NOT NULL DEFAULT '',
        featured INTEGER NOT NULL DEFAULT 0,
        visible INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS activities_list ON activities (visible, item_date);
    CREATE TABLE IF NOT EXISTS sjr (
        issn TEXT PRIMARY KEY,
        title TEXT NOT NULL DEFAULT '',
        sjr REAL,
        quartile TEXT NOT NULL DEFAULT '',
        h_index INTEGER,
        year INTEGER
    );
    CREATE TABLE IF NOT EXISTS md_docs (
        id INTEGER PRIMARY KEY,
        title TEXT NOT NULL,
        content TEXT NOT NULL DEFAULT '',
        instructions TEXT NOT NULL DEFAULT '',
        access TEXT NOT NULL DEFAULT 'write',
        key_hash TEXT NOT NULL UNIQUE,
        key_prefix TEXT NOT NULL,
        key_enc TEXT NOT NULL DEFAULT '',
        version INTEGER NOT NULL DEFAULT 1,
        updated_by TEXT NOT NULL DEFAULT '',
        last_api_at TEXT,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS md_doc_revisions (
        id INTEGER PRIMARY KEY,
        doc_id INTEGER NOT NULL REFERENCES md_docs(id) ON DELETE CASCADE,
        version INTEGER NOT NULL,
        title TEXT NOT NULL,
        content TEXT NOT NULL,
        source TEXT NOT NULL DEFAULT '',
        note TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS md_doc_revisions_doc ON md_doc_revisions (doc_id, id);
    CREATE TABLE IF NOT EXISTS llm_nodes (
        id INTEGER PRIMARY KEY,
        name TEXT NOT NULL,
        token_hash TEXT NOT NULL DEFAULT '',
        token_prefix TEXT NOT NULL DEFAULT '',
        pair_hash TEXT NOT NULL DEFAULT '',
        pair_expires INTEGER NOT NULL DEFAULT 0,
        enabled INTEGER NOT NULL DEFAULT 1,
        info TEXT NOT NULL DEFAULT '{}',
        models TEXT NOT NULL DEFAULT '[]',
        loaded TEXT NOT NULL DEFAULT '[]',
        max_jobs INTEGER NOT NULL DEFAULT 1,
        last_seen INTEGER NOT NULL DEFAULT 0,
        last_ip TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS llm_jobs (
        id INTEGER PRIMARY KEY,
        uid TEXT NOT NULL UNIQUE,
        kind TEXT NOT NULL DEFAULT 'chat',
        model TEXT NOT NULL,
        request TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'queued',
        node_id INTEGER,
        source TEXT NOT NULL DEFAULT '',
        token_id INTEGER,
        output TEXT NOT NULL DEFAULT '',
        result TEXT NOT NULL DEFAULT '',
        error TEXT NOT NULL DEFAULT '',
        prompt_tokens INTEGER NOT NULL DEFAULT 0,
        completion_tokens INTEGER NOT NULL DEFAULT 0,
        attempts INTEGER NOT NULL DEFAULT 0,
        created_at INTEGER NOT NULL,
        started_at INTEGER,
        heartbeat_at INTEGER,
        finished_at INTEGER
    );
    CREATE INDEX IF NOT EXISTS llm_jobs_status ON llm_jobs (status, id);
    CREATE TABLE IF NOT EXISTS llm_chats (
        id INTEGER PRIMARY KEY,
        title TEXT NOT NULL DEFAULT '',
        model TEXT NOT NULL DEFAULT '',
        system TEXT NOT NULL DEFAULT '',
        use_memory INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS llm_chat_messages (
        id INTEGER PRIMARY KEY,
        chat_id INTEGER NOT NULL REFERENCES llm_chats(id) ON DELETE CASCADE,
        role TEXT NOT NULL,
        content TEXT NOT NULL DEFAULT '',
        job_uid TEXT NOT NULL DEFAULT '',
        status TEXT NOT NULL DEFAULT 'done',
        model TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS llm_chat_messages_chat ON llm_chat_messages (chat_id, id);
    SQL);

    // Pedido do backoffice para o agente se atualizar já (mesmo uma versão que antes falhou).
    $cols = array_column($pdo->query('PRAGMA table_info(llm_nodes)')->fetchAll(), 'name');
    if (!in_array('update_req', $cols, true)) {
        $pdo->exec('ALTER TABLE llm_nodes ADD COLUMN update_req INTEGER NOT NULL DEFAULT 0');
    }

    // Raciocínio dos modelos que «pensam» antes de responder (qwen3, deepseek-r1, gpt-oss…), à parte da resposta.
    foreach (['llm_jobs', 'llm_chat_messages'] as $table) {
        $cols = array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(), 'name');
        if (!in_array('thinking', $cols, true)) {
            $pdo->exec("ALTER TABLE $table ADD COLUMN thinking TEXT NOT NULL DEFAULT ''");
        }
    }

    foreach (['pages', 'posts'] as $table) {
        $cols = array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(), 'name');
        if (!in_array('review_status', $cols, true)) {
            $pdo->exec("ALTER TABLE $table ADD COLUMN review_status TEXT NOT NULL DEFAULT ''");
        }
        if (!in_array('source', $cols, true)) {
            $pdo->exec("ALTER TABLE $table ADD COLUMN source TEXT NOT NULL DEFAULT ''");
        }
    }
}

function pending_review_count(): int
{
    return (int) db()->query("SELECT (SELECT COUNT(*) FROM posts WHERE review_status = 'pending')
        + (SELECT COUNT(*) FROM pages WHERE review_status = 'pending')")->fetchColumn();
}

function seed(PDO $pdo): void
{
    // Conteúdo inicial (o mesmo que estava em fbnsantos.com); depois edita-se tudo no backoffice.
    $data = require __DIR__ . '/seed.php';
    $now = now();

    $st = $pdo->prepare('INSERT OR IGNORE INTO settings (name, value) VALUES (?, ?)');
    foreach ($data['settings'] as $k => $v) {
        $st->execute([$k, $v]);
    }
    $st = $pdo->prepare('INSERT INTO pages (slug, title, meta_description, content, in_menu, menu_order, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($data['pages'] as [$slug, $title, $desc, $html, $inMenu, $order]) {
        $st->execute([$slug, $title, $desc, sanitize_html($html), $inMenu, $order, $now, $now]);
    }
}

function user_count(): int
{
    return (int) db()->query('SELECT COUNT(*) FROM users')->fetchColumn();
}

function menu_pages(): array
{
    return db()->query("SELECT slug, title FROM pages
        WHERE published = 1 AND in_menu = 1 AND slug <> 'home'
        ORDER BY menu_order, title")->fetchAll();
}

function has_public_posts(): bool
{
    return (bool) db()->query('SELECT 1 FROM posts WHERE ' . public_posts_where() . ' LIMIT 1')->fetchColumn();
}

function page_exists(string $slug): bool
{
    $st = db()->prepare('SELECT 1 FROM pages WHERE slug = ? AND published = 1');
    $st->execute([$slug]);
    return (bool) $st->fetchColumn();
}

/** SQL para artigos visíveis publicamente (publicados e com data já atingida). */
function public_posts_where(): string
{
    return 'published = 1 AND published_at <= ' . db()->quote(now());
}
