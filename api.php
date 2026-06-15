<?php

declare(strict_types=1);

require_once __DIR__ . '/app/database.php';
require_once __DIR__ . '/app/helpers.php';
require_once __DIR__ . '/app/webui.php';

$action = $_GET['action'] ?? 'state';

try {
    match ($action) {
        'state' => action_state(),
        'snippets' => action_snippets(),
        'save-snippet' => action_save_snippet(),
        'delete-snippet' => action_delete_snippet(),
        'save-settings' => action_save_settings(),
        'save-prompt' => action_save_prompt(),
        'update-prompt' => action_update_prompt(),
        'prompts' => action_prompts(),
        'delete-prompts' => action_delete_prompts(),
        'set-status' => action_set_status(),
        'export-jsonl' => action_export_jsonl(),
        'import-jsonl' => action_import_jsonl(),
        'webui-status' => action_webui_status(),
        'start-webui' => action_start_webui(),
        'stop-webui' => action_stop_webui(),
        'generate' => action_generate(),
        'generation-status' => action_generation_status(),
        default => json_response(['ok' => false, 'error' => 'Accion no encontrada.'], 404),
    };
} catch (Throwable $error) {
    if (!headers_sent()) {
        json_response(['ok' => false, 'error' => $error->getMessage()], 400);
    } else {
        echo json_encode(['type' => 'error', 'message' => $error->getMessage()], JSON_UNESCAPED_UNICODE) . "\n";
    }
}

function action_state(): void
{
    json_response([
        'ok' => true,
        'snippets' => db_list_snippets(),
        'prompts' => db_list_prompts(),
        'webui' => webui_status(),
        'preset' => generation_preset_for_client(),
        'settings' => app_settings_read(),
        'generators' => generator_options_for_client(),
        'dimension_options' => dimension_options_for_client(),
        'generation_state' => generation_state_read(),
    ]);
}

function action_snippets(): void
{
    json_response(['ok' => true, 'snippets' => db_list_snippets()]);
}

function action_save_snippet(): void
{
    $payload = request_json();
    $kind = require_kind(text_value($payload, 'kind'));
    $name = text_value($payload, 'name');
    $body = text_value($payload, 'body');
    $id = filter_var($payload['id'] ?? null, FILTER_VALIDATE_INT);

    if ($name === '') {
        throw new InvalidArgumentException('El nombre es obligatorio.');
    }

    if ($id) {
        $current = db_get_snippet_by_id((int) $id);

        if (!$current) {
            throw new InvalidArgumentException('Texto reusable no encontrado.');
        }

        if ($current['kind'] !== $kind && db_count_snippet_references((int) $id) > 0) {
            throw new InvalidArgumentException('No puedes cambiar el tipo de un texto usado por filas existentes.');
        }

        $stmt = db()->prepare(
            'UPDATE reusable_texts
             SET kind = ?, name = ?, body = ?, updated_at = CURRENT_TIMESTAMP
             WHERE id = ?'
        );
        $stmt->execute([$kind, $name, $body, $id]);
        db_refresh_prompt_cache();
    } else {
        $stmt = db()->prepare('INSERT INTO reusable_texts (kind, name, body) VALUES (?, ?, ?)');
        $stmt->execute([$kind, $name, $body]);
        $id = (int) db()->lastInsertId();
    }

    json_response(['ok' => true, 'id' => $id, 'snippets' => db_list_snippets()]);
}

function action_delete_snippet(): void
{
    $payload = request_json();
    $id = filter_var($payload['id'] ?? null, FILTER_VALIDATE_INT);

    if (!$id) {
        throw new InvalidArgumentException('ID invalido.');
    }

    if (db_count_snippet_references((int) $id) > 0) {
        throw new InvalidArgumentException('No puedes eliminar un texto usado por filas existentes.');
    }

    $stmt = db()->prepare('DELETE FROM reusable_texts WHERE id = ?');
    $stmt->execute([(int) $id]);
    seed_default_snippets(db());

    json_response(['ok' => true, 'snippets' => db_list_snippets()]);
}

function action_save_settings(): void
{
    $settings = app_settings_update(request_json());

    json_response([
        'ok' => true,
        'settings' => $settings,
        'generators' => generator_options_for_client(),
        'dimension_options' => dimension_options_for_client(),
        'webui' => webui_status(),
        'preset' => generation_preset_for_client(),
    ]);
}

function action_save_prompt(): void
{
    $payload = request_json();
    $initialId = filter_var($payload['initial_id'] ?? null, FILTER_VALIDATE_INT);
    $finalId = filter_var($payload['final_id'] ?? null, FILTER_VALIDATE_INT);
    $negativeId = filter_var($payload['negative_id'] ?? null, FILTER_VALIDATE_INT);

    $initial = $initialId ? db_get_snippet((int) $initialId, 'initial') : null;
    $final = $finalId ? db_get_snippet((int) $finalId, 'final') : null;
    $negative = $negativeId ? db_get_snippet((int) $negativeId, 'negative') : null;

    if (!$initial || !$final || !$negative) {
        throw new InvalidArgumentException('Selecciona textos inicial, final y negativo validos.');
    }

    [$width, $height] = aspect_dimensions(text_value($payload, 'aspect_ratio'));

    $scene = text_value($payload, 'scene');
    $outfit = text_value($payload, 'outfit');
    $pose = text_value($payload, 'pose');
    $framing = text_value($payload, 'framing');
    $expression = text_value($payload, 'expression');

    $prompt = build_prompt([
        $initial['body'],
        $scene,
        $outfit,
        $pose,
        $framing,
        $expression,
        $final['body'],
    ]);

    $stmt = db()->prepare(
        'INSERT INTO prompt_entries
            (scene, outfit, pose, framing, expression, initial_text_id, final_text_id, negative_text_id, prompt, negative_prompt, width, height, status)
         VALUES
            (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)'
    );
    $stmt->execute([
        $scene,
        $outfit,
        $pose,
        $framing,
        $expression,
        (int) $initial['id'],
        (int) $final['id'],
        (int) $negative['id'],
        $prompt,
        normalize_prompt_part((string) $negative['body']),
        $width,
        $height,
    ]);

    json_response([
        'ok' => true,
        'index' => (int) db()->lastInsertId(),
        'prompts' => db_list_prompts(),
    ]);
}

function action_prompts(): void
{
    json_response(['ok' => true, 'prompts' => db_list_prompts()]);
}

function action_update_prompt(): void
{
    $payload = request_json();
    $id = filter_var($payload['index'] ?? null, FILTER_VALIDATE_INT);

    if (!$id) {
        throw new InvalidArgumentException('ID invalido.');
    }

    $exists = db()->prepare('SELECT COUNT(*) FROM prompt_entries WHERE "index" = ?');
    $exists->execute([(int) $id]);

    if ((int) $exists->fetchColumn() === 0) {
        throw new InvalidArgumentException('No se encontro la fila.');
    }

    [$width, $height] = aspect_dimensions(text_value($payload, 'aspect_ratio'));
    $initialId = filter_var($payload['initial_text_id'] ?? null, FILTER_VALIDATE_INT);
    $finalId = filter_var($payload['final_text_id'] ?? null, FILTER_VALIDATE_INT);
    $negativeId = filter_var($payload['negative_text_id'] ?? null, FILTER_VALIDATE_INT);

    $initial = $initialId ? db_get_snippet((int) $initialId, 'initial') : null;
    $final = $finalId ? db_get_snippet((int) $finalId, 'final') : null;
    $negative = $negativeId ? db_get_snippet((int) $negativeId, 'negative') : null;

    if (!$initial || !$final || !$negative) {
        throw new InvalidArgumentException('Selecciona textos inicial, final y negativo validos.');
    }

    $scene = text_value($payload, 'scene');
    $outfit = text_value($payload, 'outfit');
    $pose = text_value($payload, 'pose');
    $framing = text_value($payload, 'framing');
    $expression = text_value($payload, 'expression');
    $prompt = build_prompt([
        $initial['body'],
        $scene,
        $outfit,
        $pose,
        $framing,
        $expression,
        $final['body'],
    ]);
    $negativePrompt = normalize_prompt_part((string) $negative['body']);
    $status = (bool) ($payload['status'] ?? false);

    $stmt = db()->prepare(
        'UPDATE prompt_entries
         SET scene = ?,
             outfit = ?,
             pose = ?,
             framing = ?,
             expression = ?,
             initial_text_id = ?,
             final_text_id = ?,
             negative_text_id = ?,
             prompt = ?,
             negative_prompt = ?,
             width = ?,
             height = ?,
             status = ?,
             updated_at = CURRENT_TIMESTAMP
         WHERE "index" = ?'
    );
    $stmt->execute([
        $scene,
        $outfit,
        $pose,
        $framing,
        $expression,
        (int) $initial['id'],
        (int) $final['id'],
        (int) $negative['id'],
        $prompt,
        $negativePrompt,
        $width,
        $height,
        $status ? 1 : 0,
        (int) $id,
    ]);

    json_response(['ok' => true, 'prompts' => db_list_prompts()]);
}

function action_delete_prompts(): void
{
    $payload = request_json();
    $ids = int_list(is_array($payload['ids'] ?? null) ? $payload['ids'] : []);

    if ($ids === []) {
        throw new InvalidArgumentException('Selecciona una o mas filas.');
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = db()->prepare('DELETE FROM prompt_entries WHERE "index" IN (' . $placeholders . ')');
    $stmt->execute($ids);

    json_response(['ok' => true, 'prompts' => db_list_prompts()]);
}

function action_set_status(): void
{
    $payload = request_json();
    $ids = int_list(is_array($payload['ids'] ?? null) ? $payload['ids'] : []);
    $status = (bool) ($payload['status'] ?? false);

    if ($ids === []) {
        throw new InvalidArgumentException('Selecciona una o mas filas.');
    }

    foreach ($ids as $id) {
        db_mark_prompt_status($id, $status);
    }

    json_response(['ok' => true, 'prompts' => db_list_prompts()]);
}

function action_export_jsonl(): void
{
    $filename = 'batch-sd-prompts-' . date('Ymd-His') . '.jsonl';

    header('Content-Type: application/x-ndjson; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');

    foreach (db_iter_prompt_export_rows() as $row) {
        echo json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }
}

function action_import_jsonl(): void
{
    $file = $_FILES['jsonl'] ?? null;

    if (!is_array($file)) {
        throw new InvalidArgumentException('Selecciona un archivo JSONL.');
    }

    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);

    if ($error !== UPLOAD_ERR_OK) {
        throw new RuntimeException(upload_error_message($error));
    }

    $path = (string) ($file['tmp_name'] ?? '');

    if ($path === '' || !is_uploaded_file($path)) {
        throw new RuntimeException('No se pudo leer el archivo subido.');
    }

    $result = db_import_prompt_rows_from_jsonl($path);

    json_response([
        'ok' => true,
        'imported' => $result['inserted'],
        'prompts' => db_list_prompts(),
    ]);
}

function upload_error_message(int $error): string
{
    return match ($error) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'El archivo JSONL excede el limite permitido.',
        UPLOAD_ERR_PARTIAL => 'El archivo JSONL se subio de forma incompleta.',
        UPLOAD_ERR_NO_FILE => 'Selecciona un archivo JSONL.',
        default => 'No se pudo subir el archivo JSONL.',
    };
}

function action_webui_status(): void
{
    json_response([
        'ok' => true,
        'webui' => webui_status(),
        'preset' => generation_preset_for_client(),
        'settings' => app_settings_read(),
        'generators' => generator_options_for_client(),
        'dimension_options' => dimension_options_for_client(),
    ]);
}

function action_start_webui(): void
{
    json_response([
        'ok' => true,
        'webui' => webui_start(),
        'settings' => app_settings_read(),
        'preset' => generation_preset_for_client(),
    ]);
}

function action_stop_webui(): void
{
    json_response([
        'ok' => true,
        'webui' => webui_stop(),
        'settings' => app_settings_read(),
        'preset' => generation_preset_for_client(),
    ]);
}

function action_generate(): void
{
    $payload = request_json();
    $ids = int_list(is_array($payload['ids'] ?? null) ? $payload['ids'] : []);
    $includeAll = (bool) ($payload['include_all'] ?? false);

    stream_generate_selection($ids, $includeAll);
}

function action_generation_status(): void
{
    json_response(['ok' => true, 'state' => generation_state_read()]);
}
