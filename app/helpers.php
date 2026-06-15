<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';

function request_json(): array
{
    $raw = file_get_contents('php://input');

    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $data = json_decode($raw, true);

    if (!is_array($data)) {
        throw new InvalidArgumentException('JSON invalido.');
    }

    return $data;
}

function json_response(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function require_kind(string $kind): string
{
    if (!in_array($kind, SNIPPET_KINDS, true)) {
        throw new InvalidArgumentException('Tipo de texto reusable invalido.');
    }

    return $kind;
}

function text_value(array $payload, string $key): string
{
    $value = $payload[$key] ?? '';

    if (is_array($value) || is_object($value)) {
        return '';
    }

    return trim((string) $value);
}

function int_list(array $values): array
{
    $ids = [];

    foreach ($values as $value) {
        $id = filter_var($value, FILTER_VALIDATE_INT);

        if ($id !== false && $id > 0) {
            $ids[] = (int) $id;
        }
    }

    return array_values(array_unique($ids));
}

function require_generator(string $generator): string
{
    if (!in_array($generator, GENERATOR_KEYS, true)) {
        throw new InvalidArgumentException('Generador invalido.');
    }

    return $generator;
}

function generator_options_for_client(): array
{
    $options = [];

    foreach (GENERATORS as $key => $generator) {
        $options[] = [
            'value' => $key,
            'label' => $generator['label'],
            'short_label' => $generator['short_label'],
        ];
    }

    return $options;
}

function generator_label(string $generator, bool $short = false): string
{
    $generator = require_generator($generator);
    $key = $short ? 'short_label' : 'label';

    return (string) GENERATORS[$generator][$key];
}

function app_settings_defaults(): array
{
    return [
        'selected_generator' => 'a1111',
        'models' => [
            'a1111' => MODEL_CHECKPOINT,
            'comfyui' => COMFYUI_MODEL_CHECKPOINT,
        ],
        'steps' => GENERATION_PRESET['steps'],
    ];
}

function app_settings_read(): array
{
    $defaults = app_settings_defaults();

    if (!is_file(APP_SETTINGS_PATH)) {
        return $defaults;
    }

    $stored = json_decode((string) file_get_contents(APP_SETTINGS_PATH), true);

    if (!is_array($stored)) {
        return $defaults;
    }

    $selected = (string) ($stored['selected_generator'] ?? $defaults['selected_generator']);

    if (!in_array($selected, GENERATOR_KEYS, true)) {
        $selected = $defaults['selected_generator'];
    }

    $models = is_array($stored['models'] ?? null) ? $stored['models'] : [];
    $mergedModels = $defaults['models'];
    $steps = sanitize_generation_steps($stored['steps'] ?? $defaults['steps']);

    foreach (GENERATOR_KEYS as $generator) {
        $model = trim((string) ($models[$generator] ?? ''));

        if ($model !== '') {
            $mergedModels[$generator] = $model;
        }
    }

    return [
        'selected_generator' => $selected,
        'models' => $mergedModels,
        'steps' => $steps,
    ];
}

function app_settings_write(array $settings): array
{
    if (!is_dir(DATA_DIR)) {
        mkdir(DATA_DIR, 0775, true);
    }

    $defaults = app_settings_defaults();
    $selected = require_generator((string) ($settings['selected_generator'] ?? $defaults['selected_generator']));
    $models = is_array($settings['models'] ?? null) ? $settings['models'] : [];
    $mergedModels = $defaults['models'];
    $steps = sanitize_generation_steps($settings['steps'] ?? $defaults['steps']);

    foreach (GENERATOR_KEYS as $generator) {
        $model = trim((string) ($models[$generator] ?? ''));

        if ($model !== '') {
            $mergedModels[$generator] = $model;
        }
    }

    $clean = [
        'selected_generator' => $selected,
        'models' => $mergedModels,
        'steps' => $steps,
    ];

    $tmp = APP_SETTINGS_PATH . '.tmp';
    file_put_contents($tmp, json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    rename($tmp, APP_SETTINGS_PATH);

    return $clean;
}

function app_settings_update(array $payload): array
{
    $settings = app_settings_read();

    if (array_key_exists('selected_generator', $payload)) {
        $settings['selected_generator'] = require_generator(text_value($payload, 'selected_generator'));
    }

    if (array_key_exists('selected_model', $payload)) {
        $model = text_value($payload, 'selected_model');

        if ($model === '') {
            throw new InvalidArgumentException('Selecciona un modelo valido.');
        }

        $settings['models'][$settings['selected_generator']] = $model;
    }

    if (array_key_exists('steps', $payload)) {
        $settings['steps'] = sanitize_generation_steps($payload['steps']);
    }

    return app_settings_write($settings);
}

function sanitize_generation_steps(mixed $value): int
{
    $steps = filter_var($value, FILTER_VALIDATE_INT);

    if ($steps === false) {
        $steps = GENERATION_PRESET['steps'];
    }

    return max(GENERATION_STEPS_MIN, min(GENERATION_STEPS_MAX, (int) $steps));
}

function selected_generator(): string
{
    return (string) app_settings_read()['selected_generator'];
}

function selected_model(?string $generator = null): string
{
    $settings = app_settings_read();
    $generator = $generator === null ? $settings['selected_generator'] : require_generator($generator);

    return (string) ($settings['models'][$generator] ?? app_settings_defaults()['models'][$generator]);
}

function selected_generation_steps(): int
{
    return (int) app_settings_read()['steps'];
}

function dimension_profiles(): array
{
    return [
        'vertical' => [
            'label' => 'Vertical',
            'width' => 600,
            'height' => 800,
            'orientation' => 'vertical',
        ],
        'horizontal' => [
            'label' => 'Horizontal',
            'width' => 800,
            'height' => 600,
            'orientation' => 'horizontal',
        ],
    ];
}

function legacy_dimension_profiles(): array
{
    return [
        '3:4' => ['orientation' => 'vertical'],
        '4:3' => ['orientation' => 'horizontal'],
        'cyberrealistic-portrait' => ['orientation' => 'vertical'],
        'cyberrealistic-landscape' => ['orientation' => 'horizontal'],
        'flux-portrait' => ['orientation' => 'vertical'],
        'flux-landscape' => ['orientation' => 'horizontal'],
    ];
}

function recommended_model_dimensions(string $model, string $orientation): array
{
    $orientation = normalize_orientation($orientation);
    $model = strtolower($model);

    if (str_contains($model, 'flux') || str_starts_with($model, 'diffusion:')) {
        return $orientation === 'horizontal' ? [1216, 832] : [832, 1216];
    }

    return $orientation === 'horizontal' ? [1152, 896] : [896, 1152];
}

function normalize_orientation(string $value): string
{
    $value = trim($value);
    $normalized = strtolower($value);
    $profiles = dimension_profiles() + legacy_dimension_profiles();

    if (isset($profiles[$normalized])) {
        return (string) $profiles[$normalized]['orientation'];
    }

    if (in_array($normalized, ['portrait', 'vertical'], true)) {
        return 'vertical';
    }

    if (in_array($normalized, ['landscape', 'horizontal'], true)) {
        return 'horizontal';
    }

    throw new InvalidArgumentException('Relacion de aspecto invalida.');
}

function orientation_for_size(int $width, int $height): string
{
    return $width > $height ? 'horizontal' : 'vertical';
}

function orientation_label(string $orientation): string
{
    return normalize_orientation($orientation) === 'horizontal' ? 'Horizontal' : 'Vertical';
}

function orientation_label_for_size(int $width, int $height): string
{
    return orientation_label(orientation_for_size($width, $height));
}

function marker_dimensions_for_orientation(string $orientation): array
{
    $orientation = normalize_orientation($orientation);
    $profile = dimension_profiles()[$orientation];

    return [(int) $profile['width'], (int) $profile['height']];
}

function dimension_options_for_client(): array
{
    $options = [];

    foreach (dimension_profiles() as $value => $profile) {
        $options[] = [
            'value' => $value,
            'label' => $profile['label'],
            'width' => $profile['width'],
            'height' => $profile['height'],
        ];
    }

    return $options;
}

function aspect_dimensions(string $aspect): array
{
    return marker_dimensions_for_orientation($aspect);
}

function dimension_value_for_size(int $width, int $height): string
{
    return orientation_for_size($width, $height);
}

function normalize_prompt_part(string $text): string
{
    $text = preg_replace('/\s+/u', ' ', trim($text)) ?? trim($text);

    return trim($text, " \t\n\r\0\x0B,.");
}

function build_prompt(array $parts): string
{
    $clean = [];

    foreach ($parts as $part) {
        $part = normalize_prompt_part((string) $part);

        if ($part !== '') {
            $clean[] = $part;
        }
    }

    return implode(', ', $clean);
}

function automatic1111_output_dir(): string
{
    $configPath = WEBUI_DIR . '/config.json';

    if (is_file($configPath)) {
        $config = json_decode((string) file_get_contents($configPath), true);

        if (is_array($config) && !empty($config['outdir_txt2img_samples'])) {
            return (string) $config['outdir_txt2img_samples'];
        }
    }

    return WEBUI_DIR . '/outputs/txt2img-images';
}

function generation_preset_for_client(?string $generator = null): array
{
    $generator = $generator === null ? selected_generator() : require_generator($generator);
    $model = selected_model($generator);
    $isFlux = $generator === 'comfyui' && model_uses_flux_workflow($model);
    $sampler = $isFlux ? FLUX_PRESET['sampler_name'] : GENERATION_PRESET['sampler_name'];
    $scheduler = $isFlux ? FLUX_PRESET['scheduler'] : GENERATION_PRESET['scheduler'];
    $cfgScale = $isFlux ? FLUX_PRESET['cfg_scale'] : GENERATION_PRESET['cfg_scale'];
    $hiresEnabled = !$isFlux;
    $description = $isFlux
        ? 'Flux directo · Euler · Simple · CFG ' . format_setting_number((float) $cfgScale) . ' · guidance ' . format_setting_number((float) FLUX_PRESET['guidance']) . ' · sin hires.fix'
        : 'SD hires.fix · DPM++ 2M · Karras · CFG ' . format_setting_number((float) $cfgScale) . ' · 2x ' . GENERATION_PRESET['hr_upscaler'] . ' · ' . GENERATION_PRESET['hr_second_pass_steps'] . ' pasos';

    return [
        'generator' => $generator,
        'generator_label' => generator_label($generator),
        'model' => $model,
        'steps' => selected_generation_steps(),
        'steps_min' => GENERATION_STEPS_MIN,
        'steps_max' => GENERATION_STEPS_MAX,
        'sampler' => $sampler,
        'schedule_type' => $scheduler,
        'cfg_scale' => $cfgScale,
        'guidance' => $isFlux ? FLUX_PRESET['guidance'] : null,
        'workflow' => $isFlux ? 'flux_direct' : 'sd_hires_fix',
        'description' => $description,
        'denoising_strength' => GENERATION_PRESET['denoising_strength'],
        'hires_enabled' => $hiresEnabled,
        'hires_upscale' => $hiresEnabled ? GENERATION_PRESET['hr_scale'] : null,
        'hires_upscaler' => $hiresEnabled ? GENERATION_PRESET['hr_upscaler'] : null,
        'hires_steps' => $hiresEnabled ? GENERATION_PRESET['hr_second_pass_steps'] : null,
        'output_dir' => $generator === 'comfyui' ? comfyui_output_dir() : automatic1111_output_dir(),
    ];
}

function model_uses_flux_workflow(string $model): bool
{
    $normalized = strtolower(trim($model));

    return str_starts_with($normalized, 'diffusion:') || str_contains($normalized, 'flux');
}

function format_setting_number(float $value): string
{
    return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
}

function comfyui_output_dir(): string
{
    return COMFYUI_OUTPUT_DIR;
}
