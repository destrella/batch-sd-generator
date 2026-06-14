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

    foreach (GENERATOR_KEYS as $generator) {
        $model = trim((string) ($models[$generator] ?? ''));

        if ($model !== '') {
            $mergedModels[$generator] = $model;
        }
    }

    return [
        'selected_generator' => $selected,
        'models' => $mergedModels,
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

    foreach (GENERATOR_KEYS as $generator) {
        $model = trim((string) ($models[$generator] ?? ''));

        if ($model !== '') {
            $mergedModels[$generator] = $model;
        }
    }

    $clean = [
        'selected_generator' => $selected,
        'models' => $mergedModels,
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

    return app_settings_write($settings);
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

function dimension_profiles(): array
{
    return [
        '3:4' => [
            'label' => 'Legacy vertical · 600×800',
            'width' => 600,
            'height' => 800,
        ],
        '4:3' => [
            'label' => 'Legacy horizontal · 800×600',
            'width' => 800,
            'height' => 600,
        ],
        'cyberrealistic-portrait' => [
            'label' => 'Cyberrealistic vertical · 896×1152',
            'width' => 896,
            'height' => 1152,
        ],
        'cyberrealistic-landscape' => [
            'label' => 'Cyberrealistic horizontal · 1152×896',
            'width' => 1152,
            'height' => 896,
        ],
        'flux-portrait' => [
            'label' => 'Flux vertical · 832×1216',
            'width' => 832,
            'height' => 1216,
        ],
        'flux-landscape' => [
            'label' => 'Flux horizontal · 1216×832',
            'width' => 1216,
            'height' => 832,
        ],
    ];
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
    $profiles = dimension_profiles();

    if (!isset($profiles[$aspect])) {
        throw new InvalidArgumentException('Relacion de aspecto invalida.');
    }

    return [(int) $profiles[$aspect]['width'], (int) $profiles[$aspect]['height']];
}

function dimension_value_for_size(int $width, int $height): string
{
    foreach (dimension_profiles() as $value => $profile) {
        if ((int) $profile['width'] === $width && (int) $profile['height'] === $height) {
            return $value;
        }
    }

    return $width > $height ? '4:3' : '3:4';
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

    return [
        'generator' => $generator,
        'generator_label' => generator_label($generator),
        'model' => selected_model($generator),
        'steps' => GENERATION_PRESET['steps'],
        'sampler' => GENERATION_PRESET['sampler_name'],
        'schedule_type' => GENERATION_PRESET['scheduler'],
        'cfg_scale' => GENERATION_PRESET['cfg_scale'],
        'denoising_strength' => GENERATION_PRESET['denoising_strength'],
        'hires_upscale' => GENERATION_PRESET['hr_scale'],
        'hires_upscaler' => GENERATION_PRESET['hr_upscaler'],
        'hires_steps' => GENERATION_PRESET['hr_second_pass_steps'],
        'output_dir' => $generator === 'comfyui' ? comfyui_output_dir() : automatic1111_output_dir(),
    ];
}

function comfyui_output_dir(): string
{
    return COMFYUI_OUTPUT_DIR;
}
