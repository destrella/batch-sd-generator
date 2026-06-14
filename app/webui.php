<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/helpers.php';

function webui_url(string $path): string
{
    return rtrim(WEBUI_API_BASE, '/') . '/' . ltrim($path, '/');
}

function webui_request(string $method, string $path, ?array $payload = null, float $timeout = 8.0): array
{
    $ch = curl_init(webui_url($path));

    $headers = ['Accept: application/json'];
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => $timeout,
    ];

    if ($payload !== null) {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers[] = 'Content-Type: application/json';
        $options[CURLOPT_POSTFIELDS] = $json;
    }

    $options[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $options);

    $body = curl_exec($ch);
    $error = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);

    $decoded = null;

    if (is_string($body) && $body !== '') {
        $decoded = json_decode($body, true);
    }

    return [
        'ok' => $error === '' && $status >= 200 && $status < 300,
        'status' => $status,
        'data' => is_array($decoded) ? $decoded : null,
        'body' => is_string($body) ? $body : '',
        'error' => $error,
    ];
}

function webui_status(): array
{
    $models = webui_request('GET', '/sdapi/v1/sd-models', null, 3.0);

    if (!$models['ok']) {
        return [
            'running' => false,
            'api_base' => WEBUI_API_BASE,
            'webui_dir' => WEBUI_DIR,
            'log_file' => WEBUI_LOG,
            'output_dir' => automatic1111_output_dir(),
            'error' => $models['error'] ?: 'Automatic1111 no responde.',
        ];
    }

    $options = webui_request('GET', '/sdapi/v1/options', null, 5.0);
    $currentModel = '';

    if ($options['ok'] && is_array($options['data'])) {
        $currentModel = (string) ($options['data']['sd_model_checkpoint'] ?? '');
    }

    return [
        'running' => true,
        'api_base' => WEBUI_API_BASE,
        'webui_dir' => WEBUI_DIR,
        'log_file' => WEBUI_LOG,
        'output_dir' => automatic1111_output_dir(),
        'target_model' => MODEL_CHECKPOINT,
        'current_model' => $currentModel,
        'model_available' => webui_model_available($models['data'] ?? []),
    ];
}

function webui_model_available(array $models): bool
{
    foreach ($models as $model) {
        $title = (string) ($model['title'] ?? '');
        $modelName = (string) ($model['model_name'] ?? '');
        $filename = (string) ($model['filename'] ?? '');

        if (
            stripos($title, MODEL_CHECKPOINT) !== false ||
            stripos($modelName, MODEL_CHECKPOINT) !== false ||
            stripos($filename, MODEL_CHECKPOINT) !== false
        ) {
            return true;
        }
    }

    return false;
}

function webui_start(): array
{
    $status = webui_status();

    if ($status['running']) {
        return ['started' => false, 'message' => 'Automatic1111 ya esta activo.', 'status' => $status];
    }

    if (!is_dir(WEBUI_DIR) || !is_file(WEBUI_DIR . '/webui.sh')) {
        throw new RuntimeException('No se encontro stable-diffusion-webui en ' . WEBUI_DIR);
    }

    ensure_data_directory();

    $command = sprintf(
        'cd %s && HOME=%s nohup ./webui.sh --api --port %d >> %s 2>&1 < /dev/null & echo $!',
        escapeshellarg(WEBUI_DIR),
        escapeshellarg('/Users/destrella'),
        WEBUI_PORT,
        escapeshellarg(WEBUI_LOG)
    );

    $output = [];
    $code = 0;
    exec($command, $output, $code);

    if ($code !== 0 || $output === []) {
        throw new RuntimeException('No se pudo iniciar Automatic1111. Revisa ' . WEBUI_LOG);
    }

    $pid = trim((string) $output[0]);
    file_put_contents(WEBUI_PID_FILE, $pid);

    return [
        'started' => true,
        'pid' => $pid,
        'message' => 'Automatic1111 se esta iniciando. Puede tardar unos minutos.',
        'status' => webui_status(),
    ];
}

function webui_stop(): array
{
    webui_request('POST', '/sdapi/v1/interrupt', [], 2.0);

    $pids = webui_find_process_ids();

    if ($pids === []) {
        @unlink(WEBUI_PID_FILE);

        return [
            'stopped' => false,
            'message' => 'No encontre procesos de Automatic1111 iniciados en el puerto ' . WEBUI_PORT . '.',
            'status' => webui_status(),
        ];
    }

    webui_kill_processes($pids, 'TERM');
    usleep(900000);

    $remaining = webui_find_process_ids();

    if ($remaining !== []) {
        webui_kill_processes($remaining, 'KILL');
        usleep(300000);
    }

    @unlink(WEBUI_PID_FILE);

    return [
        'stopped' => true,
        'pids' => $pids,
        'message' => 'Automatic1111 fue detenido.',
        'status' => webui_status(),
    ];
}

function webui_find_process_ids(): array
{
    $patterns = [
        'launch.py --api --port ' . WEBUI_PORT,
        'webui.py --api --port ' . WEBUI_PORT,
        'webui.sh --api --port ' . WEBUI_PORT,
        'stable-diffusion-webui.*--api --port ' . WEBUI_PORT,
    ];
    $pids = [];
    $self = getmypid();

    foreach ($patterns as $pattern) {
        $output = [];
        exec('pgrep -f ' . escapeshellarg($pattern), $output);

        foreach ($output as $line) {
            $pid = filter_var(trim($line), FILTER_VALIDATE_INT);

            if ($pid !== false && $pid > 1 && $pid !== $self) {
                $pids[] = (int) $pid;
            }
        }
    }

    if (is_file(WEBUI_PID_FILE)) {
        $pid = filter_var(trim((string) file_get_contents(WEBUI_PID_FILE)), FILTER_VALIDATE_INT);

        if ($pid !== false && $pid > 1 && $pid !== $self) {
            $pids[] = (int) $pid;
        }
    }

    $pids = array_values(array_unique($pids));
    rsort($pids);

    return $pids;
}

function webui_kill_processes(array $pids, string $signal): void
{
    $pids = array_values(array_filter($pids, static fn (int $pid): bool => $pid > 1));

    if ($pids === []) {
        return;
    }

    $signal = strtoupper($signal) === 'KILL' ? 'KILL' : 'TERM';
    $command = 'kill -s ' . escapeshellarg($signal) . ' ' . implode(' ', array_map('intval', $pids));
    exec($command);
}

function webui_txt2img_payload(array $row): array
{
    return [
        'prompt' => (string) $row['prompt'],
        'negative_prompt' => (string) ($row['negative_prompt'] ?? ''),
        'steps' => GENERATION_PRESET['steps'],
        'sampler_name' => GENERATION_PRESET['sampler_name'],
        'scheduler' => GENERATION_PRESET['scheduler'],
        'cfg_scale' => GENERATION_PRESET['cfg_scale'],
        'width' => (int) $row['width'],
        'height' => (int) $row['height'],
        'batch_size' => 1,
        'n_iter' => 1,
        'seed' => -1,
        'enable_hr' => true,
        'denoising_strength' => GENERATION_PRESET['denoising_strength'],
        'hr_scale' => GENERATION_PRESET['hr_scale'],
        'hr_upscaler' => GENERATION_PRESET['hr_upscaler'],
        'hr_second_pass_steps' => GENERATION_PRESET['hr_second_pass_steps'],
        'save_images' => true,
        'send_images' => false,
        'override_settings' => [
            'sd_model_checkpoint' => MODEL_CHECKPOINT,
        ],
        'override_settings_restore_afterwards' => false,
    ];
}

function generation_state_file(): string
{
    return DATA_DIR . '/generation-state.json';
}

function generation_state_write(array $state): void
{
    ensure_data_directory();

    $state['updated_at'] = date(DATE_ATOM);
    $tmp = generation_state_file() . '.tmp';
    file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    rename($tmp, generation_state_file());
}

function generation_state_read(): array
{
    if (!is_file(generation_state_file())) {
        return ['active' => false, 'type' => 'idle'];
    }

    $state = json_decode((string) file_get_contents(generation_state_file()), true);

    return is_array($state) ? $state : ['active' => false, 'type' => 'idle'];
}

function stream_generate_selection(array $ids, bool $includeAll): void
{
    ignore_user_abort(true);
    set_time_limit(0);

    header('Content-Type: application/x-ndjson; charset=utf-8');
    header('Cache-Control: no-cache, no-transform');
    header('X-Accel-Buffering: no');

    $batchStartedAt = microtime(true);
    $completedCount = 0;
    $completedDuration = 0.0;
    $current = 0;
    $currentRowStartedAt = null;
    $total = db_count_prompt_rows($ids, $includeAll);

    $decorate = static function (array $event) use (&$completedCount, &$completedDuration, &$currentRowStartedAt, $batchStartedAt, $total): array {
        $elapsed = max(0.0, microtime(true) - $batchStartedAt);
        $average = $completedCount > 0 ? $completedDuration / $completedCount : null;
        $eta = null;

        if (($event['type'] ?? '') === 'done') {
            $eta = 0.0;
        } elseif (isset($event['overall_progress']) && (float) $event['overall_progress'] > 0) {
            $progress = max(0.0001, min(0.9999, (float) $event['overall_progress']));
            $eta = max(0.0, ($elapsed / $progress) - $elapsed);
        } elseif ($average !== null) {
            $eta = max(0.0, $average * max(0, $total - $completedCount));
        }

        $event['total'] = $event['total'] ?? $total;
        $event['completed'] = $completedCount;
        $event['elapsed_seconds'] = round($elapsed, 3);
        $event['average_seconds'] = $average === null ? null : round($average, 3);
        $event['eta_seconds'] = $eta === null ? null : round($eta, 3);
        $event['active'] = !in_array($event['type'] ?? '', ['done', 'error'], true);

        if ($currentRowStartedAt !== null) {
            $event['current_row_elapsed_seconds'] = round(max(0.0, microtime(true) - $currentRowStartedAt), 3);
        }

        return $event;
    };

    $emit = static function (array $event) use ($decorate): void {
        $event = $decorate($event);
        generation_state_write($event);

        if (connection_aborted()) {
            return;
        }

        echo json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";

        if (ob_get_level() > 0) {
            @ob_flush();
        }

        flush();
    };

    $emit([
        'type' => 'start',
        'total' => $total,
        'preset' => generation_preset_for_client(),
    ]);

    if ($total === 0) {
        $emit(['type' => 'done', 'message' => 'No hay filas para generar.']);
        return;
    }

    $status = webui_status();

    if (!$status['running']) {
        $emit(['type' => 'error', 'message' => 'Automatic1111 no esta activo. Usa el boton de inicio primero.']);
        $emit(['type' => 'done']);
        return;
    }

    foreach (db_iter_prompt_rows($ids, $includeAll) as $row) {
        $current++;
        $rowId = (int) $row['index'];
        $currentRowStartedAt = microtime(true);

        $emit([
            'type' => 'row_start',
            'index' => $rowId,
            'current' => $current,
            'total' => $total,
        ]);

        $result = webui_generate_one($row, $current, $total, $emit);
        $duration = max(0.0, microtime(true) - $currentRowStartedAt);

        if ($result['ok']) {
            db_mark_prompt_status($rowId, true);
        }

        $completedCount++;
        $completedDuration += $duration;

        $emit([
            'type' => 'row_done',
            'index' => $rowId,
            'current' => $current,
            'total' => $total,
            'ok' => $result['ok'],
            'message' => $result['message'],
            'duration_seconds' => round($duration, 3),
        ]);

        $currentRowStartedAt = null;
    }

    $emit([
        'type' => 'done',
        'current' => $total,
        'total' => $total,
        'overall_progress' => 1,
        'message' => 'Generacion finalizada.',
    ]);
}

function webui_generate_one(array $row, int $current, int $total, callable $emit): array
{
    $payload = webui_txt2img_payload($row);
    $ch = curl_init(webui_url('/sdapi/v1/txt2img'));
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_POSTFIELDS => $json,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 0,
    ]);

    $mh = curl_multi_init();
    curl_multi_add_handle($mh, $ch);

    $running = 0;
    $lastEmit = 0.0;

    do {
        do {
            $multiStatus = curl_multi_exec($mh, $running);
        } while ($multiStatus === CURLM_CALL_MULTI_PERFORM);

        $now = microtime(true);

        if ($running && $now - $lastEmit >= 0.8) {
            $lastEmit = $now;
            $emit(webui_progress_event($current, $total));
        }

        if ($running) {
            curl_multi_select($mh, 0.25);
        }
    } while ($running && $multiStatus === CURLM_OK);

    $body = curl_multi_getcontent($ch);
    $error = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    curl_multi_remove_handle($mh, $ch);
    curl_multi_close($mh);
    unset($mh, $ch);

    if ($error !== '') {
        return ['ok' => false, 'message' => $error];
    }

    if ($status < 200 || $status >= 300) {
        $decoded = is_string($body) ? json_decode($body, true) : null;
        $detail = is_array($decoded) ? ($decoded['detail'] ?? $decoded['error'] ?? '') : '';

        return [
            'ok' => false,
            'message' => 'Automatic1111 respondio HTTP ' . $status . ($detail ? ': ' . json_encode($detail, JSON_UNESCAPED_UNICODE) : ''),
        ];
    }

    return ['ok' => true, 'message' => 'Imagen guardada por Automatic1111.'];
}

function webui_progress_event(int $current, int $total): array
{
    $progress = webui_request('GET', '/sdapi/v1/progress?skip_current_image=true', null, 3.0);
    $data = is_array($progress['data']) ? $progress['data'] : [];
    $state = is_array($data['state'] ?? null) ? $data['state'] : [];

    $rowProgress = (float) ($data['progress'] ?? 0);
    $rowProgress = max(0.0, min(1.0, $rowProgress));
    $overall = (($current - 1) + $rowProgress) / max(1, $total);
    $jobNo = (int) ($state['job_no'] ?? 0);
    $phase = ($jobNo % 2 === 1) ? 'Hires.fix' : 'Generación inicial';

    return [
        'type' => 'progress',
        'current' => $current,
        'total' => $total,
        'overall_progress' => max(0.0, min(1.0, $overall)),
        'row_progress' => $rowProgress,
        'progress_available' => $progress['ok'],
        'phase' => $phase,
        'step' => (int) ($state['sampling_step'] ?? 0),
        'steps' => (int) ($state['sampling_steps'] ?? 0),
        'job_no' => $jobNo,
        'job_count' => (int) ($state['job_count'] ?? 0),
        'eta_relative' => (float) ($data['eta_relative'] ?? 0),
        'textinfo' => (string) ($data['textinfo'] ?? ''),
    ];
}
