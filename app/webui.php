<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/helpers.php';

function webui_url(string $path): string
{
    return rtrim(WEBUI_API_BASE, '/') . '/' . ltrim($path, '/');
}

function comfyui_url(string $path): string
{
    return rtrim(COMFYUI_API_BASE, '/') . '/' . ltrim($path, '/');
}

function http_json_request(string $baseUrl, string $method, string $path, ?array $payload = null, float $timeout = 8.0): array
{
    $ch = curl_init(rtrim($baseUrl, '/') . '/' . ltrim($path, '/'));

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

function webui_request(string $method, string $path, ?array $payload = null, float $timeout = 8.0): array
{
    return http_json_request(WEBUI_API_BASE, $method, $path, $payload, $timeout);
}

function comfyui_request(string $method, string $path, ?array $payload = null, float $timeout = 8.0): array
{
    return http_json_request(COMFYUI_API_BASE, $method, $path, $payload, $timeout);
}

function disabled_safety_checker_environment(): string
{
    $assignments = [];

    foreach (SAFETY_CHECKER_DISABLED_ENV as $key => $value) {
        if (!preg_match('/^[A-Z0-9_]+$/', (string) $key)) {
            continue;
        }

        $assignments[] = $key . '=' . escapeshellarg((string) $value);
    }

    return implode(' ', $assignments);
}

function safety_checker_disabled_options(array $availableOptions): array
{
    $overrides = [];

    foreach (SAFETY_CHECKER_DISABLED_OPTIONS as $key => $value) {
        if (array_key_exists($key, $availableOptions)) {
            $overrides[$key] = $value;
        }
    }

    return $overrides;
}

function automatic1111_safety_checker_overrides(): array
{
    static $cached = null;

    if (is_array($cached)) {
        return $cached;
    }

    $options = webui_request('GET', '/sdapi/v1/options', null, 3.0);

    if (!$options['ok'] || !is_array($options['data'])) {
        $cached = [];

        return $cached;
    }

    $cached = safety_checker_disabled_options($options['data']);

    return $cached;
}

function automatic1111_apply_safety_checker_overrides(): void
{
    $overrides = automatic1111_safety_checker_overrides();

    if ($overrides === []) {
        return;
    }

    webui_request('POST', '/sdapi/v1/options', $overrides, 5.0);
}

function webui_status(): array
{
    return generator_status(selected_generator());
}

function webui_start(): array
{
    return generator_start(selected_generator());
}

function webui_stop(): array
{
    return generator_stop(selected_generator());
}

function generator_status(string $generator): array
{
    return match (require_generator($generator)) {
        'comfyui' => comfyui_status(),
        default => automatic1111_status(),
    };
}

function generator_start(string $generator): array
{
    return match (require_generator($generator)) {
        'comfyui' => comfyui_start(),
        default => automatic1111_start(),
    };
}

function generator_stop(string $generator): array
{
    return match (require_generator($generator)) {
        'comfyui' => comfyui_stop(),
        default => automatic1111_stop(),
    };
}

function automatic1111_status(): array
{
    $models = webui_request('GET', '/sdapi/v1/sd-models', null, 3.0);
    $selectedModel = selected_model('a1111');

    if (!$models['ok']) {
        return [
            'running' => false,
            'generator' => 'a1111',
            'generator_label' => generator_label('a1111'),
            'generator_short_label' => generator_label('a1111', true),
            'api_base' => WEBUI_API_BASE,
            'webui_dir' => WEBUI_DIR,
            'log_file' => WEBUI_LOG,
            'output_dir' => automatic1111_output_dir(),
            'target_model' => $selectedModel,
            'selected_model' => $selectedModel,
            'models' => automatic1111_available_models(),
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
        'generator' => 'a1111',
        'generator_label' => generator_label('a1111'),
        'generator_short_label' => generator_label('a1111', true),
        'api_base' => WEBUI_API_BASE,
        'webui_dir' => WEBUI_DIR,
        'log_file' => WEBUI_LOG,
        'output_dir' => automatic1111_output_dir(),
        'target_model' => $selectedModel,
        'selected_model' => $selectedModel,
        'current_model' => $currentModel,
        'models' => automatic1111_available_models($models['data'] ?? []),
        'model_available' => webui_model_available($models['data'] ?? [], $selectedModel),
    ];
}

function webui_model_available(array $models, string $targetModel): bool
{
    foreach ($models as $model) {
        $title = (string) ($model['title'] ?? '');
        $modelName = (string) ($model['model_name'] ?? '');
        $filename = (string) ($model['filename'] ?? '');

        if (
            $title === $targetModel ||
            $modelName === $targetModel ||
            basename($filename) === $targetModel ||
            stripos($title, $targetModel) !== false ||
            stripos($modelName, $targetModel) !== false ||
            stripos($filename, $targetModel) !== false
        ) {
            return true;
        }
    }

    return false;
}

function model_options_from_files(string $directory, bool $stripExtension, string $valuePrefix = '', string $labelPrefix = ''): array
{
    if (!is_dir($directory)) {
        return [];
    }

    $extensions = ['safetensors', 'ckpt', 'pt', 'pth'];
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
    );

    foreach ($iterator as $fileInfo) {
        if (!$fileInfo instanceof SplFileInfo || !$fileInfo->isFile()) {
            continue;
        }

        $extension = strtolower($fileInfo->getExtension());

        if (!in_array($extension, $extensions, true)) {
            continue;
        }

        $relative = substr($fileInfo->getPathname(), strlen(rtrim($directory, DIRECTORY_SEPARATOR)) + 1);
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', $relative);
        $value = $stripExtension ? preg_replace('/\.[^.]+$/', '', $relative) : $relative;
        $files[] = [
            'value' => $valuePrefix . (string) $value,
            'label' => $labelPrefix . (string) $value,
        ];
    }

    usort($files, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));

    return $files;
}

function ensure_model_option(array $models, string $selectedModel): array
{
    if ($selectedModel === '') {
        return $models;
    }

    foreach ($models as $model) {
        if ((string) ($model['value'] ?? '') === $selectedModel) {
            return $models;
        }
    }

    array_unshift($models, [
        'value' => $selectedModel,
        'label' => $selectedModel,
    ]);

    return $models;
}

function automatic1111_available_models(?array $apiModels = null): array
{
    $selectedModel = selected_model('a1111');
    $models = [];

    if (is_array($apiModels)) {
        foreach ($apiModels as $model) {
            $value = (string) ($model['model_name'] ?? $model['title'] ?? '');
            $title = (string) ($model['title'] ?? $value);

            if ($value === '') {
                continue;
            }

            $models[] = [
                'value' => $value,
                'label' => $title,
            ];
        }
    }

    if ($models === []) {
        $models = model_options_from_files(WEBUI_DIR . '/models/Stable-diffusion', true);
    }

    return ensure_model_option($models, $selectedModel);
}

function comfyui_available_models(): array
{
    $descriptor = comfyui_model_descriptor(selected_model('comfyui'));
    $models = array_merge(
        model_options_from_files(COMFYUI_DIR . '/models/checkpoints', false, '', 'Checkpoint · '),
        model_options_from_files(COMFYUI_DIR . '/models/diffusion_models', false, 'diffusion:', 'Flux · ')
    );

    return ensure_model_option($models, $descriptor['value']);
}

function comfyui_model_descriptor(?string $selectedModel = null): array
{
    $value = trim((string) ($selectedModel ?? selected_model('comfyui')));

    if (str_starts_with($value, 'diffusion:')) {
        $name = substr($value, strlen('diffusion:'));

        return [
            'type' => 'diffusion',
            'value' => $value,
            'name' => $name,
            'label' => 'Flux · ' . $name,
        ];
    }

    if (is_file(COMFYUI_DIR . '/models/diffusion_models/' . $value)) {
        return [
            'type' => 'diffusion',
            'value' => 'diffusion:' . $value,
            'name' => $value,
            'label' => 'Flux · ' . $value,
        ];
    }

    return [
        'type' => 'checkpoint',
        'value' => $value,
        'name' => $value,
        'label' => 'Checkpoint · ' . $value,
    ];
}

function automatic1111_start(): array
{
    $status = automatic1111_status();

    if ($status['running']) {
        return ['started' => false, 'message' => 'Automatic1111 ya esta activo.', 'status' => $status];
    }

    if (!is_dir(WEBUI_DIR) || !is_file(WEBUI_DIR . '/webui.sh')) {
        throw new RuntimeException('No se encontro stable-diffusion-webui en ' . WEBUI_DIR);
    }

    ensure_data_directory();

    $command = sprintf(
        'cd %s && (%s HOME=%s nohup ./webui.sh --api --port %d >> %s 2>&1 < /dev/null & echo $!)',
        escapeshellarg(WEBUI_DIR),
        disabled_safety_checker_environment(),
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
        'status' => automatic1111_status(),
    ];
}

function automatic1111_stop(): array
{
    webui_request('POST', '/sdapi/v1/interrupt', [], 2.0);

    $pids = webui_find_process_ids();

    if ($pids === []) {
        @unlink(WEBUI_PID_FILE);

        return [
            'stopped' => false,
            'message' => 'No encontre procesos de Automatic1111 iniciados en el puerto ' . WEBUI_PORT . '.',
            'status' => automatic1111_status(),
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
        'status' => automatic1111_status(),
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

function webui_txt2img_payload(array $row, ?string $model = null): array
{
    $model = $model === null ? selected_model('a1111') : $model;
    $row = row_with_generation_dimensions($row, 'a1111', $model);

    return [
        'prompt' => (string) $row['prompt'],
        'negative_prompt' => (string) ($row['negative_prompt'] ?? ''),
        'steps' => selected_generation_steps(),
        'sampler_name' => GENERATION_PRESET['sampler_name'],
        'scheduler' => GENERATION_PRESET['scheduler'],
        'cfg_scale' => GENERATION_PRESET['cfg_scale'],
        'width' => (int) $row['width'],
        'height' => (int) $row['height'],
        'batch_size' => 1,
        'n_iter' => 1,
        'seed' => -1,
        'enable_hr' => hires_fix_enabled('a1111', $model),
        'denoising_strength' => GENERATION_PRESET['denoising_strength'],
        'hr_scale' => GENERATION_PRESET['hr_scale'],
        'hr_upscaler' => GENERATION_PRESET['hr_upscaler'],
        'hr_second_pass_steps' => GENERATION_PRESET['hr_second_pass_steps'],
        'save_images' => true,
        'send_images' => false,
        'override_settings' => [
            'sd_model_checkpoint' => $model,
            'enable_pnginfo' => true,
            ...automatic1111_safety_checker_overrides(),
        ],
        'override_settings_restore_afterwards' => false,
    ];
}

function row_with_generation_dimensions(array $row, string $generator, ?string $model = null): array
{
    $orientation = orientation_for_size((int) ($row['width'] ?? 0), (int) ($row['height'] ?? 0));
    $model = $model ?? selected_model($generator);
    [$width, $height] = recommended_model_dimensions($model, $orientation);

    return [
        ...$row,
        'stored_width' => (int) ($row['width'] ?? 0),
        'stored_height' => (int) ($row['height'] ?? 0),
        'orientation' => $orientation,
        'width' => $width,
        'height' => $height,
    ];
}

function hires_fix_enabled(string $generator, string $model): bool
{
    if (require_generator($generator) === 'a1111') {
        return true;
    }

    $descriptor = comfyui_model_descriptor($model);

    return $descriptor['type'] === 'checkpoint';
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

    if (!is_array($state)) {
        return ['active' => false, 'type' => 'idle'];
    }

    $isComfyUi = ($state['generator'] ?? '') === 'comfyui'
        || str_contains((string) ($state['phase'] ?? ''), 'ComfyUI')
        || str_contains((string) ($state['textinfo'] ?? ''), 'ComfyUI');

    if (($state['active'] ?? false) && $isComfyUi) {
        return comfyui_live_generation_state($state);
    }

    return $state;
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
    $generator = selected_generator();
    $generatorLabel = generator_label($generator);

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
        'generator' => $generator,
        'generator_label' => $generatorLabel,
        'preset' => generation_preset_for_client($generator),
    ]);

    if ($total === 0) {
        $emit(['type' => 'done', 'message' => 'No hay filas para generar.']);
        return;
    }

    $status = generator_status($generator);

    if (!$status['running']) {
        $emit(['type' => 'error', 'message' => $generatorLabel . ' no esta activo. Usa el boton de inicio primero.']);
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

        $result = generator_generate_one($generator, $row, $current, $total, $emit);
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

function generator_generate_one(string $generator, array $row, int $current, int $total, callable $emit): array
{
    return match (require_generator($generator)) {
        'comfyui' => comfyui_generate_one($row, $current, $total, $emit),
        default => automatic1111_generate_one($row, $current, $total, $emit),
    };
}

function automatic1111_generate_one(array $row, int $current, int $total, callable $emit): array
{
    automatic1111_apply_safety_checker_overrides();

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

function comfyui_status(): array
{
    $status = comfyui_request('GET', '/system_stats', null, 3.0);
    $descriptor = comfyui_model_descriptor(selected_model('comfyui'));
    $selectedModel = $descriptor['value'];

    if (!$status['ok']) {
        return [
            'running' => false,
            'generator' => 'comfyui',
            'generator_label' => generator_label('comfyui'),
            'generator_short_label' => generator_label('comfyui', true),
            'api_base' => COMFYUI_API_BASE,
            'webui_dir' => COMFYUI_DIR,
            'runtime_dir' => COMFYUI_RUNTIME_DIR,
            'log_file' => COMFYUI_LOG,
            'output_dir' => comfyui_output_dir(),
            'target_model' => $selectedModel,
            'selected_model' => $selectedModel,
            'current_model' => $selectedModel,
            'models' => comfyui_available_models(),
            'model_available' => comfyui_model_available($selectedModel),
            'error' => $status['error'] ?: 'ComfyUI no responde.',
        ];
    }

    return [
        'running' => true,
        'generator' => 'comfyui',
        'generator_label' => generator_label('comfyui'),
        'generator_short_label' => generator_label('comfyui', true),
        'api_base' => COMFYUI_API_BASE,
        'webui_dir' => COMFYUI_DIR,
        'runtime_dir' => COMFYUI_RUNTIME_DIR,
        'log_file' => COMFYUI_LOG,
        'output_dir' => comfyui_output_dir(),
        'target_model' => $selectedModel,
        'selected_model' => $selectedModel,
        'current_model' => $selectedModel,
        'models' => comfyui_available_models(),
        'model_available' => comfyui_model_available($selectedModel),
    ];
}

function comfyui_model_available(string $selectedModel): bool
{
    $descriptor = comfyui_model_descriptor($selectedModel);
    $directory = $descriptor['type'] === 'diffusion' ? 'diffusion_models' : 'checkpoints';

    if (is_file(COMFYUI_DIR . '/models/' . $directory . '/' . $descriptor['name'])) {
        return true;
    }

    foreach (comfyui_available_models() as $model) {
        if ((string) ($model['value'] ?? '') === $selectedModel) {
            return true;
        }
    }

    return false;
}

function comfyui_start(): array
{
    $status = comfyui_status();

    if ($status['running']) {
        return ['started' => false, 'message' => 'ComfyUI ya esta activo.', 'status' => $status];
    }

    if (!is_dir(COMFYUI_RUNTIME_DIR) || !is_file(COMFYUI_RUNTIME_DIR . '/main.py')) {
        throw new RuntimeException('No se encontro el runtime de ComfyUI en ' . COMFYUI_RUNTIME_DIR);
    }

    if (!is_file(COMFYUI_PYTHON)) {
        throw new RuntimeException('No se encontro Python de ComfyUI en ' . COMFYUI_PYTHON);
    }

    if (!is_dir(COMFYUI_FRONTEND_ROOT) || !is_file(COMFYUI_FRONTEND_ROOT . '/index.html')) {
        throw new RuntimeException('No se encontro el frontend de ComfyUI en ' . COMFYUI_FRONTEND_ROOT);
    }

    if (!is_dir(COMFYUI_OUTPUT_DIR) && !mkdir(COMFYUI_OUTPUT_DIR, 0775, true) && !is_dir(COMFYUI_OUTPUT_DIR)) {
        throw new RuntimeException('No se pudo crear la carpeta de salida de ComfyUI en ' . COMFYUI_OUTPUT_DIR);
    }

    ensure_data_directory();

    $command = sprintf(
        'cd %s && (%s HOME=%s nohup %s main.py --base-directory %s --front-end-root %s --output-directory %s --listen 127.0.0.1 --port %d --disable-auto-launch >> %s 2>&1 < /dev/null & echo $!)',
        escapeshellarg(COMFYUI_RUNTIME_DIR),
        disabled_safety_checker_environment(),
        escapeshellarg('/Users/destrella'),
        escapeshellarg(COMFYUI_PYTHON),
        escapeshellarg(COMFYUI_DIR),
        escapeshellarg(COMFYUI_FRONTEND_ROOT),
        escapeshellarg(COMFYUI_OUTPUT_DIR),
        COMFYUI_PORT,
        escapeshellarg(COMFYUI_LOG)
    );

    $output = [];
    $code = 0;
    exec($command, $output, $code);

    if ($code !== 0 || $output === []) {
        throw new RuntimeException('No se pudo iniciar ComfyUI. Revisa ' . COMFYUI_LOG);
    }

    $pid = trim((string) $output[0]);
    file_put_contents(COMFYUI_PID_FILE, $pid);

    return [
        'started' => true,
        'pid' => $pid,
        'message' => 'ComfyUI se esta iniciando. Puede tardar unos minutos.',
        'status' => comfyui_status(),
    ];
}

function comfyui_stop(): array
{
    comfyui_request('POST', '/interrupt', ['prompt_id' => null], 2.0);

    $pids = comfyui_find_process_ids();

    if ($pids === []) {
        @unlink(COMFYUI_PID_FILE);

        return [
            'stopped' => false,
            'message' => 'No encontre procesos de ComfyUI iniciados en el puerto ' . COMFYUI_PORT . '.',
            'status' => comfyui_status(),
        ];
    }

    webui_kill_processes($pids, 'TERM');
    usleep(900000);

    $remaining = comfyui_find_process_ids();

    if ($remaining !== []) {
        webui_kill_processes($remaining, 'KILL');
        usleep(300000);
    }

    @unlink(COMFYUI_PID_FILE);

    return [
        'stopped' => true,
        'pids' => $pids,
        'message' => 'ComfyUI fue detenido.',
        'status' => comfyui_status(),
    ];
}

function comfyui_find_process_ids(): array
{
    $patterns = [
        'main.py --base-directory ' . COMFYUI_DIR . ' --listen 127.0.0.1 --port ' . COMFYUI_PORT,
        'ComfyUI.*main.py.*--port ' . COMFYUI_PORT,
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

    if (is_file(COMFYUI_PID_FILE)) {
        $pid = filter_var(trim((string) file_get_contents(COMFYUI_PID_FILE)), FILTER_VALIDATE_INT);

        if ($pid !== false && $pid > 1 && $pid !== $self) {
            $pids[] = (int) $pid;
        }
    }

    $pids = array_values(array_unique($pids));
    rsort($pids);

    return $pids;
}

function comfyui_generate_one(array $row, int $current, int $total, callable $emit): array
{
    $row = row_with_generation_dimensions($row, 'comfyui');
    $workflow = comfyui_workflow_for_row($row);
    $metadata = comfyui_generation_metadata($row, $workflow);
    $response = comfyui_request('POST', '/prompt', [
        'prompt' => $workflow,
        'client_id' => 'batch-sd-generator',
        'extra_data' => [
            'extra_pnginfo' => $metadata,
        ],
    ], 10.0);

    if (!$response['ok'] || !is_array($response['data'])) {
        $detail = $response['body'] !== '' ? ': ' . $response['body'] : '';

        return [
            'ok' => false,
            'message' => 'ComfyUI no acepto el workflow' . $detail,
        ];
    }

    $promptId = (string) ($response['data']['prompt_id'] ?? '');

    if ($promptId === '') {
        return ['ok' => false, 'message' => 'ComfyUI no devolvio prompt_id.'];
    }

    $startedAt = microtime(true);
    $lastEmit = 0.0;

    while (true) {
        $history = comfyui_request('GET', '/history/' . rawurlencode($promptId), null, 5.0);

        if ($history['ok'] && is_array($history['data']) && isset($history['data'][$promptId])) {
            $entry = $history['data'][$promptId];
            $status = is_array($entry['status'] ?? null) ? $entry['status'] : [];
            $completed = (bool) ($status['completed'] ?? false);
            $messages = is_array($status['messages'] ?? null) ? $status['messages'] : [];
            $errors = comfyui_status_errors($messages);

            if ($errors !== []) {
                return ['ok' => false, 'message' => implode(' ', $errors)];
            }

            if ($completed) {
                $saved = comfyui_saved_images($entry);
                $message = $saved === [] ? 'Imagen guardada por ComfyUI.' : 'ComfyUI guardo ' . implode(', ', $saved) . '.';

                return ['ok' => true, 'message' => $message];
            }
        }

        $now = microtime(true);

        if ($now - $lastEmit >= 1.2) {
            $lastEmit = $now;
            $elapsed = max(0.0, $now - $startedAt);
            $activity = comfyui_prompt_activity($promptId);
            $progress = comfyui_progress_payload($row, $workflow, $elapsed, $current, $total);

            if (!$activity['active'] && $elapsed > 15.0) {
                return ['ok' => false, 'message' => 'ComfyUI dejo de reportar el workflow antes de guardar una imagen.'];
            }

            $emit([
                'type' => 'progress',
                'current' => $current,
                'total' => $total,
                ...$progress,
                'phase' => $activity['phase'],
                'prompt_id' => $promptId,
                'textinfo' => 'ComfyUI ejecutando workflow (' . format_seconds_short($elapsed) . ')',
            ]);
        }

        usleep(350000);
    }
}

function comfyui_live_generation_state(array $state): array
{
    $queue = comfyui_request('GET', '/queue', null, 3.0);

    if (!$queue['ok'] || !is_array($queue['data'])) {
        return $state;
    }

    $match = comfyui_find_queue_item($queue['data'], (string) ($state['prompt_id'] ?? ''));

    if ($match === null) {
        return $state;
    }

    $workflow = is_array($match['item'][2] ?? null) ? $match['item'][2] : [];
    $extraData = is_array($match['item'][3] ?? null) ? $match['item'][3] : [];
    $metadata = is_array($extraData['extra_pnginfo']['batch_sd_generator'] ?? null)
        ? $extraData['extra_pnginfo']['batch_sd_generator']
        : [];
    $dimensions = comfyui_workflow_dimensions($workflow);
    $row = [
        'width' => (int) ($metadata['width'] ?? $dimensions['width'] ?? 0),
        'height' => (int) ($metadata['height'] ?? $dimensions['height'] ?? 0),
    ];
    $elapsed = (float) ($state['current_row_elapsed_seconds'] ?? $state['elapsed_seconds'] ?? 0);
    $current = (int) ($state['current'] ?? 1);
    $total = max(1, (int) ($state['total'] ?? 1));
    $progress = comfyui_progress_payload($row, $workflow, $elapsed, $current, $total);
    $phase = $match['queue'] === 'queue_pending' ? 'ComfyUI en cola' : 'ComfyUI ejecutando workflow';
    $estimatedTotal = (float) ($progress['estimated_total_seconds'] ?? 0);
    $eta = $estimatedTotal > 0
        ? max(0.0, $estimatedTotal - $elapsed) + max(0, $total - $current) * $estimatedTotal
        : null;

    return [
        ...$state,
        ...$progress,
        'phase' => $phase,
        'prompt_id' => (string) ($match['item'][1] ?? ($state['prompt_id'] ?? '')),
        'eta_seconds' => $eta === null ? ($state['eta_seconds'] ?? null) : round($eta, 3),
        'active' => true,
    ];
}

function comfyui_find_queue_item(array $queue, string $promptId): ?array
{
    foreach (['queue_running', 'queue_pending'] as $key) {
        $items = is_array($queue[$key] ?? null) ? $queue[$key] : [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            if ($promptId === '' || (string) ($item[1] ?? '') === $promptId) {
                return [
                    'queue' => $key,
                    'item' => $item,
                ];
            }
        }
    }

    return null;
}

function comfyui_workflow_dimensions(array $workflow): array
{
    foreach ($workflow as $node) {
        if (!is_array($node) || !in_array(($node['class_type'] ?? ''), ['EmptyLatentImage', 'EmptySD3LatentImage'], true)) {
            continue;
        }

        $inputs = is_array($node['inputs'] ?? null) ? $node['inputs'] : [];

        return [
            'width' => (int) ($inputs['width'] ?? 0),
            'height' => (int) ($inputs['height'] ?? 0),
        ];
    }

    return ['width' => 0, 'height' => 0];
}

function comfyui_progress_payload(array $row, array $workflow, float $elapsed, int $current, int $total): array
{
    $progress = comfyui_estimated_progress($row, $workflow, $elapsed, $current, $total);
    $progress['progress_available'] = false;
    $progress['step'] = 0;
    $progress['steps'] = 0;
    $progress['progress_label'] = 'Progreso estimado · ' . format_percent((float) $progress['row_progress']);
    $sampler = comfyui_log_sampler_progress($workflow);

    if ($sampler === null) {
        return $progress;
    }

    $rowProgress = max((float) $progress['row_progress'], (float) $sampler['row_progress']);
    $progress['row_progress'] = min(0.98, $rowProgress);
    $progress['overall_progress'] = max(0.0, min(0.999, (($current - 1) + $progress['row_progress']) / max(1, $total)));
    $progress['progress_available'] = true;
    $progress['step'] = $sampler['step'];
    $progress['steps'] = $sampler['steps'];
    $progress['progress_label'] = $sampler['label'];

    return $progress;
}

function comfyui_log_sampler_progress(array $workflow): ?array
{
    if (!is_file(COMFYUI_LOG)) {
        return null;
    }

    $size = filesize(COMFYUI_LOG);

    if ($size === false || $size <= 0) {
        return null;
    }

    $chunk = file_get_contents(COMFYUI_LOG, false, null, max(0, $size - 50000));

    if (!is_string($chunk) || $chunk === '') {
        return null;
    }

    if (!preg_match_all('/(\d+)%\|.*?\|\s*(\d+)\/(\d+)\s*\[/u', $chunk, $matches, PREG_SET_ORDER)) {
        return null;
    }

    $last = end($matches);
    $step = (int) ($last[2] ?? 0);
    $steps = (int) ($last[3] ?? 0);

    if ($step <= 0 || $steps <= 0) {
        return null;
    }

    $hiresSamplerNode = comfyui_hires_sampler_node($workflow);
    $hiresSteps = $hiresSamplerNode === null
        ? 0
        : (int) ($workflow[$hiresSamplerNode]['inputs']['steps'] ?? GENERATION_PRESET['hr_second_pass_steps']);
    $isHires = $hiresSamplerNode !== null && $steps === $hiresSteps;
    $phase = $isHires ? 'Hires.fix' : 'Generacion inicial';
    $rowProgress = match (true) {
        $isHires => 0.2 + min(1.0, $step / max(1, $steps)) * 0.75,
        $hiresSamplerNode === null => min(1.0, $step / max(1, $steps)) * 0.95,
        default => min(1.0, $step / max(1, $steps)) * 0.2,
    };

    return [
        'step' => $step,
        'steps' => $steps,
        'row_progress' => min(0.97, max(0.01, $rowProgress)),
        'label' => $phase . ' · Paso ' . $step . ' / ' . $steps,
    ];
}

function comfyui_prompt_activity(string $promptId): array
{
    $queue = comfyui_request('GET', '/queue', null, 3.0);

    if (!$queue['ok'] || !is_array($queue['data'])) {
        return [
            'active' => true,
            'phase' => 'ComfyUI ejecutando workflow',
        ];
    }

    foreach (['queue_running', 'queue_pending'] as $key) {
        $items = is_array($queue['data'][$key] ?? null) ? $queue['data'][$key] : [];

        foreach ($items as $item) {
            if (!is_array($item) || !isset($item[1])) {
                continue;
            }

            if ((string) $item[1] === $promptId) {
                return [
                    'active' => true,
                    'phase' => $key === 'queue_running' ? 'ComfyUI ejecutando workflow' : 'ComfyUI en cola',
                ];
            }
        }
    }

    return [
        'active' => false,
        'phase' => 'ComfyUI finalizando',
    ];
}

function comfyui_estimated_progress(array $row, array $workflow, float $elapsed, int $current, int $total): array
{
    $expectedSeconds = comfyui_estimated_seconds($row, $workflow);
    $rowProgress = $expectedSeconds > 0 ? $elapsed / $expectedSeconds : 0.0;
    $rowProgress = max(0.01, min(0.98, $rowProgress));
    $overall = (($current - 1) + $rowProgress) / max(1, $total);

    return [
        'overall_progress' => max(0.0, min(0.999, $overall)),
        'row_progress' => $rowProgress,
        'estimated_total_seconds' => round($expectedSeconds, 3),
    ];
}

function comfyui_first_sampler_node(array $workflow): string
{
    foreach ($workflow as $nodeId => $node) {
        if (is_array($node) && (string) ($node['class_type'] ?? '') === 'KSampler') {
            return (string) $nodeId;
        }
    }

    return '5';
}

function comfyui_hires_sampler_node(array $workflow): ?string
{
    if ((string) ($workflow['13']['class_type'] ?? '') === 'KSampler') {
        return '13';
    }

    if ((string) ($workflow['11']['class_type'] ?? '') === 'KSampler') {
        return '11';
    }

    return null;
}

function comfyui_estimated_seconds(array $row, array $workflow): float
{
    $isDiffusionModel = (string) ($workflow['1']['class_type'] ?? '') === 'UNETLoader';
    $firstSamplerNode = comfyui_first_sampler_node($workflow);
    $hiresSamplerNode = comfyui_hires_sampler_node($workflow);
    $width = max(64, (int) ($row['width'] ?? 0));
    $height = max(64, (int) ($row['height'] ?? 0));
    $firstPixels = max(1, $width * $height);
    $hiresPixels = max(1, $width * 2 * $height * 2);

    if ($isDiffusionModel) {
        $firstSteps = (int) ($workflow[$firstSamplerNode]['inputs']['steps'] ?? selected_generation_steps());
        $firstSeconds = $firstSteps * max(1.0, $firstPixels / 480000) * 4.2;

        if ($hiresSamplerNode === null) {
            return $firstSeconds + 60.0;
        }

        $hiresSteps = (int) ($workflow[$hiresSamplerNode]['inputs']['steps'] ?? GENERATION_PRESET['hr_second_pass_steps']);
        $hiresSeconds = $hiresSteps * max(1.0, $hiresPixels / 1920000) * 100.0;

        return $firstSeconds + $hiresSeconds + 60.0;
    }

    $firstSteps = (int) ($workflow['5']['inputs']['steps'] ?? selected_generation_steps());
    $firstSeconds = $firstSteps * max(1.0, $firstPixels / 480000) * 2.0;

    if ($hiresSamplerNode === null) {
        return $firstSeconds + 30.0;
    }

    $hiresSteps = (int) ($workflow[$hiresSamplerNode]['inputs']['steps'] ?? GENERATION_PRESET['hr_second_pass_steps']);
    $hiresSeconds = $hiresSteps * max(1.0, $hiresPixels / 1920000) * 8.0;

    return $firstSeconds + $hiresSeconds + 30.0;
}

function format_percent(float $value): string
{
    return (string) max(1, min(98, (int) round($value * 100))) . '%';
}

function comfyui_workflow_for_row(array $row): array
{
    $descriptor = comfyui_model_descriptor();

    if ($descriptor['type'] === 'diffusion') {
        return comfyui_flux_direct_workflow($row, $descriptor);
    }

    return comfyui_a1111_hires_workflow($row, $descriptor);
}

function comfyui_status_errors(array $messages): array
{
    $errors = [];

    foreach ($messages as $message) {
        if (!is_array($message) || ($message[0] ?? '') !== 'execution_error') {
            continue;
        }

        $payload = is_array($message[1] ?? null) ? $message[1] : [];
        $errors[] = 'ComfyUI: ' . (string) ($payload['exception_message'] ?? 'Error de ejecucion.');
    }

    return $errors;
}

function comfyui_saved_images(array $entry): array
{
    $outputs = is_array($entry['outputs'] ?? null) ? $entry['outputs'] : [];
    $saved = [];

    foreach ($outputs as $output) {
        if (!is_array($output['images'] ?? null)) {
            continue;
        }

        foreach ($output['images'] as $image) {
            if (!is_array($image)) {
                continue;
            }

            $filename = (string) ($image['filename'] ?? '');

            if ($filename !== '') {
                $saved[] = $filename;
            }
        }
    }

    return $saved;
}

function format_seconds_short(float $seconds): string
{
    $seconds = max(0, (int) round($seconds));
    $minutes = intdiv($seconds, 60);
    $remaining = $seconds % 60;

    if ($minutes > 0) {
        return $minutes . 'm ' . str_pad((string) $remaining, 2, '0', STR_PAD_LEFT) . 's';
    }

    return $remaining . 's';
}

function comfyui_filename_prefix(array $row): string
{
    $timestamp = (new DateTimeImmutable('now', new DateTimeZone('America/Merida')))->format('Y-m-d\TH-i-sO');

    return $timestamp . '-row-' . (int) $row['index'];
}

function comfyui_a1111_hires_workflow(array $row, ?array $descriptor = null): array
{
    $width = (int) $row['width'];
    $height = (int) $row['height'];
    $hiresWidth = max(64, $width * 2);
    $hiresHeight = max(64, $height * 2);
    $seed = random_int(0, 0xffffffffffff);
    $descriptor = $descriptor ?? comfyui_model_descriptor();
    $model = $descriptor['name'];

    return [
        '1' => [
            'class_type' => 'CheckpointLoaderSimple',
            'inputs' => [
                'ckpt_name' => $model,
            ],
        ],
        '2' => [
            'class_type' => 'CLIPTextEncode',
            'inputs' => [
                'clip' => ['1', 1],
                'text' => (string) $row['prompt'],
            ],
        ],
        '3' => [
            'class_type' => 'CLIPTextEncode',
            'inputs' => [
                'clip' => ['1', 1],
                'text' => (string) ($row['negative_prompt'] ?? ''),
            ],
        ],
        '4' => [
            'class_type' => 'EmptyLatentImage',
            'inputs' => [
                'width' => $width,
                'height' => $height,
                'batch_size' => 1,
            ],
        ],
        '5' => [
            'class_type' => 'KSampler',
            'inputs' => [
                'model' => ['1', 0],
                'seed' => $seed,
                'steps' => selected_generation_steps(),
                'cfg' => GENERATION_PRESET['cfg_scale'],
                'sampler_name' => 'dpmpp_2m',
                'scheduler' => 'karras',
                'positive' => ['2', 0],
                'negative' => ['3', 0],
                'latent_image' => ['4', 0],
                'denoise' => 1,
            ],
        ],
        '6' => [
            'class_type' => 'VAEDecodeTiled',
            'inputs' => [
                'samples' => ['5', 0],
                'vae' => ['1', 2],
                'tile_size' => 512,
                'overlap' => 64,
                'temporal_size' => 64,
                'temporal_overlap' => 8,
            ],
        ],
        '7' => [
            'class_type' => 'UpscaleModelLoader',
            'inputs' => [
                'model_name' => COMFYUI_UPSCALER_MODEL,
            ],
        ],
        '8' => [
            'class_type' => 'ImageUpscaleWithModel',
            'inputs' => [
                'upscale_model' => ['7', 0],
                'image' => ['6', 0],
            ],
        ],
        '9' => [
            'class_type' => 'ImageScale',
            'inputs' => [
                'image' => ['8', 0],
                'upscale_method' => 'lanczos',
                'width' => $hiresWidth,
                'height' => $hiresHeight,
                'crop' => 'disabled',
            ],
        ],
        '10' => [
            'class_type' => 'VAEEncodeTiled',
            'inputs' => [
                'pixels' => ['9', 0],
                'vae' => ['1', 2],
                'tile_size' => 512,
                'overlap' => 64,
                'temporal_size' => 64,
                'temporal_overlap' => 8,
            ],
        ],
        '11' => [
            'class_type' => 'KSampler',
            'inputs' => [
                'model' => ['1', 0],
                'seed' => $seed,
                'steps' => GENERATION_PRESET['hr_second_pass_steps'],
                'cfg' => GENERATION_PRESET['cfg_scale'],
                'sampler_name' => 'dpmpp_2m',
                'scheduler' => 'karras',
                'positive' => ['2', 0],
                'negative' => ['3', 0],
                'latent_image' => ['10', 0],
                'denoise' => GENERATION_PRESET['denoising_strength'],
            ],
        ],
        '12' => [
            'class_type' => 'VAEDecodeTiled',
            'inputs' => [
                'samples' => ['11', 0],
                'vae' => ['1', 2],
                'tile_size' => 512,
                'overlap' => 64,
                'temporal_size' => 64,
                'temporal_overlap' => 8,
            ],
        ],
        '13' => [
            'class_type' => 'SaveImage',
            'inputs' => [
                'images' => ['12', 0],
                'filename_prefix' => comfyui_filename_prefix($row),
            ],
        ],
    ];
}

function comfyui_flux_direct_workflow(array $row, array $descriptor): array
{
    $width = (int) $row['width'];
    $height = (int) $row['height'];
    $seed = random_int(0, 0xffffffffffff);
    $prompt = (string) $row['prompt'];
    $negativePrompt = (string) ($row['negative_prompt'] ?? '');

    return [
        '1' => [
            'class_type' => 'UNETLoader',
            'inputs' => [
                'unet_name' => $descriptor['name'],
                'weight_dtype' => 'default',
            ],
        ],
        '2' => [
            'class_type' => 'ModelSamplingFlux',
            'inputs' => [
                'model' => ['1', 0],
                'max_shift' => FLUX_PRESET['max_shift'],
                'base_shift' => FLUX_PRESET['base_shift'],
                'width' => $width,
                'height' => $height,
            ],
        ],
        '3' => [
            'class_type' => 'DualCLIPLoader',
            'inputs' => [
                'clip_name1' => COMFYUI_FLUX_CLIP_L,
                'clip_name2' => COMFYUI_FLUX_T5,
                'type' => 'flux',
            ],
        ],
        '4' => [
            'class_type' => 'VAELoader',
            'inputs' => [
                'vae_name' => COMFYUI_FLUX_VAE,
            ],
        ],
        '5' => [
            'class_type' => 'CLIPTextEncodeFlux',
            'inputs' => [
                'clip' => ['3', 0],
                'clip_l' => $prompt,
                't5xxl' => $prompt,
                'guidance' => FLUX_PRESET['guidance'],
            ],
        ],
        '6' => [
            'class_type' => 'CLIPTextEncodeFlux',
            'inputs' => [
                'clip' => ['3', 0],
                'clip_l' => $negativePrompt,
                't5xxl' => $negativePrompt,
                'guidance' => FLUX_PRESET['guidance'],
            ],
        ],
        '7' => [
            'class_type' => 'EmptySD3LatentImage',
            'inputs' => [
                'width' => $width,
                'height' => $height,
                'batch_size' => 1,
            ],
        ],
        '8' => [
            'class_type' => 'KSampler',
            'inputs' => [
                'model' => ['2', 0],
                'seed' => $seed,
                'steps' => selected_generation_steps(),
                'cfg' => FLUX_PRESET['cfg_scale'],
                'sampler_name' => FLUX_PRESET['sampler_name'],
                'scheduler' => FLUX_PRESET['scheduler'],
                'positive' => ['5', 0],
                'negative' => ['6', 0],
                'latent_image' => ['7', 0],
                'denoise' => 1,
            ],
        ],
        '9' => [
            'class_type' => 'VAEDecodeTiled',
            'inputs' => [
                'samples' => ['8', 0],
                'vae' => ['4', 0],
                'tile_size' => 512,
                'overlap' => 64,
                'temporal_size' => 64,
                'temporal_overlap' => 8,
            ],
        ],
        '10' => [
            'class_type' => 'SaveImage',
            'inputs' => [
                'images' => ['9', 0],
                'filename_prefix' => comfyui_filename_prefix($row),
            ],
        ],
    ];
}

function comfyui_generation_metadata(array $row, array $workflow): array
{
    $descriptor = comfyui_model_descriptor();
    $firstPassNode = comfyui_first_sampler_node($workflow);
    $hiresPassNode = comfyui_hires_sampler_node($workflow);
    $firstPass = is_array($workflow[$firstPassNode]['inputs'] ?? null) ? $workflow[$firstPassNode]['inputs'] : [];
    $hiresPass = $hiresPassNode !== null && is_array($workflow[$hiresPassNode]['inputs'] ?? null)
        ? $workflow[$hiresPassNode]['inputs']
        : [];
    $hiresEnabled = $hiresPassNode !== null;
    $outputWidth = $hiresEnabled ? (int) $row['width'] * 2 : (int) $row['width'];
    $outputHeight = $hiresEnabled ? (int) $row['height'] * 2 : (int) $row['height'];

    return [
        'batch_sd_generator' => [
            'generator' => 'ComfyUI',
            'row_index' => (int) $row['index'],
            'model' => $descriptor['name'],
            'model_type' => $descriptor['type'],
            'model_value' => $descriptor['value'],
            'prompt' => (string) $row['prompt'],
            'negative_prompt' => (string) ($row['negative_prompt'] ?? ''),
            'orientation' => (string) ($row['orientation'] ?? orientation_for_size((int) $row['width'], (int) $row['height'])),
            'stored_width' => (int) ($row['stored_width'] ?? $row['width']),
            'stored_height' => (int) ($row['stored_height'] ?? $row['height']),
            'width' => (int) $row['width'],
            'height' => (int) $row['height'],
            'output_width' => $outputWidth,
            'output_height' => $outputHeight,
            'seed' => (int) ($firstPass['seed'] ?? 0),
            'steps' => (int) ($firstPass['steps'] ?? selected_generation_steps()),
            'sampler_name' => (string) ($firstPass['sampler_name'] ?? 'dpmpp_2m'),
            'scheduler' => (string) ($firstPass['scheduler'] ?? 'karras'),
            'cfg_scale' => (float) ($firstPass['cfg'] ?? GENERATION_PRESET['cfg_scale']),
            'safety_checker' => 'disabled',
            'hires' => $hiresEnabled ? [
                'enabled' => true,
                'scale' => GENERATION_PRESET['hr_scale'],
                'upscaler' => COMFYUI_UPSCALER_MODEL,
                'steps' => (int) ($hiresPass['steps'] ?? GENERATION_PRESET['hr_second_pass_steps']),
                'denoising_strength' => (float) ($hiresPass['denoise'] ?? GENERATION_PRESET['denoising_strength']),
                'vae_encode' => 'VAEEncodeTiled',
                'vae_decode' => 'VAEDecodeTiled',
            ] : [
                'enabled' => false,
                'reason' => 'Desactivado para modelos diffusion/Flux',
            ],
            'created_at' => date(DATE_ATOM),
        ],
        'workflow' => $workflow,
    ];
}
