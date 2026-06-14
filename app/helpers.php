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

function aspect_dimensions(string $aspect): array
{
    return match ($aspect) {
        '3:4' => [600, 800],
        '4:3' => [800, 600],
        default => throw new InvalidArgumentException('Relacion de aspecto invalida.'),
    };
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

function generation_preset_for_client(): array
{
    return [
        'model' => MODEL_CHECKPOINT,
        'steps' => GENERATION_PRESET['steps'],
        'sampler' => GENERATION_PRESET['sampler_name'],
        'schedule_type' => GENERATION_PRESET['scheduler'],
        'cfg_scale' => GENERATION_PRESET['cfg_scale'],
        'denoising_strength' => GENERATION_PRESET['denoising_strength'],
        'hires_upscale' => GENERATION_PRESET['hr_scale'],
        'hires_upscaler' => GENERATION_PRESET['hr_upscaler'],
        'hires_steps' => GENERATION_PRESET['hr_second_pass_steps'],
        'output_dir' => automatic1111_output_dir(),
    ];
}
