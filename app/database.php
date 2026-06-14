<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';

function ensure_data_directory(): void
{
    if (!is_dir(DATA_DIR)) {
        mkdir(DATA_DIR, 0775, true);
    }
}

function db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    ensure_data_directory();

    $pdo = new PDO('sqlite:' . DB_PATH);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');

    migrate_database($pdo);

    return $pdo;
}

function migrate_database(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS reusable_texts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            kind TEXT NOT NULL CHECK (kind IN ("initial", "final", "negative")),
            name TEXT NOT NULL,
            body TEXT NOT NULL DEFAULT "",
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS prompt_entries (
            "index" INTEGER PRIMARY KEY AUTOINCREMENT,
            scene TEXT NOT NULL DEFAULT "",
            outfit TEXT NOT NULL DEFAULT "",
            pose TEXT NOT NULL DEFAULT "",
            framing TEXT NOT NULL DEFAULT "",
            expression TEXT NOT NULL DEFAULT "",
            initial_text_id INTEGER,
            final_text_id INTEGER,
            negative_text_id INTEGER,
            prompt TEXT NOT NULL DEFAULT "",
            negative_prompt TEXT NOT NULL DEFAULT "",
            width INTEGER NOT NULL,
            height INTEGER NOT NULL,
            status INTEGER NOT NULL DEFAULT 0 CHECK (status IN (0, 1)),
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )'
    );

    $columns = $pdo->query('PRAGMA table_info(prompt_entries)')->fetchAll();
    $columnNames = array_column($columns, 'name');

    if (!in_array('negative_prompt', $columnNames, true)) {
        $pdo->exec('ALTER TABLE prompt_entries ADD COLUMN negative_prompt TEXT NOT NULL DEFAULT ""');
    }

    if (!in_array('created_at', $columnNames, true)) {
        $pdo->exec('ALTER TABLE prompt_entries ADD COLUMN created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP');
    }

    if (!in_array('updated_at', $columnNames, true)) {
        $pdo->exec('ALTER TABLE prompt_entries ADD COLUMN updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP');
    }

    foreach (['initial_text_id', 'final_text_id', 'negative_text_id'] as $columnName) {
        if (!in_array($columnName, $columnNames, true)) {
            $pdo->exec('ALTER TABLE prompt_entries ADD COLUMN ' . $columnName . ' INTEGER');
        }
    }

    seed_default_snippets($pdo);
    backfill_prompt_references($pdo);
}

function seed_default_snippets(PDO $pdo): void
{
    $defaults = [
        ['initial', 'Sin texto inicial', ''],
        ['final', 'Sin texto final', ''],
        ['negative', 'Sin prompt negativo', ''],
    ];

    foreach ($defaults as [$kind, $name, $body]) {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM reusable_texts WHERE kind = ?');
        $stmt->execute([$kind]);

        if ((int) $stmt->fetchColumn() === 0) {
            $insert = $pdo->prepare('INSERT INTO reusable_texts (kind, name, body) VALUES (?, ?, ?)');
            $insert->execute([$kind, $name, $body]);
        }
    }
}

function db_list_snippets(): array
{
    $stmt = db()->query(
        'SELECT id, kind, name, body, created_at, updated_at
         FROM reusable_texts
         ORDER BY kind, id'
    );

    return $stmt->fetchAll();
}

function db_get_snippet(int $id, string $kind): ?array
{
    $stmt = db()->prepare('SELECT id, kind, name, body FROM reusable_texts WHERE id = ? AND kind = ?');
    $stmt->execute([$id, $kind]);
    $row = $stmt->fetch();

    return $row ?: null;
}

function db_get_snippet_by_id(int $id): ?array
{
    $stmt = db()->prepare('SELECT id, kind, name, body FROM reusable_texts WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();

    return $row ?: null;
}

function db_count_snippet_references(int $id): int
{
    $stmt = db()->prepare(
        'SELECT COUNT(*)
         FROM prompt_entries
         WHERE initial_text_id = ?
            OR final_text_id = ?
            OR negative_text_id = ?'
    );
    $stmt->execute([$id, $id, $id]);

    return (int) $stmt->fetchColumn();
}

function db_default_snippet_id(PDO $pdo, string $kind): int
{
    $stmt = $pdo->prepare('SELECT id FROM reusable_texts WHERE kind = ? AND trim(body) != "" ORDER BY id LIMIT 1');
    $stmt->execute([$kind]);
    $id = $stmt->fetchColumn();

    if ($id !== false) {
        return (int) $id;
    }

    $stmt = $pdo->prepare('SELECT id FROM reusable_texts WHERE kind = ? ORDER BY id LIMIT 1');
    $stmt->execute([$kind]);
    $id = $stmt->fetchColumn();

    if ($id === false) {
        throw new RuntimeException('No hay texto reusable para ' . $kind);
    }

    return (int) $id;
}

function backfill_prompt_references(PDO $pdo): void
{
    $initialId = db_default_snippet_id($pdo, 'initial');
    $finalId = db_default_snippet_id($pdo, 'final');
    $negativeId = db_default_snippet_id($pdo, 'negative');

    $stmt = $pdo->prepare(
        'UPDATE prompt_entries
         SET initial_text_id = COALESCE(initial_text_id, ?),
             final_text_id = COALESCE(final_text_id, ?),
             negative_text_id = COALESCE(negative_text_id, ?)
         WHERE initial_text_id IS NULL
            OR final_text_id IS NULL
            OR negative_text_id IS NULL'
    );
    $stmt->execute([$initialId, $finalId, $negativeId]);
}

function db_prompt_select_sql(string $where = ''): string
{
    return 'SELECT e."index",
                   e.scene,
                   e.outfit,
                   e.pose,
                   e.framing,
                   e.expression,
                   e.initial_text_id,
                   e.final_text_id,
                   e.negative_text_id,
                   e.prompt AS stored_prompt,
                   e.negative_prompt AS stored_negative_prompt,
                   e.width,
                   e.height,
                   e.status,
                   e.created_at,
                   e.updated_at,
                   initial_text.name AS initial_text_name,
                   initial_text.body AS initial_text_body,
                   final_text.name AS final_text_name,
                   final_text.body AS final_text_body,
                   negative_text.name AS negative_text_name,
                   negative_text.body AS negative_text_body
            FROM prompt_entries e
            LEFT JOIN reusable_texts initial_text
                   ON initial_text.id = e.initial_text_id
                  AND initial_text.kind = "initial"
            LEFT JOIN reusable_texts final_text
                   ON final_text.id = e.final_text_id
                  AND final_text.kind = "final"
            LEFT JOIN reusable_texts negative_text
                   ON negative_text.id = e.negative_text_id
                  AND negative_text.kind = "negative"
            ' . $where;
}

function db_hydrate_prompt_row(array $row): array
{
    $computedPrompt = build_prompt([
        $row['initial_text_body'] ?? '',
        $row['scene'] ?? '',
        $row['outfit'] ?? '',
        $row['pose'] ?? '',
        $row['framing'] ?? '',
        $row['expression'] ?? '',
        $row['final_text_body'] ?? '',
    ]);

    if ($computedPrompt === '') {
        $computedPrompt = (string) ($row['stored_prompt'] ?? '');
    }

    $computedNegative = normalize_prompt_part((string) ($row['negative_text_body'] ?? ''));

    if ($computedNegative === '') {
        $computedNegative = (string) ($row['stored_negative_prompt'] ?? '');
    }

    return [
        'index' => (int) $row['index'],
        'scene' => (string) $row['scene'],
        'outfit' => (string) $row['outfit'],
        'pose' => (string) $row['pose'],
        'framing' => (string) $row['framing'],
        'expression' => (string) $row['expression'],
        'initial_text_id' => (int) $row['initial_text_id'],
        'final_text_id' => (int) $row['final_text_id'],
        'negative_text_id' => (int) $row['negative_text_id'],
        'initial_text_name' => (string) ($row['initial_text_name'] ?? ''),
        'final_text_name' => (string) ($row['final_text_name'] ?? ''),
        'negative_text_name' => (string) ($row['negative_text_name'] ?? ''),
        'prompt' => $computedPrompt,
        'negative_prompt' => $computedNegative,
        'width' => (int) $row['width'],
        'height' => (int) $row['height'],
        'status' => (int) $row['status'],
        'created_at' => (string) ($row['created_at'] ?? ''),
        'updated_at' => (string) ($row['updated_at'] ?? ''),
    ];
}

function db_hydrate_prompt_rows(array $rows): array
{
    return array_map(static fn (array $row): array => db_hydrate_prompt_row($row), $rows);
}

function db_refresh_prompt_cache(array $ids = []): void
{
    $rows = $ids === [] ? db_list_prompts('ASC') : db_fetch_prompt_rows($ids, false);
    $stmt = db()->prepare('UPDATE prompt_entries SET prompt = ?, negative_prompt = ? WHERE "index" = ?');

    foreach ($rows as $row) {
        $stmt->execute([$row['prompt'], $row['negative_prompt'], (int) $row['index']]);
    }
}

function db_list_prompts(string $order = 'DESC'): array
{
    $order = strtoupper($order) === 'ASC' ? 'ASC' : 'DESC';
    $stmt = db()->query(db_prompt_select_sql('ORDER BY e."index" ' . $order));

    return db_hydrate_prompt_rows($stmt->fetchAll());
}

function db_fetch_prompt_rows(array $ids, bool $includeAll): array
{
    $pdo = db();

    if ($ids !== []) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare(
            db_prompt_select_sql('WHERE e."index" IN (' . $placeholders . ') ORDER BY e."index" ASC')
        );
        $stmt->execute($ids);

        return db_hydrate_prompt_rows($stmt->fetchAll());
    }

    if ($includeAll) {
        $stmt = $pdo->query(db_prompt_select_sql('ORDER BY e."index" ASC'));

        return db_hydrate_prompt_rows($stmt->fetchAll());
    }

    $stmt = $pdo->query(db_prompt_select_sql('WHERE e.status = 0 ORDER BY e."index" ASC'));

    return db_hydrate_prompt_rows($stmt->fetchAll());
}

function db_count_prompt_rows(array $ids, bool $includeAll): int
{
    $pdo = db();

    if ($ids !== []) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM prompt_entries WHERE "index" IN (' . $placeholders . ')');
        $stmt->execute($ids);

        return (int) $stmt->fetchColumn();
    }

    if ($includeAll) {
        return (int) $pdo->query('SELECT COUNT(*) FROM prompt_entries')->fetchColumn();
    }

    return (int) $pdo->query('SELECT COUNT(*) FROM prompt_entries WHERE status = 0')->fetchColumn();
}

function db_iter_prompt_rows(array $ids, bool $includeAll): Generator
{
    $pdo = db();

    if ($ids !== []) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare(db_prompt_select_sql('WHERE e."index" IN (' . $placeholders . ') ORDER BY e."index" ASC'));
        $stmt->execute($ids);
    } elseif ($includeAll) {
        $stmt = $pdo->query(db_prompt_select_sql('ORDER BY e."index" ASC'));
    } else {
        $stmt = $pdo->query(db_prompt_select_sql('WHERE e.status = 0 ORDER BY e."index" ASC'));
    }

    try {
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            yield db_hydrate_prompt_row($row);
        }
    } finally {
        $stmt->closeCursor();
    }
}

function db_mark_prompt_status(int $id, bool $status): void
{
    $stmt = db()->prepare('UPDATE prompt_entries SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE "index" = ?');
    $stmt->execute([$status ? 1 : 0, $id]);
}
